<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Models\Organization;
use App\Models\OrganizationAuditLog;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * §6.6 anti-abuse. Every control here reports; none of them blocks. A school that
 * rotates seats too often or shares one login gets a warning and an internal signal,
 * because the false-positive cost on a teacher mid-lesson outweighs the abuse.
 */
class OrganizationAbuseService
{
    public const REASSIGN_WARNING_ACTION = 'abuse.seat_reassign_warning';

    public const SHARED_ACCOUNT_ACTION = 'abuse.shared_account_flagged';

    public function __construct(
        private readonly OrganizationAuditService $audit,
        private readonly OrganizationNotificationService $notifications,
    ) {}

    /**
     * Seat activations counted against `2 x seats_paid` for the current licence
     * period. Reactivating the same person still counts: rotation is the behaviour
     * the limit exists to surface.
     *
     * @return array{used: int, limit: int, exceeded: bool, period_key: string}
     */
    public function reassignmentUsage(OrganizationSubscription $licence): array
    {
        $multiplier = max(1, (int) config('organizations.seat_reassign_multiplier', 2));
        $limit = $multiplier * max(0, (int) $licence->seats_paid);
        $since = $licence->current_period_starts_at ?: $licence->created_at ?: now()->startOfMonth();

        $used = OrganizationAuditLog::query()
            ->where('organization_id', $licence->organization_id)
            ->where('action', 'seat.activated')
            ->where('created_at', '>=', $since)
            ->count();

        return [
            'used' => $used,
            'limit' => $limit,
            'exceeded' => $limit > 0 && $used > $limit,
            'period_key' => $this->periodKey($licence),
        ];
    }

    /**
     * Called after a seat is activated. Warns the organization's managers once per
     * licence period and raises one internal log line; the activation itself already
     * succeeded and is never reversed here.
     */
    public function reviewSeatReassignments(Organization $organization, OrganizationSubscription $licence): bool
    {
        $usage = $this->reassignmentUsage($licence);

        if (! $usage['exceeded'] || $this->alreadyReported(
            (int) $organization->getKey(),
            self::REASSIGN_WARNING_ACTION,
            $usage['period_key'],
        )) {
            return false;
        }

        $this->audit->record($organization, self::REASSIGN_WARNING_ACTION, null, null, [
            'period_key' => $usage['period_key'],
            'used' => $usage['used'],
            'limit' => $usage['limit'],
        ]);

        Log::warning('organization.abuse.seat_reassign_limit', [
            'organization_id' => (int) $organization->getKey(),
            'licence_id' => (int) $licence->getKey(),
            'used' => $usage['used'],
            'limit' => $usage['limit'],
        ]);

        foreach ($this->notifications->managers($organization) as $manager) {
            $this->notifications->seatReassignLimit($manager, $organization, $usage['used'], $usage['limit']);
        }

        return true;
    }

    /**
     * Distinct known devices and distinct sign-in addresses per seated account. IPs
     * are only ever stored hashed, so the address signal counts distinct hashes
     * rather than networks — a coarser bucket than §6.6 assumes, and deliberately not
     * recovered by storing the address itself.
     *
     * @return array<int, array{member_id: int, user_id: int, name: string, devices: int, addresses: int}>
     */
    public function sharedAccountSignals(Organization $organization): array
    {
        $window = now()->subDays(max(1, (int) config('organizations.shared_account_window_days', 30)));
        $deviceThreshold = max(2, (int) config('organizations.shared_account_device_threshold', 6));
        $addressThreshold = max(2, (int) config('organizations.shared_account_ip_threshold', 10));

        $members = OrganizationMember::query()
            ->with('user:id,name,username')
            ->where('organization_id', $organization->getKey())
            ->whereIn('seat_status', SeatStatus::seatConsumingValues())
            ->orderBy('id')
            ->get();

        if ($members->isEmpty()) {
            return [];
        }

        $userIds = $members->pluck('user_id')->filter()->all();

        $devices = DB::table('user_known_devices')
            ->select('user_id', DB::raw('COUNT(DISTINCT fingerprint) as total'))
            ->whereIn('user_id', $userIds)
            ->where('last_seen_at', '>=', $window)
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $addresses = DB::table('user_devices')
            ->select('user_id', DB::raw('COUNT(DISTINCT ip_hash) as total'))
            ->whereIn('user_id', $userIds)
            ->whereNotNull('ip_hash')
            ->where('last_used_at', '>=', $window)
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $flagged = [];

        foreach ($members as $member) {
            $deviceCount = (int) ($devices[$member->user_id] ?? 0);
            $addressCount = (int) ($addresses[$member->user_id] ?? 0);

            if ($deviceCount < $deviceThreshold && $addressCount < $addressThreshold) {
                continue;
            }

            $flagged[] = [
                'member_id' => (int) $member->getKey(),
                'user_id' => (int) $member->user_id,
                'name' => $this->displayName($member->user),
                'devices' => $deviceCount,
                'addresses' => $addressCount,
            ];
        }

        return $flagged;
    }

    /**
     * Reports each newly flagged seat once per calendar month, so a teacher who
     * genuinely works across many devices is not re-reported every maintenance run.
     */
    public function reportSharedAccounts(Organization $organization): int
    {
        $periodKey = now()->format('Y-m');
        $reported = 0;

        foreach ($this->sharedAccountSignals($organization) as $signal) {
            if ($this->alreadyReported(
                (int) $organization->getKey(),
                self::SHARED_ACCOUNT_ACTION,
                $periodKey,
                $signal['member_id'],
            )) {
                continue;
            }

            $this->audit->record($organization, self::SHARED_ACCOUNT_ACTION, null, $signal['user_id'], [
                'period_key' => $periodKey,
                'member_id' => $signal['member_id'],
                'devices' => $signal['devices'],
                'addresses' => $signal['addresses'],
            ]);

            Log::warning('organization.abuse.shared_account_signal', [
                'organization_id' => (int) $organization->getKey(),
                'member_id' => $signal['member_id'],
                'devices' => $signal['devices'],
                'addresses' => $signal['addresses'],
            ]);

            foreach ($this->notifications->managers($organization) as $manager) {
                $this->notifications->sharedAccountFlagged($manager, $organization, $signal['name']);
            }

            $reported++;
        }

        return $reported;
    }

    /**
     * Sweeps every organization holding a usable licence; the maintenance command's
     * entry point for both §6.6 signals.
     */
    public function sweep(): int
    {
        $reported = 0;

        OrganizationSubscription::query()
            ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
            ->orderBy('id')
            ->chunkById(50, function ($licences) use (&$reported): void {
                $organizations = Organization::query()
                    ->whereIn('id', $licences->pluck('organization_id')->unique()->all())
                    ->get()
                    ->keyBy('id');

                foreach ($licences as $licence) {
                    $organization = $organizations->get($licence->organization_id);

                    if (! $organization instanceof Organization) {
                        continue;
                    }

                    $this->reviewSeatReassignments($organization, $licence);
                    $reported += $this->reportSharedAccounts($organization);
                }
            });

        return $reported;
    }

    private function alreadyReported(int $organizationId, string $action, string $periodKey, ?int $memberId = null): bool
    {
        $query = OrganizationAuditLog::query()
            ->where('organization_id', $organizationId)
            ->where('action', $action)
            ->where('context->period_key', $periodKey);

        if ($memberId !== null) {
            $query->where('context->member_id', $memberId);
        }

        return $query->exists();
    }

    private function periodKey(OrganizationSubscription $licence): string
    {
        $start = $licence->current_period_starts_at;

        return $start instanceof Carbon ? $start->format('Y-m-d') : 'unscheduled';
    }

    private function displayName(?User $user): string
    {
        if (! $user instanceof User) {
            return '';
        }

        return trim((string) ($user->name ?: $user->username ?: ''));
    }
}
