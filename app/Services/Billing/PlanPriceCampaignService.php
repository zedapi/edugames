<?php

namespace App\Services\Billing;

use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\PlanPriceCampaignHold;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The launch campaign's one reader and one writer. A campaign is a price that an active
 * hold restores; everything that freezes a recurring amount asks this service nothing,
 * because {@see CheckoutService::quote()} takes the decision as an explicit flag.
 */
class PlanPriceCampaignService
{
    /**
     * The rails a campaign amount may be charged on. `paynet` belongs here (owner row O-286):
     * a checkout started on the site hands Paynet an explicit amount, and the campaign is what
     * brings that amount back onto one of Paynet's own tariff buttons, which is all the
     * terminal can collect. A buyer who walks up to the terminal instead presses a button
     * directly, and {@see PaynetTariffService} is what makes that resolve (O-287).
     */
    public const PROVIDERS = ['click', 'click_card', 'lemon_squeezy', 'paynet'];

    /**
     * Every buyer's local day, whatever their own clock says: the repository holds no
     * per-user timezone, and a campaign that reaches international buyers would otherwise
     * give two buyers different numbers of windows for the same calendar day.
     */
    private const TIMEZONE = 'Asia/Tashkent';

    /**
     * Per-request memo of the live campaign per plan, so a checkout page that quotes every
     * plan for one rail does not re-query the window for each card.
     *
     * @var array<int, PlanPriceCampaign|null>
     */
    private array $liveCampaignCache = [];

    /**
     * @var array<string, PlanPriceCampaignHold|null>
     */
    private array $holdCache = [];

    public function appliesToProvider(string $providerCode): bool
    {
        return in_array(strtolower(trim($providerCode)), self::PROVIDERS, true);
    }

    public function localDay(?\DateTimeInterface $moment = null): string
    {
        return ($moment === null ? now() : Carbon::instance($moment))
            ->copy()
            ->timezone(self::TIMEZONE)
            ->toDateString();
    }

    /**
     * @return Collection<int, PlanPriceCampaign>
     */
    public function liveCampaigns(): Collection
    {
        return PlanPriceCampaign::query()
            ->liveAt(now())
            ->orderBy('plan_id')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * The one campaign live for this plan. Two overlapping live campaigns are an admin
     * mistake the form refuses; reaching here anyway pays the list price rather than
     * guessing which amount the buyer was shown.
     */
    public function liveCampaignFor(Plan $plan): ?PlanPriceCampaign
    {
        $planId = (int) $plan->getKey();

        if (array_key_exists($planId, $this->liveCampaignCache)) {
            return $this->liveCampaignCache[$planId];
        }

        $campaigns = PlanPriceCampaign::query()
            ->liveAt(now())
            ->where('plan_id', $planId)
            ->limit(2)
            ->get();

        if ($campaigns->count() > 1) {
            Log::error('billing.campaign.overlapping_live_campaigns', [
                'plan_id' => $planId,
                'campaign_ids' => $campaigns->pluck('id')->all(),
            ]);

            return $this->liveCampaignCache[$planId] = null;
        }

        return $this->liveCampaignCache[$planId] = $campaigns->first();
    }

    /**
     * The reduction this buyer may actually be charged at on this rail, or zero. A campaign
     * whose amount has grown into the plan's base price is refused outright instead of being
     * clamped: a clamped campaign would quietly confirm a free subscription (R-B.2).
     */
    public function discountMinorFor(Plan $plan, User $user, string $providerCode): int
    {
        $campaign = $this->chargeableCampaignFor($plan, $user, $providerCode);

        return $campaign === null ? 0 : (int) $campaign->amount_minor;
    }

    public function chargeableCampaignFor(Plan $plan, User $user, string $providerCode): ?PlanPriceCampaign
    {
        if (! $this->appliesToProvider($providerCode)) {
            return null;
        }

        $campaign = $this->liveCampaignFor($plan);

        if ($campaign === null) {
            return null;
        }

        if ((int) $campaign->amount_minor >= (int) $plan->price_minor) {
            Log::error('billing.campaign.amount_reaches_base_price', [
                'plan_id' => (int) $plan->getKey(),
                'campaign_id' => (int) $campaign->getKey(),
                'amount_minor' => (int) $campaign->amount_minor,
                'base_amount_minor' => (int) $plan->price_minor,
            ]);

            return null;
        }

        return $this->liveHoldFor($user, $campaign) === null ? null : $campaign;
    }

    /**
     * This buyer had this plan's window on this rail and it has closed. The client cannot
     * infer it: a rail the campaign never applies to also quotes no reduction, and telling
     * the buyer the window closed there would be a lie. So the quote carries the fact.
     */
    public function holdLapsedFor(User $user, Plan $plan, string $providerCode): bool
    {
        if (! $this->appliesToProvider($providerCode)) {
            return false;
        }

        $campaign = $this->liveCampaignFor($plan);

        if ($campaign === null) {
            return false;
        }

        $hold = $this->holdFor($user, $campaign);

        return $hold !== null && ! $hold->isLiveAt(now());
    }

    public function liveHoldFor(User $user, PlanPriceCampaign $campaign): ?PlanPriceCampaignHold
    {
        $hold = $this->holdFor($user, $campaign);

        return $hold !== null && $hold->isLiveAt(now()) ? $hold : null;
    }

    /**
     * This buyer's hold on this campaign for the current local day, lapsed or not.
     */
    public function holdFor(User $user, PlanPriceCampaign $campaign): ?PlanPriceCampaignHold
    {
        $key = ((int) $user->getKey()).':'.((int) $campaign->getKey()).':'.$this->localDay();

        if (array_key_exists($key, $this->holdCache)) {
            return $this->holdCache[$key];
        }

        return $this->holdCache[$key] = PlanPriceCampaignHold::query()
            ->where('user_id', $user->getKey())
            ->where('campaign_id', $campaign->getKey())
            ->where('lapsed_on', $this->localDay())
            ->first();
    }

    /**
     * Open this buyer's window on the campaign of the plan they opened checkout on, once per
     * local day. Scoped to that one plan on purpose: opening every live campaign's window at
     * once would spend the premium and VIP windows for a buyer who only looked at plus, and
     * they would be quoted the list price for a campaign they were never shown. The row is
     * never re-dated and never extended, so a second call inside the same day returns the
     * window the buyer already has.
     */
    public function startHold(User $user, Plan $plan): ?PlanPriceCampaignHold
    {
        $campaign = $this->liveCampaignFor($plan);

        if ($campaign === null) {
            return null;
        }

        $existing = $this->holdFor($user, $campaign);

        if ($existing instanceof PlanPriceCampaignHold) {
            return $existing;
        }

        $day = $this->localDay();
        $now = now();

        try {
            $hold = DB::transaction(fn (): PlanPriceCampaignHold => PlanPriceCampaignHold::query()->create([
                'user_id' => $user->getKey(),
                'campaign_id' => $campaign->getKey(),
                'started_at' => $now,
                'expires_at' => $this->windowEndFor($campaign, $now),
                'lapsed_on' => $day,
            ]));
        } catch (QueryException) {
            // Two tabs opened the modal at once; the unique key kept the first window.
            $hold = PlanPriceCampaignHold::query()
                ->where('user_id', $user->getKey())
                ->where('campaign_id', $campaign->getKey())
                ->where('lapsed_on', $day)
                ->first();
        }

        $this->holdCache[((int) $user->getKey()).':'.((int) $campaign->getKey()).':'.$day] = $hold;

        return $hold;
    }

    /**
     * Re-open this buyer's closed window on this plan's campaign, because they asked for it.
     * Owner decision 2026-11-20 (O-14): the window may be re-opened as often as the buyer
     * presses the button, always for the campaign's own length. The row is re-dated rather
     * than duplicated, so the local day still carries one row per buyer per campaign and the
     * durable record O-12 resolves provider-origin payments against is unchanged. A window
     * that is still live is returned untouched: a press inside it would otherwise push out
     * the countdown the buyer is already watching.
     */
    public function restartHold(User $user, Plan $plan): ?PlanPriceCampaignHold
    {
        $campaign = $this->liveCampaignFor($plan);

        if ($campaign === null) {
            return null;
        }

        $hold = $this->holdFor($user, $campaign);

        if (! $hold instanceof PlanPriceCampaignHold) {
            return $this->startHold($user, $plan);
        }

        if ($hold->isLiveAt(now())) {
            return $hold;
        }

        $now = now();

        $hold->fill([
            'started_at' => $now,
            'expires_at' => $this->windowEndFor($campaign, $now),
        ])->save();

        return $hold;
    }

    /**
     * The campaign's own length, but never past the campaign's end and never past the local
     * midnight the row is dated to: beyond either the quote stops carrying the amount while
     * the page is still counting down, and the buyer would be refused at submit against a
     * screen that still showed the reduced total.
     */
    private function windowEndFor(PlanPriceCampaign $campaign, Carbon $now): Carbon
    {
        $end = $now->copy()->addMinutes($campaign->holdMinutes());
        $midnight = $now->copy()->timezone(self::TIMEZONE)->startOfDay()->addDay();

        foreach ([$campaign->ends_at, $midnight] as $limit) {
            if ($limit !== null && $limit->getTimestamp() < $end->getTimestamp()) {
                $end = $now->copy()->setTimestamp($limit->getTimestamp());
            }
        }

        return $end;
    }

    /**
     * The campaigns whose amount still resolves a payment the provider already took. The time
     * window is deliberately not applied: a buyer typing the amount into the Click app has no
     * session, so the amount is the only thing the platform can read, and owner decision
     * 2026-11-20 is that it keeps granting the plan. What ends it is the admin withdrawing the
     * campaign — `is_active` — not the clock, which is also what §5's "the campaign is data:
     * it starts, ends and is withdrawn from the admin panel" says. The buyer-facing discount
     * is unaffected: that still needs a live window and a live hold.
     *
     * @return Collection<int, PlanPriceCampaign>
     */
    public function resolvableCampaigns(): Collection
    {
        return PlanPriceCampaign::query()
            ->where('is_active', true)
            ->where('amount_minor', '>', 0)
            ->orderBy('plan_id')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * The same set narrowed to the one payer and the one rail. O-12 keeps an amount resolving
     * after the window closed; it does not open the amount to a rail the campaign never ran
     * on, nor to a buyer who never held a window, nor to a campaign activated before it
     * starts. A hold row is the record of all three: `startHold()` writes it only inside a
     * live window on a rail the modal showed, and the row is durable, so a buyer who held the
     * window keeps resolving while the campaign stands.
     *
     * @return Collection<int, PlanPriceCampaign>
     */
    public function resolvableCampaignsFor(User $payer, string $providerCode): Collection
    {
        if (! $this->appliesToProvider($providerCode)) {
            return collect();
        }

        $campaigns = $this->resolvableCampaigns();

        if ($campaigns->isEmpty()) {
            return collect();
        }

        $held = PlanPriceCampaignHold::query()
            ->where('user_id', $payer->getKey())
            ->whereIn('campaign_id', $campaigns->map(fn (PlanPriceCampaign $campaign): int => (int) $campaign->getKey())->all())
            ->pluck('campaign_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return $campaigns
            ->filter(fn (PlanPriceCampaign $campaign): bool => in_array((int) $campaign->getKey(), $held, true))
            ->values();
    }

    /**
     * The public plans a provider-origin payment of this exact amount could be paying for
     * through a campaign of this payer's own, on a rail the campaign runs on. Without it every
     * 29 000 paid from the Click app after the raise resolves to no plan at all: money taken,
     * nothing granted.
     *
     * @return Collection<int, Plan>
     */
    public function publicPlansAtCampaignAmountMinor(int $amountMinor, User $payer, string $providerCode): Collection
    {
        $campaigns = $amountMinor <= 0 ? collect() : $this->resolvableCampaignsFor($payer, $providerCode);

        if ($campaigns->isEmpty()) {
            return collect();
        }

        return Plan::query()
            ->whereIn('id', $campaigns->pluck('plan_id')->unique()->all())
            ->where('is_active', true)
            ->where('is_public', true)
            ->where('is_team', false)
            // Both legacy rails settle in soum and the caller matched a soum figure; a plan
            // listed in another currency is not comparable to it.
            ->where(fn (Builder $soum) => $soum->whereNull('currency')->orWhere('currency', 'UZS'))
            ->get()
            ->filter(fn (Plan $plan): bool => $campaigns
                ->where('plan_id', (int) $plan->getKey())
                ->contains(fn (PlanPriceCampaign $campaign): bool => (int) $campaign->amount_minor < (int) $plan->price_minor
                    && (int) $plan->price_minor - (int) $campaign->amount_minor === $amountMinor))
            ->values();
    }

    /**
     * The campaigns that would overlap the given window on the same plan. The admin form
     * refuses the second one rather than letting two live amounts race for the same buyer.
     *
     * @return Collection<int, PlanPriceCampaign>
     */
    public function overlappingCampaigns(int $planId, ?\DateTimeInterface $startsAt, ?\DateTimeInterface $endsAt, ?int $ignoreId = null): Collection
    {
        return PlanPriceCampaign::query()
            ->where('plan_id', $planId)
            ->where('is_active', true)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->get()
            ->filter(fn (PlanPriceCampaign $campaign): bool => $campaign->overlaps($startsAt, $endsAt))
            ->values();
    }
}
