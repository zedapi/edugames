<?php

namespace App\Services\Referrals;

use App\Models\FeatureCredit;
use App\Models\Plan;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\SubscriptionQueue;
use App\Enums\SubscriptionStatus;
use Illuminate\Support\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReferralRewardService
{
    /**
     * Credits for every qualified referral that has none, then one PLUS block for every
     * `plus_interval`-th invite. Credits key on the referral that earned them, so a rate
     * change, a void or a deleted invitee never collides with an existing row and never burns
     * a future earning slot; blocks are counted, never positioned, so the same five invites
     * are never paid twice.
     */
    public function settle(?User $referrer): void
    {
        if ($referrer === null || ! (bool) config('edugames.referral.enabled', false)) {
            return;
        }

        DB::transaction(function () use ($referrer): void {
            $locked = User::query()->whereKey($referrer->getKey())->lockForUpdate()->first();

            if (! $locked instanceof User) {
                return;
            }

            $qualified = Referral::query()
                ->where('referrer_user_id', $locked->getKey())
                ->where('status', Referral::STATUS_QUALIFIED)
                ->orderBy('qualified_at')
                ->orderBy('id')
                ->get();

            $this->grantCredits($locked, $qualified);
            $this->grantMilestones($locked, $qualified);
        });
    }

    public function grantInviteeReward(User $invitee, Referral $referral): void
    {
        $amount = max(0, (int) config('edugames.referral.invitee_credits', 0));

        if ($amount <= 0 || ! (bool) config('edugames.referral.enabled', false)) {
            return;
        }

        $credits = [];

        foreach (array_keys((array) config('edugames.referral.credits', [])) as $feature) {
            $credits[(string) $feature] = $amount;
        }

        if ($credits === []) {
            return;
        }

        DB::transaction(function () use ($invitee, $referral, $credits): void {
            $existing = ReferralReward::query()
                ->where('user_id', $invitee->getKey())
                ->where('reason', ReferralReward::REASON_INVITEE_CREDITS)
                ->where('referral_id', $referral->getKey())
                ->exists();

            if ($existing) {
                return;
            }

            ReferralReward::query()->create([
                'user_id' => $invitee->getKey(),
                'reason' => ReferralReward::REASON_INVITEE_CREDITS,
                'referral_id' => $referral->getKey(),
                'days' => 0,
                'credits' => $credits,
                'granted_at' => Carbon::now(),
            ]);

            $this->addCredits($invitee, $credits);
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Referral>  $qualified
     */
    private function grantCredits(User $referrer, $qualified): void
    {
        $paid = ReferralReward::query()
            ->where('user_id', $referrer->getKey())
            ->where('reason', ReferralReward::REASON_CREDITS)
            ->pluck('referral_id')
            ->filter()
            ->all();

        foreach ($qualified as $referral) {
            if (in_array((int) $referral->getKey(), array_map('intval', $paid), true)) {
                continue;
            }

            /** @var array<string, int> $credits */
            $credits = [];

            foreach ((array) ($referral->credit_amounts ?? []) as $feature => $amount) {
                $amount = (int) $amount;

                if ($amount > 0) {
                    $credits[(string) $feature] = $amount;
                }
            }

            if ($credits === []) {
                continue;
            }

            ReferralReward::query()->create([
                'user_id' => $referrer->getKey(),
                'reason' => ReferralReward::REASON_CREDITS,
                'referral_id' => $referral->getKey(),
                'days' => 0,
                'credits' => $credits,
                'granted_at' => Carbon::now(),
            ]);

            $this->addCredits($referrer, $credits);
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Referral>  $qualified
     */
    private function grantMilestones(User $referrer, $qualified): void
    {
        $interval = max(0, (int) config('edugames.referral.plus_interval', 5));
        $days = max(0, (int) config('edugames.referral.plus_days', 30));

        if ($interval === 0 || $days === 0) {
            return;
        }

        $earned = intdiv($qualified->count(), $interval);

        if ($earned === 0) {
            return;
        }

        $granted = ReferralReward::query()
            ->where('user_id', $referrer->getKey())
            ->where('reason', ReferralReward::REASON_PLUS_MILESTONE)
            ->get();

        // How many blocks are owed is a count against a count. The row a block is filed under
        // is only its provenance: a void or a re-dated qualification moves every position after
        // it, so a block whose crossing referral has moved is still a block already paid.
        $owed = $earned - $granted->count();

        if ($owed <= 0) {
            return;
        }

        $paid = $granted
            ->pluck('referral_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->all();

        $unpaid = [];

        for ($milestone = 1; $milestone <= $earned; $milestone++) {
            $crossing = $qualified->get($milestone * $interval - 1);

            if ($crossing instanceof Referral && ! in_array((int) $crossing->getKey(), $paid, true)) {
                $unpaid[] = $crossing;
            }
        }

        foreach (array_slice($unpaid, -$owed) as $crossing) {
            $subscription = $this->grantPlusDays($referrer, $days);

            ReferralReward::query()->create([
                'user_id' => $referrer->getKey(),
                'reason' => ReferralReward::REASON_PLUS_MILESTONE,
                'referral_id' => $crossing->getKey(),
                'days' => $days,
                'credits' => null,
                'subscription_id' => $subscription?->getKey(),
                'granted_at' => Carbon::now(),
            ]);
        }
    }

    /**
     * Extends the referrer's existing referral-sourced tail row when there is one. A new row
     * per milestone would be a new usage bucket — `MaterialUsageService` keys one on
     * `subscription_id` and the period start — so it would hand out a fresh monthly quota
     * beside the credits this programme already grants.
     */
    private function grantPlusDays(User $referrer, int $days): ?Subscription
    {
        $plan = Plan::query()
            ->where('code', (string) config('edugames.referral.reward_plan_code', 'plus'))
            ->where('is_active', true)
            ->first();

        if (! $plan instanceof Plan) {
            Log::warning('referral.reward_plan_missing', [
                'code' => (string) config('edugames.referral.reward_plan_code', 'plus'),
            ]);

            return null;
        }

        $tail = Subscription::query()
            ->where('user_id', $referrer->getKey())
            ->where('plan_id', $plan->getKey())
            ->where('source', 'referral')
            ->whereNull('organization_subscription_id')
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->orderByRaw('COALESCE(current_period_ends_at, ends_at) DESC')
            ->lockForUpdate()
            ->first();

        $oldEnd = $tail?->effectivePeriodEndsAt();

        if ($tail instanceof Subscription && ($oldEnd === null || $oldEnd->isFuture())) {
            $newEnd = ($oldEnd ?? CarbonImmutable::now())->addDays($days);

            $tail->forceFill([
                'ends_at' => $newEnd,
                'current_period_ends_at' => $newEnd,
            ])->save();

            SubscriptionQueue::reflow($tail, $oldEnd, $newEnd);

            return $tail;
        }

        return $this->createStackedSubscription($referrer, $plan, $days);
    }

    private function createStackedSubscription(User $referrer, Plan $plan, int $days): Subscription
    {
        $now = CarbonImmutable::now();
        $anchor = $this->coverageAnchor($referrer, $now);

        if ($anchor === null) {
            app(FreeSubscriptionService::class)->standDownGrant($referrer);
            $anchor = $now;
        }

        $endsAt = $anchor->addDays($days);

        return Subscription::query()->create([
            'user_id' => $referrer->getKey(),
            'plan_id' => $plan->getKey(),
            'status' => SubscriptionStatus::Active->value,
            'source' => 'referral',
            'granted_by_admin_id' => null,
            'starts_at' => $anchor,
            'ends_at' => $endsAt,
            'current_period_starts_at' => $anchor,
            'current_period_ends_at' => $endsAt,
            'auto_renew' => false,
        ]);
    }

    /**
     * The admin grant path's anchor, not `SubscriptionQueue::rowsForUser()`: that one rests on
     * `locallyRenewed()`, which drops provider-managed rows and organization seats and carries
     * no date filter, so a Paddle subscriber would look uncovered and a stale access-granting
     * row would anchor a grant in the past.
     */
    private function coverageAnchor(User $referrer, CarbonImmutable $now): ?CarbonImmutable
    {
        $query = Subscription::query();
        $query->getQuery()->lockForUpdate();
        $query
            ->where('user_id', $referrer->getKey())
            ->whereNull('organization_subscription_id')
            ->where(fn ($live) => $live->heldOrQueuedAt($now)
                ->orWhere(fn ($grace) => $grace
                    ->whereIn('status', SubscriptionStatus::accessGrantingValues())
                    ->inRenewalRetryGrace($now)))
            ->whereHas('plan', fn ($plan) => $plan->where('code', '!=', FreeSubscriptionService::PLAN_CODE))
            ->orderByRaw('COALESCE(current_period_ends_at, ends_at) DESC');

        $active = $query->first();

        if (! $active instanceof Subscription) {
            return null;
        }

        $endsAt = $active->effectivePeriodEndsAt();

        if ($endsAt === null) {
            return null;
        }

        return $endsAt->lessThan($now) ? $now : CarbonImmutable::instance($endsAt);
    }

    /**
     * @param  array<string, int>  $credits
     */
    private function addCredits(User $user, array $credits): void
    {
        foreach ($credits as $feature => $amount) {
            if ($amount <= 0) {
                continue;
            }

            $row = FeatureCredit::query()->firstOrCreate(
                ['user_id' => $user->getKey(), 'feature_key' => (string) $feature],
                ['credits' => 0, 'consumed' => 0],
            );

            $row->increment('credits', $amount);
        }
    }
}
