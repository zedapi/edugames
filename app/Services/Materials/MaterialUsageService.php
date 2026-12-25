<?php

namespace App\Services\Materials;

use App\Exceptions\MaterialLimitException;
use App\Models\AiMaterialAttempt;
use App\Models\FeatureCredit;
use App\Models\FeatureUsage;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameSetQuota;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MaterialUsageService
{
    private const MIN_MONTHLY_WINDOW_DAYS = 15;

    private const MONTHLY_WINDOW_RULE_FROM = '2027-01-01 00:00:00';

    /**
     * Per-request memo of each account's lifetime grant row: the dashboard meters
     * eight creation surfaces in one render and every one of them asks for it.
     *
     * @var array<int, \App\Models\Subscription>
     */
    private array $grantSubscriptions = [];

    public function __construct(
        private readonly FreeSubscriptionService $freeSubscriptions,
    ) {}

    public function featureKeyForItemType(string $itemType): string
    {
        return str_replace('-', '_', $itemType);
    }

    /**
     * @return array{
     *     allowed: bool,
     *     limit: int|null,
     *     remaining: int|null,
     *     used: int,
     *     unlimited: bool,
     *     subscription: array{status: string, plan: array{code: string, name: string}|null, current_period_ends_at: string|null}|null,
     *     feature: string
     * }
     */
    public function snapshot(User $user, string $featureKey, string $scope = ''): array
    {
        // Users without an active subscription default to the free plan, and an
        // elapsed free grant is re-opened here on its own anchor, so the buckets it
        // already spent stay spent.
        $this->freeSubscriptions->ensure($user);

        $subscription = $user->loadMissing('activeSubscription.plan.features')->activeSubscription;
        $feature = $subscription ? $this->resolveFeature($subscription, $featureKey) : null;

        if (! $subscription || ! $feature) {
            // A referral credit raises a ceiling the plan already set; it never opens a feature
            // the plan omits, so this path stays closed however many credits the user holds.
            return [
                'allowed' => false,
                'limit' => 0,
                'remaining' => 0,
                'used' => 0,
                'credits' => 0,
                'unlimited' => false,
                'subscription' => null,
                'feature' => $featureKey,
            ];
        }

        $usage = $this->usageRecord($user, $subscription, $feature, $scope);
        $limit = $feature->unlimited ? null : max(0, (int) $feature->limit_value);
        $used = (int) $usage->used_count;
        $credits = $feature->unlimited ? 0 : $this->creditsRemaining($user, $featureKey);
        $remaining = $limit === null ? null : max(0, $limit - $used) + $credits;

        return [
            'allowed' => $feature->unlimited || ($remaining ?? 0) > 0,
            'limit' => $limit,
            'remaining' => $remaining,
            'used' => $used,
            'credits' => $credits,
            'unlimited' => (bool) $feature->unlimited,
            'subscription' => $this->subscriptionSummary($subscription),
            'feature' => $featureKey,
        ];
    }

    /**
     * Whether the plan lifts the meter outright. Unlike snapshot() this touches
     * no feature_usages row, so a caller deciding *whether* to meter cannot
     * create an unscoped bucket for a feature that is counted per scope.
     */
    public function unlimited(User $user, string $featureKey): bool
    {
        $this->freeSubscriptions->ensure($user);

        $subscription = $user->loadMissing('activeSubscription.plan.features')->activeSubscription;
        $feature = $subscription ? $this->resolveFeature($subscription, $featureKey) : null;

        return $feature instanceof PlanFeature && (bool) $feature->unlimited;
    }

    /**
     * Compact, response-safe view of the active subscription. The full model (with
     * plan.features and audit columns) is never needed by usage consumers and only
     * bloats the payload, so ship a minimal identity summary instead.
     *
     * The row key is deliberately absent: `subscriptions` carries no opaque identifier, so
     * handing each subscriber the sequential key discloses how many subscriptions exist.
     * No consumer reads it; the plan code identifies the entitlement.
     *
     * @return array{status: string, plan: array{code: string, name: string}|null, current_period_ends_at: string|null}|null
     */
    private function subscriptionSummary(?Subscription $subscription): ?array
    {
        if (! $subscription) {
            return null;
        }

        return [
            'status' => $subscription->status->value,
            'plan' => $subscription->plan ? [
                'code' => (string) $subscription->plan->code,
                'name' => (string) $subscription->plan->name,
            ] : null,
            'current_period_ends_at' => $subscription->current_period_ends_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{
     *     allowed: bool,
     *     limit: int|null,
     *     remaining: int|null,
     *     used: int,
     *     unlimited: bool,
     *     subscription: array{status: string, plan: array{code: string, name: string}|null, current_period_ends_at: string|null}|null,
     *     feature: string
     * }
     */
    public function consume(User $user, string $featureKey, string $scope = ''): array
    {
        return $this->reserve($user, $featureKey, $scope)['usage'];
    }

    /**
     * @return array{usage: array<string, mixed>, feature_usage_id: int, usage_unit: string}
     */
    public function reserve(User $user, string $featureKey, string $scope = ''): array
    {
        return DB::transaction(function () use ($user, $featureKey, $scope): array {
            $snapshot = $this->snapshot($user, $featureKey, $scope);

            if (! $snapshot['allowed']) {
                throw new MaterialLimitException(__('materials.errors.limit_reached'));
            }

            // snapshot() has already eager-loaded the active subscription on $user.
            /** @var Subscription $subscription */
            $subscription = $user->activeSubscription;
            $feature = $this->resolveFeature($subscription, $featureKey);

            if (! $feature instanceof PlanFeature) {
                throw new MaterialLimitException(__('materials.errors.limit_reached'));
            }

            $usage = $this->usageRecord($user, $subscription, $feature, $scope);

            // Re-read the counter under a row lock: snapshot() checked it outside any
            // lock, so two concurrent calls at remaining = 1 would both pass and both
            // increment past the limit.
            $locked = FeatureUsage::query()->whereKey($usage->getKey())->lockForUpdate()->first();
            $usedNow = (int) ($locked instanceof FeatureUsage ? $locked->used_count : $usage->used_count);

            $planExhausted = ! $snapshot['unlimited']
                && $snapshot['limit'] !== null
                && $usedNow >= (int) $snapshot['limit'];

            // The plan's own allowance is spent first, and a credit only once it is gone: the
            // reverse order would burn a credit that never expires to save an allowance the
            // next period reset hands back anyway.
            if ($planExhausted) {
                if (! $this->spendCredit($user, $featureKey)) {
                    throw new MaterialLimitException(__('materials.errors.limit_reached'));
                }

                // Recorded on the bucket, because rollback() cannot read it back off the
                // counters: used_count resets each period and consumed never does.
                $usage->increment('credits_used');
            } else {
                $usage->increment('used_count');
            }

            $snapshot['used'] = (int) $usage->fresh()->used_count;
            $snapshot['credits'] = $snapshot['unlimited'] ? 0 : $this->creditsRemaining($user, $featureKey);

            if (! $snapshot['unlimited'] && $snapshot['limit'] !== null) {
                $snapshot['remaining'] = max(0, (int) $snapshot['limit'] - $snapshot['used']) + $snapshot['credits'];
            }

            return [
                'usage' => $snapshot,
                'feature_usage_id' => (int) $usage->getKey(),
                'usage_unit' => $planExhausted ? 'credit' : 'plan',
            ];
        });
    }

    public function refundAttempt(User $user, AiMaterialAttempt $attempt): bool
    {
        $feature = AiMaterialAttempt::featureKeyFor($attempt->kind);

        if ($attempt->feature_usage_id === null || $attempt->usage_unit === null) {
            return $this->rollback($user, $feature);
        }

        return (bool) DB::transaction(function () use ($user, $attempt, $feature): bool {
            $row = FeatureUsage::query()
                ->whereKey($attempt->feature_usage_id)
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            if ($attempt->usage_unit === 'credit') {
                if ($row instanceof FeatureUsage && (int) $row->credits_used > 0) {
                    $row->decrement('credits_used');
                }

                return $this->refundCredit($user, $feature);
            }

            if (! $row instanceof FeatureUsage || (int) $row->used_count <= 0) {
                return false;
            }

            $row->decrement('used_count');

            return true;
        });
    }

    /**
     * Returns whether an allowance was actually given back: a gone subscription, a gone
     * feature and a count already at zero are all silent no-ops, and a caller that records
     * the refund must not record one that never happened.
     */
    public function rollback(User $user, string $featureKey, string $scope = ''): bool
    {
        return (bool) DB::transaction(function () use ($user, $featureKey, $scope): bool {
            $subscription = $user->loadMissing('activeSubscription.plan.features')->activeSubscription;

            if (! $subscription) {
                return false;
            }

            $feature = $this->resolveFeature($subscription, $featureKey);

            if (! $feature instanceof PlanFeature) {
                return false;
            }

            $usage = FeatureUsage::query()
                ->whereKey($this->usageRecord($user, $subscription, $feature, $scope)->getKey())
                ->lockForUpdate()
                ->first();

            if (! $usage instanceof FeatureUsage) {
                return false;
            }

            // A consume that spent a credit left `used_count` untouched, so decrementing it here
            // would refund a plan allowance that was never taken and let the limit be exceeded
            // by one. Refund the credit instead, but only on the evidence this bucket carries:
            // a credit spent in an earlier period leaves `consumed` raised for ever, which made
            // a plan unit taken at the limit indistinguishable from a credit.
            $limit = $feature->unlimited ? null : max(0, (int) $feature->limit_value);

            if ($limit !== null
                && (int) $usage->credits_used > 0
                && (int) $usage->used_count >= $limit
                && $this->refundCredit($user, $featureKey)) {
                $usage->decrement('credits_used');

                return true;
            }

            if ((int) $usage->used_count > 0) {
                $usage->decrement('used_count');

                return true;
            }

            return false;
        });
    }

    /**
     * Resolve the plan feature governing a quota. Normally this is the
     * plan_features row. When the row is missing on the free tier it is
     * synthesized from config('plans.free_fallback_limits') so the free limit
     * fails closed instead of lapsing to "unlimited". Non-free plans without
     * the row return null, which snapshot() reads as allowed=false and
     * consume() refuses — an absent row denies, it never grants.
     */
    private function resolveFeature(Subscription $subscription, string $featureKey): ?PlanFeature
    {
        $feature = $subscription->plan?->features?->firstWhere('feature_key', $featureKey);

        if ($feature instanceof PlanFeature) {
            return $feature;
        }

        if ($subscription->plan?->code !== FreeSubscriptionService::PLAN_CODE) {
            return null;
        }

        $fallback = config('plans.free_fallback_limits.'.$featureKey);

        if (! is_array($fallback)) {
            return null;
        }

        return new PlanFeature([
            'feature_key' => $featureKey,
            'limit_value' => (int) ($fallback['limit'] ?? 0),
            'unlimited' => false,
            'period' => (string) ($fallback['period'] ?? 'lifetime'),
        ]);
    }

    /**
     * Read-only view of the bucket usageRecord() meters, built by the same key code:
     * no ensure(), no firstOrCreate(), one SELECT. Null when the account has no
     * subscription row the meter could key on.
     *
     * @return array{limit: int|null, used: int, remaining: int|null, unlimited: bool, period: string|null, period_starts_at: \Illuminate\Support\Carbon|null, subscription: \App\Models\Subscription}|null
     */
    public function peek(User $user, string $featureKey, string $scope = ''): ?array
    {
        $subscription = $user->loadMissing('activeSubscription.plan.features')->activeSubscription
            ?? $this->grantSubscription($user)?->loadMissing('plan.features');

        if (! $subscription instanceof Subscription) {
            return null;
        }

        $feature = $this->resolveFeature($subscription, $featureKey);

        if (! $feature instanceof PlanFeature) {
            return [
                'limit' => 0,
                'used' => 0,
                'remaining' => 0,
                'unlimited' => false,
                'period' => null,
                'period_starts_at' => null,
                'subscription' => $subscription,
            ];
        }

        $bucketSubscription = $this->bucketSubscription($user, $subscription, $feature);
        $bucket = $this->bucketKey($user, $bucketSubscription, $feature, $scope);
        $used = (int) (FeatureUsage::query()->where($bucket)->value('used_count') ?? 0);
        $limit = $feature->unlimited ? null : max(0, (int) $feature->limit_value);

        return [
            'limit' => $limit,
            'used' => $used,
            'remaining' => $limit === null ? null : max(0, $limit - $used),
            'unlimited' => (bool) $feature->unlimited,
            'period' => $feature->period === null ? null : (string) $feature->period,
            'period_starts_at' => $bucket['period_starts_at'],
            'subscription' => $subscription,
        ];
    }

    /**
     * O-134: the address behind this account already had its one-time gift, so the grant it was
     * just handed opens with its lifetime allowances already spent. Written here rather than in
     * the billing service, because the bucket key — and the per-surface partition a scoped plan
     * meters on — belongs to this meter.
     *
     * Never lowers a counter: an existing row is raised to the limit and left alone above it.
     */
    public function markLifetimeAllowancesSpent(User $user, Subscription $grant): int
    {
        $marked = 0;

        $features = PlanFeature::query()
            ->where('plan_id', $grant->plan_id)
            ->where('period', 'lifetime')
            ->get();

        foreach ($features as $feature) {
            if ($feature->unlimited) {
                continue;
            }

            $limit = max(0, (int) $feature->limit_value);

            if ($limit < 1) {
                continue;
            }

            foreach ($this->meteredScopesFor($grant, $feature) as $scope) {
                // Through the same writer `consume()` uses, so the row carries the period
                // columns and survives the same insert race.
                $usage = $this->usageRecord($user, $grant, $feature, $scope);

                if ((int) $usage->used_count >= $limit) {
                    continue;
                }

                $usage->forceFill(['used_count' => $limit])->save();
                $marked++;
            }
        }

        return $marked;
    }

    /**
     * Every bucket one feature can be metered on for this plan: the shared pool, or one per
     * creation surface when the plan scopes the feature. The surface list is asked of
     * `GameSetQuota` rather than repeated here, and resolved at call time because that service
     * is built on this one.
     *
     * @return list<string>
     */
    private function meteredScopesFor(Subscription $grant, PlanFeature $feature): array
    {
        $planCode = (string) ($grant->plan->code ?? '');
        $scoped = in_array(
            (string) $feature->feature_key,
            (array) config('plans.scoped_features.'.$planCode, []),
            true,
        );

        if (! $scoped) {
            return [''];
        }

        return app(GameSetQuota::class)->surfaces();
    }

    private function bucketSubscription(User $user, Subscription $subscription, PlanFeature $feature): Subscription
    {
        // A lifetime allowance belongs to the account, not to the period that happens
        // to be running: it is counted against the one grant row for the life of the
        // account. Keying it on the active subscription is what let a paid period open
        // a second bucket, and what put the free bucket inside the reach of the sweep
        // the activation runs over the row it just activated.
        return $feature->period === 'lifetime'
            ? ($this->grantSubscription($user) ?? $subscription)
            : $subscription;
    }

    /**
     * @return array{user_id: mixed, subscription_id: mixed, feature_key: string, scope: string, period_starts_at: \Illuminate\Support\Carbon|null}
     */
    private function bucketKey(User $user, Subscription $bucketSubscription, PlanFeature $feature, string $scope): array
    {
        return [
            'user_id' => $user->getKey(),
            'subscription_id' => $bucketSubscription->getKey(),
            'feature_key' => (string) $feature->feature_key,
            'scope' => $scope,
            'period_starts_at' => $this->anchorFor($bucketSubscription, $feature),
        ];
    }

    public function creditsRemaining(User $user, string $featureKey): int
    {
        $row = FeatureCredit::query()
            ->where('user_id', $user->getKey())
            ->where('feature_key', $featureKey)
            ->first();

        return $row instanceof FeatureCredit ? $row->remaining() : 0;
    }

    /**
     * Locked and re-read, as the usage counter above is: two concurrent calls at one remaining
     * credit would both pass an unlocked check and both spend it.
     */
    private function spendCredit(User $user, string $featureKey): bool
    {
        $row = FeatureCredit::query()
            ->where('user_id', $user->getKey())
            ->where('feature_key', $featureKey)
            ->lockForUpdate()
            ->first();

        if (! $row instanceof FeatureCredit || $row->remaining() <= 0) {
            return false;
        }

        $row->increment('consumed');

        return true;
    }

    private function refundCredit(User $user, string $featureKey): bool
    {
        $row = FeatureCredit::query()
            ->where('user_id', $user->getKey())
            ->where('feature_key', $featureKey)
            ->lockForUpdate()
            ->first();

        if (! $row instanceof FeatureCredit || (int) $row->consumed <= 0) {
            return false;
        }

        $row->decrement('consumed');

        return true;
    }

    private function usageRecord(User $user, Subscription $subscription, PlanFeature $feature, string $scope = ''): FeatureUsage
    {
        $bucketSubscription = $this->bucketSubscription($user, $subscription, $feature);
        $bucket = $this->bucketKey($user, $bucketSubscription, $feature, $scope);

        try {
            return FeatureUsage::query()->firstOrCreate($bucket, [
                // Informational only; the lifetime/monthly distinction is carried
                // entirely by the period_starts_at anchor above.
                'period_ends_at' => $bucketSubscription->current_period_ends_at ?? now()->addDays(30),
                'used_count' => 0,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            // createOrFirst() re-reads on the REPEATABLE READ snapshot taken before
            // the winner committed; only a locking read sees the row it inserted.
            return FeatureUsage::query()->where($bucket)->lockForUpdate()->first() ?? throw $exception;
        }
    }

    /**
     * The account's own lifetime grant, or null when it was never made — in which
     * case the caller keeps the subscription in hand, which is the narrower binding.
     * Only a row that was found is remembered: `ensure()` runs on every snapshot, so
     * a grant created later in the same request must still be seen.
     */
    private function grantSubscription(User $user): ?Subscription
    {
        $key = (int) $user->getKey();

        if (isset($this->grantSubscriptions[$key])) {
            return $this->grantSubscriptions[$key];
        }

        $grant = $this->freeSubscriptions->grantSubscriptionFor($user);

        if ($grant instanceof Subscription) {
            $this->grantSubscriptions[$key] = $grant;
        }

        return $grant;
    }

    /**
     * Anchor the usage bucket. Lifetime features key on the grant date of the row
     * they are counted against — `starts_at`, which no activation and no resume ever
     * moves — so the bucket survives a paid period and the lapse after it;
     * per-period features key on the current period so each renewal is a new bucket,
     * and monthly ones on the latest clamped month anniversary of that period start that
     * still had `MIN_MONTHLY_WINDOW_DAYS` of the paid period ahead of it.
     */
    public function anchorFor(Subscription $subscription, PlanFeature $feature): ?Carbon
    {
        if ($feature->period === 'lifetime') {
            return $subscription->starts_at ?? $subscription->current_period_starts_at;
        }

        $start = $subscription->current_period_starts_at;

        if ($feature->period !== 'monthly' || $start === null) {
            return $start;
        }

        $months = $this->openMonths($subscription, $start);

        return $months > 0 ? $start->copy()->addMonthsNoOverflow($months) : $start;
    }

    public function monthlyResetAt(Subscription $subscription): ?Carbon
    {
        $start = $subscription->current_period_starts_at;

        if ($start === null) {
            return null;
        }

        return $this->nextMonthlyWindowAt($subscription) ?? $subscription->current_period_ends_at?->copy();
    }

    public function nextMonthlyWindowAt(Subscription $subscription): ?Carbon
    {
        $start = $subscription->current_period_starts_at;

        if ($start === null) {
            return null;
        }

        $month = $this->openMonths($subscription, $start) + 1;
        $next = $start->copy()->addMonthsNoOverflow($month);
        $end = $subscription->current_period_ends_at;

        return $this->monthlyWindowOpens($subscription, $start, $month) && ($end === null || $next->lessThan($end))
            ? $next
            : null;
    }

    private function openMonths(Subscription $subscription, Carbon $start): int
    {
        $months = $this->elapsedMonths($start);

        while ($months > 0 && ! $this->monthlyWindowOpens($subscription, $start, $months)) {
            $months--;
        }

        return $months;
    }

    private function monthlyWindowOpens(Subscription $subscription, Carbon $start, int $month): bool
    {
        $opensAt = $start->copy()->addMonthsNoOverflow($month);
        $end = $subscription->current_period_ends_at;

        return $end === null
            || $opensAt->lessThan(Carbon::parse(self::MONTHLY_WINDOW_RULE_FROM))
            || $opensAt->copy()->addDays(self::MIN_MONTHLY_WINDOW_DAYS)->lessThanOrEqualTo($end);
    }

    private function elapsedMonths(Carbon $start): int
    {
        $now = now();
        $months = max(0, ($now->year - $start->year) * 12 + $now->month - $start->month);

        while ($months > 0 && $start->copy()->addMonthsNoOverflow($months)->greaterThan($now)) {
            $months--;
        }

        return $months;
    }
}
