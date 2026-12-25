<?php

namespace App\Services\Billing;

use App\Models\Plan;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\PremiumOfferEvent;
use App\Models\PremiumOfferSuppression;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The one reader and writer of the staged discount programme. Nothing outside this service
 * decides who is offered what, and nothing anywhere trusts a percentage, a stage or a code that
 * came from a request.
 */
class PremiumOfferService
{
    public const RAIL = 'click';

    public const ARM_CONTROL = 'control';

    public const ARM_TREATMENT = 'treatment';

    public const SURFACE_OVERLAY = 'overlay';

    public const SURFACE_CREATION_LIMIT = 'creation_limit';

    private const CODE_BYTES = 12;

    /**
     * @var array<int, PremiumOffer|null>
     */
    private array $offerCache = [];

    private ?PremiumOfferCampaign $liveCampaign = null;

    private bool $liveCampaignResolved = false;

    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly PlanPriceCampaignService $campaigns,
        private readonly DailyAnalyticsService $analytics,
    ) {}

    /**
     * The one campaign live right now. Two overlapping live campaigns are an admin mistake, and
     * reaching here with both grants nothing rather than guessing which ladder the buyer is on.
     */
    public function liveCampaign(): ?PremiumOfferCampaign
    {
        if ($this->liveCampaignResolved) {
            return $this->liveCampaign;
        }

        $this->liveCampaignResolved = true;

        $live = PremiumOfferCampaign::query()
            ->liveAt(now())
            ->orderByDesc('id')
            ->limit(2)
            ->get();

        if ($live->count() > 1) {
            Log::error('offer.overlapping_live_campaigns', ['campaign_ids' => $live->pluck('id')->all()]);

            return $this->liveCampaign = null;
        }

        return $this->liveCampaign = $live->first();
    }

    /**
     * The offer to put in front of this buyer now, granting one where the ladder says they are
     * due. Returns null for everyone who is not eligible, which is the overwhelming majority of
     * requests, so every refusal ahead of the first query is a cheap one.
     */
    public function offerFor(?User $user): ?PremiumOffer
    {
        if (! $user instanceof User) {
            return null;
        }

        $userId = (int) $user->getKey();

        if (array_key_exists($userId, $this->offerCache)) {
            return $this->offerCache[$userId];
        }

        return $this->offerCache[$userId] = $this->resolveOffer($user);
    }

    private function resolveOffer(User $user): ?PremiumOffer
    {
        $campaign = $this->liveCampaign();

        // A campaign parked at zero admits nobody, so there is no split to measure and the
        // control arm's eligibility test must not run against every signed-in visitor.
        if ($campaign === null || $campaign->rollout_percentage <= 0) {
            return null;
        }

        if (! $this->passesRollout($user, $campaign)) {
            // The arm the programme never recorded. The control population is drawn through the
            // same eligibility test the treatment arm runs below, so the two differ by the offer
            // and by nothing else, and neither can be reconstructed from the rollout hash once
            // its salt moves.
            if ($this->firstArmSightingToday($user, $campaign, self::ARM_CONTROL) && $this->isEligible($user)) {
                $this->analytics->recordUserEvent('offer_arm_'.self::ARM_CONTROL, $user, $campaign->key);
            }

            return null;
        }

        $this->sweepExpired($user, $campaign);

        $open = $this->openOfferFor($user, $campaign);

        // Claimed before the eligibility test, as the control branch claims: it is what keeps the
        // test off every render a holder makes, and it leaves both arms spending the day on the
        // same first sighting rather than on the first sighting that qualifies.
        $firstSightingToday = $this->firstArmSightingToday($user, $campaign, self::ARM_TREATMENT);

        if ($open instanceof PremiumOffer) {
            // The offer still renders for a holder who has since stopped qualifying, but the arm row
            // does not: the control arm is drawn through this same test every day, so recording the
            // holder unconditionally would compare two populations admitted under different rules.
            if ($firstSightingToday && $this->isEligible($user)) {
                $this->recordTreatmentArm($user, $campaign);
            }

            return $this->conflictFree($open) ? $open : null;
        }

        if (! $this->isEligible($user)) {
            return null;
        }

        if ($firstSightingToday) {
            $this->recordTreatmentArm($user, $campaign);
        }

        return $this->grant($user, $campaign);
    }

    private function recordTreatmentArm(User $user, PremiumOfferCampaign $campaign): void
    {
        $this->analytics->recordUserEvent('offer_arm_'.self::ARM_TREATMENT, $user, $campaign->key);
    }

    /**
     * One claim per buyer, arm and day. The daily fold already keys its rows on actor, event and
     * context, so a repeated increment cannot inflate the population a row count reads; the claim
     * is what keeps the eligibility test behind both arms off every page render. A store
     * that refuses it counts nothing rather than counting an uneligible buyer.
     */
    private function firstArmSightingToday(User $user, PremiumOfferCampaign $campaign, string $arm): bool
    {
        try {
            return (bool) Cache::add(
                'offer-arm:'.$campaign->key.':'.$arm.':'.((int) $user->getKey()).':'.now()->format('Ymd'),
                true,
                now()->copy()->endOfDay(),
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Every condition is its own refusal, and each is re-read rather than inferred from an
     * earlier one: a buyer who paid through another route since their last page view must not be
     * handed a discount on this one.
     */
    public function isEligible(User $user): bool
    {
        if ($this->analytics->isImpersonating()) {
            return false;
        }

        if ($this->isSilenced($user)) {
            return false;
        }

        if (! $this->isActiveBuyer($user)) {
            return false;
        }

        if (PaidSubscription::held($user)) {
            return false;
        }

        if ($user->holdsOrganizationConsoleSeat()) {
            return false;
        }

        if ($this->hasEverPaid($user)) {
            return false;
        }

        return ! $this->hasPendingIntent($user);
    }

    /**
     * Owner, 2026-12-04: the programme is tried on buyers who have actually used the product,
     * because an account that registered yesterday and built nothing says nothing about whether a
     * discount converts. Recency is read first: it costs no query, and it refuses most of the
     * accounts that would otherwise run the three existence probes.
     */
    private function isActiveBuyer(User $user): bool
    {
        $days = max(1, (int) config('edugames.payments.premium_offer.active_window_days', 30));
        $lastLogin = $user->last_login_at;

        if ($lastLogin === null || $lastLogin->lessThan(now()->subDays($days))) {
            return false;
        }

        if ($user->contentSets()->exists()) {
            return true;
        }

        if (DB::table('ai_material_attempts')->where('user_id', $user->getKey())->exists()) {
            return true;
        }

        return DB::table('daily_user_activity_stats')
            ->where('user_id', $user->getKey())
            ->whereIn('event_key', [
                DailyAnalyticsService::EVENT_GAMEPLAY_START,
                DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
            ])
            ->exists();
    }

    private function hasEverPaid(User $user): bool
    {
        return DB::table('payment_intents')
            ->where('user_id', $user->getKey())
            ->where('status', 'paid')
            ->exists();
    }

    private function hasPendingIntent(User $user): bool
    {
        return DB::table('payment_intents')
            ->where('user_id', $user->getKey())
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->exists();
    }

    public function isSilenced(User $user): bool
    {
        $row = PremiumOfferSuppression::query()->where('user_id', $user->getKey())->first();

        return $row instanceof PremiumOfferSuppression && $row->silencesAt(now());
    }

    private function passesRollout(User $user, PremiumOfferCampaign $campaign): bool
    {
        if ($campaign->rollout_percentage <= 0) {
            return false;
        }

        return $this->bucketFor($user, $campaign) < $campaign->rollout_percentage;
    }

    /**
     * The campaign's own salt is the anchor, and the environment value is only what a campaign
     * created before this column was added falls back to: an env change re-draws every bucket,
     * and the arm a buyer was already measured in cannot be recovered from a re-drawn hash.
     */
    private function bucketFor(User $user, PremiumOfferCampaign $campaign): int
    {
        $salt = trim((string) $campaign->rollout_salt);

        if ($salt === '') {
            $salt = (string) config('edugames.payments.premium_offer.rollout_salt', 'premium-offer');
        }

        return crc32(((int) $user->getKey()).'|'.$campaign->key.'|'.$salt) % 100;
    }

    private function openOfferFor(User $user, PremiumOfferCampaign $campaign): ?PremiumOffer
    {
        return PremiumOffer::query()
            ->where('user_id', $user->getKey())
            ->where('campaign_id', $campaign->getKey())
            ->open()
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->first();
    }

    /**
     * An offer whose window closed without the buyer ever answering is not a refusal: it costs
     * them no stage, and the same stage is granted again as a new attempt.
     */
    private function sweepExpired(User $user, PremiumOfferCampaign $campaign): void
    {
        PremiumOffer::query()
            ->where('user_id', $user->getKey())
            ->where('campaign_id', $campaign->getKey())
            ->open()
            ->where('expires_at', '<=', now())
            ->update(['status' => PremiumOffer::STATUS_EXPIRED, 'updated_at' => now()]);
    }

    private function grant(User $user, PremiumOfferCampaign $campaign): ?PremiumOffer
    {
        $next = $this->nextStageFor($user, $campaign);

        if ($next === null) {
            return null;
        }

        [$stage, $attempt] = $next;
        $bps = PremiumOffer::LADDER_BPS[$stage - 1] ?? null;
        $plan = $campaign->plan;

        if ($bps === null) {
            return null;
        }

        if (! $this->priceIsSound($user, $plan, $bps, $campaign)) {
            return null;
        }

        // The ceiling counts buyers, not grants (owner, 2026-12-04): an offer that lapsed unseen
        // is granted again as a new attempt, and a cap that charged for each of those would close
        // the trial on far fewer people than the number it names.
        $firstOfferForBuyer = ! PremiumOffer::query()
            ->where('user_id', $user->getKey())
            ->where('campaign_id', $campaign->getKey())
            ->exists();

        if ($firstOfferForBuyer && ! $this->claimCapSlot($campaign)) {
            $this->analytics->recordUserEvent('offer_eligible_not_granted', $user, 'cap');

            return null;
        }

        try {
            return DB::transaction(function () use ($user, $campaign, $plan, $stage, $attempt, $bps): PremiumOffer {
                $expiresAt = now()->copy()->addHours(max(1, $campaign->offer_lifetime_hours));
                $promo = $this->mintCode($plan, $bps, $expiresAt);

                return PremiumOffer::query()->create([
                    'public_id' => $this->publicId(),
                    'user_id' => $user->getKey(),
                    'campaign_id' => $campaign->getKey(),
                    'plan_id' => $plan->getKey(),
                    'stage' => $stage,
                    'attempt' => $attempt,
                    'discount_bps' => $bps,
                    'promo_code_id' => $promo->getKey(),
                    'status' => PremiumOffer::STATUS_GRANTED,
                    'granted_at' => now(),
                    'expires_at' => $expiresAt,
                ]);
            });
        } catch (QueryException $exception) {
            // Two tabs asked at once and the unique key kept the first. Release the slot this
            // request claimed, or the cap would drain without an offer behind it.
            if ($firstOfferForBuyer) {
                $this->releaseCapSlot($campaign);
            }

            Log::info('offer.grant_raced', ['user_id' => (int) $user->getKey(), 'campaign_id' => (int) $campaign->getKey()]);

            return $this->openOfferFor($user, $campaign);
        } catch (\Throwable $exception) {
            // The slot is claimed before this transaction opens, so every other failure between
            // the two statements would leave the cap drained with no offer behind it, and the
            // counter is reachable from no admin surface.
            if ($firstOfferForBuyer) {
                $this->releaseCapSlot($campaign);
            }

            throw $exception;
        }
    }

    /**
     * Which stage this buyer is due, and which attempt of it. Null when the ladder is finished
     * or the gap since their last refusal has not elapsed.
     *
     * @return array{0:int,1:int}|null
     */
    private function nextStageFor(User $user, PremiumOfferCampaign $campaign): ?array
    {
        $last = PremiumOffer::query()
            ->where('user_id', $user->getKey())
            ->where('campaign_id', $campaign->getKey())
            ->orderByDesc('stage')
            ->orderByDesc('attempt')
            ->first();

        if (! $last instanceof PremiumOffer) {
            return [1, 1];
        }

        // A revoke costs the buyer no stage either: it answers a price campaign the buyer never
        // saw, and a ladder that stops there would end for good, with nothing in the data saying
        // so. A revoke that followed a purchase cannot reach here, because the purchase silences
        // the buyer and `hasEverPaid()` refuses before a grant is attempted.
        if (in_array($last->status, [PremiumOffer::STATUS_EXPIRED, PremiumOffer::STATUS_REVOKED], true)) {
            return [$last->stage, $last->attempt + 1];
        }

        if ($last->status !== PremiumOffer::STATUS_DISMISSED || $last->isFinalStage()) {
            return null;
        }

        if ($last->next_stage_at === null || $last->next_stage_at->greaterThan(now())) {
            return null;
        }

        return [$last->stage + 1, 1];
    }

    /**
     * Two invariants, both of which would otherwise charge a figure the modal never showed.
     * O-1: a live plan price campaign on this plan is kept by `quote()` over a promo whenever it
     * is the larger of the two, and the loser is dropped silently. O-2: the stage percentage is
     * taken off the base plus the rail's markup, so only a zero markup makes "30% off" mean 30%
     * off the plan's own price.
     */
    private function priceIsSound(User $user, Plan $plan, int $bps, PremiumOfferCampaign $campaign): bool
    {
        if ($this->campaigns->liveCampaignFor($plan) !== null) {
            Log::error('offer.campaign_conflict', ['plan_id' => (int) $plan->getKey()]);
            $this->analytics->recordUserEvent('offer_eligible_not_granted', $user, 'campaign_conflict');

            return false;
        }

        $quote = $this->checkout->quote($plan, $user, null, self::RAIL);

        if ((int) $quote['provider_markup_amount_minor'] !== 0) {
            Log::error('offer.rail_markup_not_zero', [
                'plan_id' => (int) $plan->getKey(),
                'markup_minor' => (int) $quote['provider_markup_amount_minor'],
            ]);

            return false;
        }

        $beforeMinor = (int) $quote['amount_before_minor'];
        $afterMinor = $beforeMinor - $this->discountMinor($beforeMinor, $bps);

        if ($afterMinor < $campaign->min_charge_minor) {
            Log::error('offer.below_minimum_charge', [
                'plan_id' => (int) $plan->getKey(),
                'discount_bps' => $bps,
                'amount_after_minor' => $afterMinor,
                'min_charge_minor' => $campaign->min_charge_minor,
            ]);

            return false;
        }

        return true;
    }

    /**
     * The same arithmetic {@see CheckoutService::discountAmountMinor()} applies, so the figure
     * the modal shows and the figure the quote takes off cannot drift apart.
     */
    public function discountMinor(int $amountMinor, int $bps): int
    {
        return intdiv(($amountMinor * max(0, min(10000, $bps))) + 5000, 10000);
    }

    /**
     * The three figures the modal renders, taken from the one quote the checkout will charge
     * against. Computing them any other way is how a struck price, a percentage chip and a
     * total end up disagreeing on one screen.
     *
     * @return array{before_minor:int, discount_minor:int, after_minor:int, per_month_minor:int, currency:string}|null
     */
    public function displayAmounts(User $user, PremiumOffer $offer): ?array
    {
        $plan = $offer->plan;
        $code = (string) $offer->promoCode?->code;

        if ($code === '') {
            return null;
        }

        // Six conditions inside `resolvePromo()` answer with a `ValidationException`, and this
        // call runs while a page is rendering, where one of them is a 500. Any refusal of the
        // generated code means this offer can no longer be quoted: it is revoked and the page
        // renders without it.
        try {
            $quote = $this->checkout->quote($plan, $user, $code, self::RAIL);
        } catch (ValidationException $exception) {
            Log::warning('offer.quote_refused', ['offer_id' => (int) $offer->getKey()]);
            $this->revoke($offer, 'quote_refused');

            return null;
        }

        if ((int) $quote['discount_amount_minor'] <= 0) {
            return null;
        }

        $months = max(1, (int) $plan->duration_months);
        $afterMinor = (int) $quote['amount_after_minor'];

        return [
            'before_minor' => (int) $quote['amount_before_minor'],
            'discount_minor' => (int) $quote['discount_amount_minor'],
            'after_minor' => $afterMinor,
            // Rounded up to a whole unit of the currency: a monthly equivalent rounded down
            // advertises a rate cheaper than the buyer is charged, which is the one direction
            // this figure may not move, and a fractional soum is not a figure anyone reads.
            'per_month_minor' => (int) (ceil($afterMinor / $months / Money::SCALE) * Money::SCALE),
            'currency' => (string) $quote['currency'],
        ];
    }

    /**
     * Conditional in one statement. A `count(*) < cap` read, even inside a transaction, lets two
     * grants read the same count and both commit past the ceiling.
     */
    private function claimCapSlot(PremiumOfferCampaign $campaign): bool
    {
        return PremiumOfferCampaign::query()
            ->whereKey($campaign->getKey())
            ->whereColumn('granted_count', '<', 'granted_cap')
            ->update(['granted_count' => DB::raw('granted_count + 1'), 'updated_at' => now()]) === 1;
    }

    private function releaseCapSlot(PremiumOfferCampaign $campaign): void
    {
        PremiumOfferCampaign::query()
            ->whereKey($campaign->getKey())
            ->where('granted_count', '>', 0)
            ->update(['granted_count' => DB::raw('granted_count - 1'), 'updated_at' => now()]);
    }

    /**
     * The code is never shown, never sent and never typed. It is longer than every client-facing
     * promo input accepts, so it cannot be submitted through one even if it did leak, and it is
     * stored uppercase because {@see PromoCode::normalizeCode()} uppercases what it looks up.
     *
     * `max_uses` stays null: a reservation is released only by the token rail's own failure
     * path, so a `max_uses` of one would let an abandoned checkout burn the offer for good.
     * `per_user_limit` is the real bound, and it is re-checked under a row lock at redemption.
     */
    private function mintCode(Plan $plan, int $bps, \DateTimeInterface $expiresAt): PromoCode
    {
        $promo = PromoCode::query()->create([
            'code' => strtoupper(bin2hex(random_bytes(self::CODE_BYTES))),
            'type' => 'percent',
            'value_minor' => $bps,
            'currency' => 'UZS',
            'max_uses' => null,
            'per_user_limit' => 1,
            'starts_at' => now(),
            'ends_at' => $expiresAt,
            'is_active' => true,
        ]);

        $promo->plans()->sync([$plan->getKey()]);

        return $promo;
    }

    private function publicId(): string
    {
        return bin2hex(random_bytes(12));
    }

    /**
     * Re-read before the offer is shown, clicked or charged, not only when it was granted: a
     * campaign started after the grant would otherwise take the quote over without a word.
     */
    public function conflictFree(PremiumOffer $offer): bool
    {
        // The purchase is what ends the programme for this buyer, and it is read here rather
        // than only at the grant: an offer left open after its own code was redeemed is quoted
        // again on the next page render, and the per-user limit then throws out of that render.
        if ($this->isSpent($offer)) {
            $this->revoke($offer, 'purchased');

            return false;
        }

        $plan = $offer->plan;

        if ($this->campaigns->liveCampaignFor($plan) === null) {
            return true;
        }

        $this->revoke($offer, 'campaign_conflict');

        return false;
    }

    /**
     * Either half is enough. The paid intent covers a purchase made on any route; the redemption
     * row covers this offer's own code and is the row the quote's per-user limit reads.
     */
    private function isSpent(PremiumOffer $offer): bool
    {
        $paid = DB::table('payment_intents')
            ->where('user_id', $offer->user_id)
            ->where('status', 'paid')
            ->exists();

        if ($paid) {
            return true;
        }

        return $offer->promo_code_id !== null && DB::table('promo_code_redemptions')
            ->where('promo_code_id', $offer->promo_code_id)
            ->where('user_id', $offer->user_id)
            ->exists();
    }

    /**
     * DB-03: the terminal write the programme never had. Called from the confirmed-payment
     * transaction, so a sold offer is recorded as sold rather than swept to `expired` beside the
     * offers nobody answered, and the buyer is silenced for good on the spot.
     */
    public function settleForIntent(int $paymentIntentId): void
    {
        $offer = PremiumOffer::query()
            ->where('payment_intent_id', $paymentIntentId)
            ->orderByDesc('id')
            ->first();

        // A buyer who submits twice holds two payable intents, and the binding follows the
        // newer one, so the older intent can be the one that pays. The generated code is
        // one-to-one with the offer and the intent carries its id, which is what finds it then.
        if (! $offer instanceof PremiumOffer) {
            $metadata = DB::table('payment_intents')->where('id', $paymentIntentId)->value('metadata');
            $promoId = (int) data_get(is_string($metadata) ? json_decode($metadata, true) : $metadata, 'promo.id');

            if ($promoId > 0) {
                $offer = PremiumOffer::query()
                    ->where('promo_code_id', $promoId)
                    ->orderByDesc('id')
                    ->first();
            }
        }

        if (! $offer instanceof PremiumOffer || $offer->status === PremiumOffer::STATUS_PURCHASED) {
            return;
        }

        DB::transaction(function () use ($offer): void {
            $offer->forceFill([
                'status' => PremiumOffer::STATUS_PURCHASED,
                'purchased_at' => now(),
                'next_stage_at' => null,
            ])->save();

            $this->silence((int) $offer->user_id, PremiumOfferSuppression::REASON_PURCHASED, null);
            $this->revokeOpenOffersFor((int) $offer->user_id, 'purchased', (int) $offer->getKey());
        });

        $this->recordOnce($offer, PremiumOfferEvent::PURCHASED);
    }

    /**
     * Which surface put the offer in front of the buyer. The impression stays one row per offer,
     * because `premium_offer_events` is deliberately unique on that pair, so a second surface
     * showing the same offer cannot be told from the first there; this is a separate daily
     * counter rather than a context added to `offer_shown`, whose shape the fold already reads.
     */
    public function recordSurface(PremiumOffer $offer, string $surface): void
    {
        if (! in_array($surface, [self::SURFACE_OVERLAY, self::SURFACE_CREATION_LIMIT], true)) {
            return;
        }

        if ($this->analytics->isImpersonating()) {
            return;
        }

        $this->analytics->recordUserEvent('offer_surface_'.$surface, $offer->user, 'stage:'.$offer->stage);
    }

    public function markShown(PremiumOffer $offer): void
    {
        if ($this->analytics->isImpersonating()) {
            return;
        }

        if ($offer->status === PremiumOffer::STATUS_GRANTED) {
            $this->move($offer, [PremiumOffer::STATUS_GRANTED], [
                'status' => PremiumOffer::STATUS_SHOWN,
                'first_shown_at' => now(),
            ]);
        }

        $this->recordOnce($offer, PremiumOfferEvent::SHOWN);
    }

    /**
     * X and Escape always dismiss, including after the buyer has opened the payment dialog once:
     * a clicked offer stays on screen for the rest of its 72 hours otherwise, and the close
     * button does nothing at all (owner, 2026-12-05). A dismissal after a click still settles if
     * the payment lands — {@see settleForIntent()} reads the link, not the status.
     */
    public function dismiss(PremiumOffer $offer): void
    {
        if (! in_array($offer->status, PremiumOffer::openStatuses(), true)) {
            return;
        }

        $campaign = $offer->campaign;
        $final = $offer->isFinalStage();

        $dismissed = DB::transaction(function () use ($offer, $campaign, $final): bool {
            $moved = $this->move($offer, PremiumOffer::openStatuses(), [
                'status' => PremiumOffer::STATUS_DISMISSED,
                'dismissed_at' => now(),
                'next_stage_at' => $final
                    ? null
                    : now()->copy()->addDays(max(1, (int) $campaign->stage_gap_days)),
            ]);

            if ($moved && $final) {
                $this->silence(
                    (int) $offer->user_id,
                    PremiumOfferSuppression::REASON_LADDER_REFUSED,
                    now()->copy()->addDays(max(1, (int) $campaign->cooldown_days)),
                );
            }

            return $moved;
        });

        if ($dismissed) {
            $this->recordOnce($offer, PremiumOfferEvent::DISMISSED);
        }
    }

    public function click(PremiumOffer $offer): bool
    {
        if (! $offer->isOpenAt(now()) || ! $this->conflictFree($offer)) {
            return false;
        }

        if ($offer->status !== PremiumOffer::STATUS_CLICKED && ! $this->move($offer, PremiumOffer::openStatuses(), [
            'status' => PremiumOffer::STATUS_CLICKED,
            'clicked_at' => now(),
        ])) {
            return false;
        }

        $this->recordOnce($offer, PremiumOfferEvent::CLICKED);

        return true;
    }

    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $attributes
     */
    private function move(PremiumOffer $offer, array $from, array $attributes): bool
    {
        $moved = PremiumOffer::query()
            ->whereKey($offer->getKey())
            ->whereIn('status', $from)
            ->update($attributes) === 1;

        if ($moved) {
            $offer->forceFill($attributes)->syncOriginalAttributes(array_keys($attributes));
        }

        return $moved;
    }

    /**
     * Bound at intent creation, not at confirmation: the offer records which order it was
     * carried into, and whether that order was paid is the intent's own status. There is no
     * second place for the two to disagree, and no event whose loss would leave a paid
     * purchase unattributed.
     *
     * A buyer who has paid is refused by {@see self::hasEverPaid()} on every later grant, so
     * attribution is a measurement concern here and not the thing that stops a second offer.
     */
    public function attachIntent(PremiumOffer $offer, int $paymentIntentId): void
    {
        // A paid intent is never displaced, and an unpaid one never pins the offer: a buyer who
        // submits twice pays the second intent, and a binding frozen on the first would leave
        // that sale with nothing to settle it.
        if ((int) $offer->payment_intent_id === $paymentIntentId) {
            return;
        }

        if ($offer->payment_intent_id !== null && $this->intentIsPaid((int) $offer->payment_intent_id)) {
            return;
        }

        $offer->forceFill(['payment_intent_id' => $paymentIntentId])->save();
    }

    public function revokeOpenOffersFor(int $userId, string $reason, ?int $exceptOfferId = null): void
    {
        PremiumOffer::query()
            ->where('user_id', $userId)
            ->when($exceptOfferId !== null, fn (Builder $query) => $query->whereKeyNot($exceptOfferId))
            ->open()
            ->update(['status' => PremiumOffer::STATUS_REVOKED, 'updated_at' => now()]);

        Log::info('offer.revoked', ['user_id' => $userId, 'reason' => $reason]);
    }

    private function intentIsPaid(int $paymentIntentId): bool
    {
        return DB::table('payment_intents')
            ->where('id', $paymentIntentId)
            ->where('status', 'paid')
            ->exists();
    }

    private function revoke(PremiumOffer $offer, string $reason): void
    {
        // A settlement that commits between this row being read and this write landing must not
        // be overwritten: the sale is the terminal state, and a revoke over it would record the
        // purchase as a non-purchase for the second time.
        if (! in_array($offer->fresh()?->status, [PremiumOffer::STATUS_GRANTED, PremiumOffer::STATUS_SHOWN, PremiumOffer::STATUS_CLICKED], true)) {
            return;
        }

        $offer->forceFill(['status' => PremiumOffer::STATUS_REVOKED])->save();
        Log::info('offer.revoked', ['offer_id' => (int) $offer->getKey(), 'reason' => $reason]);
    }

    private function silence(int $userId, string $reason, ?\DateTimeInterface $until): void
    {
        // One statement, because `updateOrCreate` reads and then inserts: two final dismissals
        // arriving together both pass the read and the loser dies on the unique key, rolling
        // back the dismissal it was recording.
        PremiumOfferSuppression::query()->upsert(
            [[
                'user_id' => $userId,
                'reason' => $reason,
                'silenced_until' => $until,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['user_id'],
            ['reason', 'silenced_until', 'updated_at'],
        );
    }

    /**
     * The daily counter is incremented only on the first insert of this pair, because the fold
     * it lands in cannot tell two attempts of one stage apart.
     */
    private function recordOnce(PremiumOffer $offer, string $event): void
    {
        try {
            PremiumOfferEvent::query()->create([
                'offer_id' => $offer->getKey(),
                'event' => $event,
                'occurred_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Only the duplicate of the unique pair is de-duplication. A deadlock or a lock-wait
            // timeout rolls the whole transaction back, and this runs inside the payment
            // confirmation's own transaction, so swallowing one would answer the provider with a
            // success for a payment that was discarded.
            return;
        }

        DB::afterCommit(fn () => $this->analytics->recordUserEvent('offer_'.$event, $offer->user, 'stage:'.$offer->stage));
    }
}
