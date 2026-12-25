<?php

namespace App\Services\Organizations;

use App\Enums\SeatStatus;
use App\Models\FeatureUsage;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Services\Materials\MaterialUsageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Read model over the per-seat usage the unchanged MaterialUsageService already
 * writes. Limits are per teacher, so nothing here pools or sums an allowance.
 */
class OrganizationUsageService
{
    public function __construct(
        private readonly MaterialUsageService $usage,
    ) {}

    /**
     * @return array{features: array<int, string>, limits: array<string, int|null>, rows: array<int, array<string, mixed>>}
     */
    public function summary(Organization $organization): array
    {
        $members = OrganizationMember::query()
            ->with([
                'user:id,name,email,is_verified',
                'subscription:id,plan_id,starts_at,current_period_starts_at,current_period_ends_at',
            ])
            ->where('organization_id', $organization->getKey())
            ->whereIn('seat_status', SeatStatus::seatConsumingValues())
            ->orderBy('id')
            ->get();

        // The licence owns the plan. Reading it off the first seated member's mirror
        // leaves a school whose seats are all reserved with no plan at all, and every
        // limit then reads as unlimited.
        $licence = $organization->currentLicence();
        $planId = $licence instanceof OrganizationSubscription
            ? $licence->plan_id
            : $members->firstWhere('subscription_id', '!=', null)?->subscription?->plan_id;
        $features = $this->featureKeys();
        $planFeatures = $this->planFeatures($planId, $features);
        $limits = $this->limits($planFeatures, $features);

        $usage = $this->usageBySubscription($members, $planFeatures);

        $rows = $members->map(function (OrganizationMember $member) use ($features, $usage): array {
            $subscriptionId = (int) ($member->subscription_id ?? 0);
            $memberUsage = $usage[$subscriptionId] ?? [];

            return [
                'member_id' => (int) $member->getKey(),
                'user_id' => (int) $member->user_id,
                'name' => (string) ($member->user->name ?? ''),
                'is_verified' => (bool) ($member->user->is_verified ?? false),
                'email' => (string) ($member->user->email ?? ''),
                'role' => $member->role->value,
                'seat_status' => $member->seat_status->value,
                'seat_activated_at' => $member->seat_activated_at?->toIso8601String(),
                'usage' => collect($features)
                    ->mapWithKeys(fn (string $key): array => [$key => (int) ($memberUsage[$key] ?? 0)])
                    ->all(),
            ];
        })->values()->all();

        return [
            'features' => $features,
            'limits' => $limits,
            'rows' => $rows,
        ];
    }

    /**
     * The same read model as the table, serialised for a spreadsheet. The leading
     * BOM is what makes Excel read the Cyrillic and Latin-with-diacritics columns as
     * UTF-8 instead of the local codepage.
     */
    public function csv(Organization $organization, ?string $locale = null): string
    {
        $summary = $this->summary($organization);
        $locale = $locale ?: app()->getLocale();

        $header = [
            __('organization.console.usage.member', [], $locale),
            __('organization.console.members.email', [], $locale),
            __('organization.console.members.role', [], $locale),
            __('organization.console.members.status', [], $locale),
        ];

        foreach ($summary['features'] as $feature) {
            $header[] = __('pricing.feature_names.'.$feature, [], $locale);
        }

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $header, ',', '"', '');

        foreach ($summary['rows'] as $row) {
            $line = [
                $this->spreadsheetSafe((string) $row['name']),
                $this->spreadsheetSafe((string) $row['email']),
                __('organization.roles.'.$row['role'], [], $locale),
                __('organization.seat_statuses.'.$row['seat_status'], [], $locale),
            ];

            foreach ($summary['features'] as $feature) {
                $limit = $summary['limits'][$feature] ?? null;
                $used = (int) ($row['usage'][$feature] ?? 0);
                $line[] = $limit === null ? (string) $used : $used.'/'.$limit;
            }

            fputcsv($handle, $line, ',', '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return "\xEF\xBB\xBF".$csv;
    }

    /**
     * A member name is user input, and Excel and Sheets execute a cell that opens with
     * a formula character when the export is opened. The apostrophe is what keeps the
     * export data rather than code, after a separator as well as at the start: a regional
     * list separator can split one value into several cells.
     */
    private function spreadsheetSafe(string $value): string
    {
        return (string) preg_replace('/(?<![^;,"\t\r\n])(?=\s*[=+\-@])/', "'", $value);
    }

    /**
     * @return array<int, string>
     */
    private function featureKeys(): array
    {
        $access = (array) config('plans.access_features', []);

        return collect((array) config('plans.feature_keys', []))
            ->reject(fn (string $key): bool => \in_array($key, $access, true))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $features
     * @return Collection<string, PlanFeature>
     */
    private function planFeatures(?int $planId, array $features): Collection
    {
        if ($planId === null) {
            return collect();
        }

        return PlanFeature::query()
            ->where('plan_id', $planId)
            ->whereIn('feature_key', $features)
            ->get()
            ->keyBy('feature_key');
    }

    /**
     * @param  Collection<string, PlanFeature>  $planFeatures
     * @param  array<int, string>  $features
     * @return array<string, int|null>
     */
    private function limits(Collection $planFeatures, array $features): array
    {
        return collect($features)
            ->mapWithKeys(function (string $key) use ($planFeatures): array {
                $feature = $planFeatures->get($key);

                // `null` is the unlimited marker downstream, so a feature the plan does
                // not carry must read as zero rather than as no ceiling at all.
                if ($feature === null) {
                    return [$key => 0];
                }

                return [$key => $feature->unlimited ? null : (int) $feature->limit_value];
            })
            ->all();
    }

    /**
     * Usage is per period, exactly as MaterialUsageService writes it: a row from a
     * previous period must not be added to the current one, or a renewed seat reads
     * as over quota against a limit that has already reset.
     *
     * @param  Collection<int, OrganizationMember>  $members
     * @param  Collection<string, PlanFeature>  $planFeatures
     * @return array<int, array<string, int>>
     */
    private function usageBySubscription(Collection $members, Collection $planFeatures): array
    {
        $subscriptions = $members
            ->map(fn (OrganizationMember $member): ?Subscription => $member->subscription)
            ->filter()
            ->keyBy(fn (Subscription $subscription): int => (int) $subscription->getKey());

        if ($subscriptions->isEmpty()) {
            return [];
        }

        $usage = [];

        FeatureUsage::query()
            ->whereIn('subscription_id', $subscriptions->keys()->all())
            ->get(['subscription_id', 'feature_key', 'period_starts_at', 'used_count'])
            ->each(function (FeatureUsage $row) use ($subscriptions, $planFeatures, &$usage): void {
                $subscription = $subscriptions->get((int) $row->subscription_id);

                if (! $subscription instanceof Subscription) {
                    return;
                }

                $feature = $planFeatures->get((string) $row->feature_key);
                $anchor = $feature instanceof PlanFeature
                    ? $this->usage->anchorFor($subscription, $feature)
                    : $subscription->current_period_starts_at;

                if (! $this->sameAnchor($row->period_starts_at, $anchor)) {
                    return;
                }

                $subscriptionId = (int) $row->subscription_id;
                $featureKey = (string) $row->feature_key;

                $usage[$subscriptionId][$featureKey] = ($usage[$subscriptionId][$featureKey] ?? 0) + (int) $row->used_count;
            });

        return $usage;
    }

    private function sameAnchor(?Carbon $left, ?Carbon $right): bool
    {
        if ($left === null || $right === null) {
            return $left === null && $right === null;
        }

        return $left->equalTo($right);
    }
}
