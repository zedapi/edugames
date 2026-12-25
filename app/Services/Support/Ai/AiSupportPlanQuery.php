<?php

namespace App\Services\Support\Ai;

use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameSetQuota;
use App\Services\Library\LibraryAccessService;
use App\Services\Materials\MaterialUsageService;

/**
 * The model's two tools. Every branch reads; none calls ensure(), snapshot() or
 * firstOrCreate(), and an absent value answers with the least-privileged figure.
 */
class AiSupportPlanQuery
{
    public function __construct(
        private readonly MaterialUsageService $usage,
        private readonly GameSetQuota $gameSets,
        private readonly LibraryAccessService $library,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function run(string $tool, array $input, User $user): array
    {
        return match ($tool) {
            'get_my_plan' => $this->plan($user),
            'get_my_allowance' => $this->allowance(
                $user,
                is_string($input['feature'] ?? null) ? $input['feature'] : '',
                is_string($input['surface'] ?? null) ? $input['surface'] : null,
            ),
            default => ['error' => 'unknown_tool'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function plan(User $user): array
    {
        $subscription = $user->loadMissing('activeSubscription.plan')->activeSubscription;

        if (! $subscription instanceof Subscription || $subscription->plan === null) {
            return ['plan_code' => 'free', 'plan_name' => null, 'status' => 'none', 'period_ends_at' => null];
        }

        return [
            'plan_code' => (string) $subscription->plan->code,
            'plan_name' => (string) $subscription->plan->name,
            'status' => $subscription->status->value,
            'period_ends_at' => $subscription->effectivePeriodEndsAt()?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function allowance(User $user, string $feature, ?string $surface): array
    {
        if (! in_array($feature, (array) config('plans.feature_keys', []), true)) {
            return ['error' => 'unknown_feature'];
        }

        if ($surface !== null && ! in_array($surface, $this->gameSets->surfaces(), true)) {
            return ['error' => 'unknown_feature'];
        }

        if (in_array($feature, (array) config('plans.access_features', []), true)) {
            return ['feature' => $feature, 'kind' => 'access', 'access' => $this->hasAccess($user, $feature)];
        }

        $scope = '';

        if ($feature === GameSetQuota::FEATURE && $this->gameSets->scoped($user)) {
            if ($surface === null) {
                return ['error' => 'surface_required', 'surfaces' => $this->gameSets->surfaces()];
            }

            $scope = $surface;
        }

        $peek = $this->usage->peek($user, $feature, $scope);

        if ($peek === null) {
            return [
                'feature' => $feature,
                'kind' => 'metered',
                'subscription' => 'none',
                'limit' => $this->freeLimit($feature),
                'used' => null,
                'remaining' => null,
                'unlimited' => false,
            ];
        }

        $notEnforced = $feature === GameSetQuota::FEATURE
            && $user->activeSubscription !== null
            && ! config('plans.game_set_enforced');

        return [
            'feature' => $feature,
            'kind' => 'metered',
            'surface' => $scope === '' ? null : $scope,
            'limit' => $notEnforced ? null : $peek['limit'],
            'used' => $peek['used'],
            'remaining' => $notEnforced ? null : $peek['remaining'],
            'unlimited' => $notEnforced || $peek['unlimited'],
            'period' => $peek['period'],
            'resets_at' => $this->resetsAt($peek),
        ];
    }

    private function hasAccess(User $user, string $feature): bool
    {
        if ($feature === LibraryAccessService::FEATURE_KEY) {
            return $this->library->hasFeature($user);
        }

        $planFeature = $user->loadMissing('activeSubscription.plan.features')
            ->activeSubscription?->plan?->features?->firstWhere('feature_key', $feature);

        return $planFeature !== null && ((bool) $planFeature->unlimited || (int) $planFeature->limit_value > 0);
    }

    private function freeLimit(string $feature): int
    {
        $row = PlanFeature::query()
            ->whereIn('plan_id', Plan::query()->select('id')->where('code', FreeSubscriptionService::PLAN_CODE))
            ->where('feature_key', $feature)
            ->first();

        if ($row !== null) {
            return $row->unlimited ? 0 : max(0, (int) $row->limit_value);
        }

        $fallback = config('plans.free_fallback_limits.'.$feature);

        return is_array($fallback) ? max(0, (int) ($fallback['limit'] ?? 0)) : 0;
    }

    /**
     * @param  array{period: string|null, subscription: Subscription}  $peek
     */
    private function resetsAt(array $peek): ?string
    {
        return match ($peek['period']) {
            'monthly' => $this->usage->nextMonthlyWindowAt($peek['subscription'])?->toDateString(),
            'lifetime', null => null,
            default => $peek['subscription']->effectivePeriodEndsAt()?->toDateString(),
        };
    }
}
