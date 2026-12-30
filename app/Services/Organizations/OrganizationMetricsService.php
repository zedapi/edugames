<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationInvoiceStatus;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;

/**
 * §12.4 product metrics. Aggregates only — no personal data leaves this service, so
 * the result is safe to log and to render in the admin panel.
 */
class OrganizationMetricsService
{
    public const MAU_WINDOW_DAYS = 30;

    public function __construct(private readonly SeatCapacityService $capacity) {}

    /**
     * @return array{
     *     seats_paid: int,
     *     seats_used: int,
     *     seat_activation_rate: float,
     *     invites_pending_stale: int,
     *     licences_expiring_soon: int,
     *     invoice_dso_days: float,
     *     invoices_outstanding: int,
     *     organizations_active: int,
     * }
     */
    public function platform(): array
    {
        $active = OrganizationSubscription::query()
            ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues());

        $paid = 0;
        $used = 0;
        $licences = 0;

        foreach ($active->where('current_period_ends_at', '>', now())->lazyById(100) as $licence) {
            $numbers = $this->capacity->numbers($licence);
            $paid += $numbers['paid'];
            $used += $numbers['used'];
            $licences++;
        }

        $staleAfter = max(1, (int) config('organizations.invite_ttl_days', 14));

        return [
            'seats_paid' => $paid,
            'seats_used' => $used,
            'seat_activation_rate' => $paid > 0 ? round($used / $paid, 4) : 0.0,
            'invites_pending_stale' => OrganizationInvite::query()
                ->where('status', OrganizationInvite::STATUS_PENDING)
                ->where('created_at', '<', now()->subDays($staleAfter))
                ->count(),
            'licences_expiring_soon' => OrganizationSubscription::query()
                ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
                ->whereNotNull('current_period_ends_at')
                ->whereBetween('current_period_ends_at', [now(), now()->addDays(30)])
                ->count(),
            'invoice_dso_days' => $this->daysSalesOutstanding(),
            'invoices_outstanding' => OrganizationInvoice::query()
                ->where('status', OrganizationInvoiceStatus::Issued->value)
                ->count(),
            'organizations_active' => $licences,
        ];
    }

    /**
     * @return array{
     *     seats_paid: int,
     *     seats_used: int,
     *     seat_activation_rate: float,
     *     invites_pending_stale: int,
     *     teacher_mau: int,
     *     invoices_outstanding: int,
     * }
     */
    public function forOrganization(Organization $organization): array
    {
        ['paid' => $paid, 'used' => $used] = $this->capacity->numbers($organization->currentLicence());
        $staleAfter = max(1, (int) config('organizations.invite_ttl_days', 14));

        return [
            'seats_paid' => $paid,
            'seats_used' => $used,
            'seat_activation_rate' => $paid > 0 ? round($used / $paid, 4) : 0.0,
            'invites_pending_stale' => OrganizationInvite::query()
                ->where('organization_id', $organization->getKey())
                ->where('status', OrganizationInvite::STATUS_PENDING)
                ->where('created_at', '<', now()->subDays($staleAfter))
                ->count(),
            'teacher_mau' => $this->teacherMau($organization),
            'invoices_outstanding' => OrganizationInvoice::query()
                ->where('organization_id', $organization->getKey())
                ->where('status', OrganizationInvoiceStatus::Issued->value)
                ->count(),
        ];
    }

    /**
     * Seated teachers with any sign-in inside the window. `users.last_login_at` is the
     * only activity stamp every seat carries; a per-feature definition would silently
     * exclude teachers who ran a live game without creating anything.
     */
    private function teacherMau(Organization $organization): int
    {
        return OrganizationMember::query()
            ->join('users', 'users.id', '=', 'organization_members.user_id')
            ->where('organization_members.organization_id', $organization->getKey())
            ->whereIn('organization_members.seat_status', SeatStatus::seatConsumingValues())
            ->where('users.last_login_at', '>=', now()->subDays(self::MAU_WINDOW_DAYS))
            ->distinct()
            ->count('organization_members.user_id');
    }

    /**
     * Mean days from issue to payment over the last 12 months. Unpaid invoices are
     * excluded on purpose: DSO measures collection speed, and an invoice still in
     * flight has no collection time yet.
     */
    private function daysSalesOutstanding(): float
    {
        $rows = OrganizationInvoice::query()
            ->where('status', OrganizationInvoiceStatus::Paid->value)
            ->whereNotNull('issued_at')
            ->whereNotNull('paid_at')
            ->where('paid_at', '>=', now()->subMonths(12))
            ->get(['issued_at', 'paid_at']);

        if ($rows->isEmpty()) {
            return 0.0;
        }

        $total = $rows->sum(fn (OrganizationInvoice $invoice): float => max(
            0.0,
            (float) $invoice->issued_at->diffInDays($invoice->paid_at, absolute: true),
        ));

        return round($total / $rows->count(), 2);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function perOrganization(int $limit = 50): array
    {
        return Organization::query()
            ->whereIn('id', OrganizationSubscription::query()
                ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
                ->select('organization_id'))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (Organization $organization): array => [
                'organization_id' => (int) $organization->getKey(),
            ] + $this->forOrganization($organization))
            ->all();
    }
}
