<?php

namespace App\Console\Commands;

use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Services\Games\ContentFreeze;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationAbuseService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLeadService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationNotificationService;
use App\Services\Organizations\SeatCapacityService;
use App\Services\Organizations\SeatService;
use App\Support\OrganizationSupport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class OrganizationLicenceMaintenanceCommand extends Command
{
    protected $signature = 'organizations:maintain';

    protected $description = 'Promote reserved seats, expire licences and invites, repair seat counters, and purge stale leads.';

    public function handle(
        SeatService $seats,
        OrganizationLicenceService $licences,
        InviteService $invites,
        OrganizationInvoiceService $invoices,
        OrganizationLeadService $leads,
        OrganizationAbuseService $abuse,
        SeatCapacityService $capacity,
    ): int {
        // Turning the flag off must not strand seated teachers. Expiry, invite
        // cleanup and retention keep running so a licence still ends and a seat is
        // still released; only the work that grants or advertises something new —
        // reminders, overdue chasing, abuse reporting — is suppressed.
        $enabled = OrganizationSupport::isEnabled();

        $failed = 0;
        $recovered = $licences->recoverUnrecorded($failed);
        $unrecordedCount = $licences->unrecordedPayments()->count();
        $oldestUnrecorded = $unrecordedCount === 0 ? null : $licences->unrecordedPayments()->first();
        $advanced = $licences->advancePeriods($failed);
        $promoted = $seats->promoteExpiredReservations();
        $expired = $this->expireLicences($licences, $failed);
        $staleInvites = $invites->expireStale();
        $repaired = $this->repairSeatCounters($capacity, $failed);
        $purgedLeads = $leads->purgeStale();
        $anonymizedLeads = $leads->anonymizeStaleConverted();
        $scrubbedIps = $leads->scrubStaleIps();

        $reminders = $enabled ? $this->sendExpiryReminders() : 0;
        $overdue = $enabled ? $invoices->markOverdueForReview() : 0;
        $abuseSignals = $enabled ? $abuse->sweep() : 0;

        $this->info(sprintf(
            'enabled=%d promoted=%d reminders=%d expired_licences=%d expired_invites=%d repaired=%d overdue_invoices=%d purged_leads=%d anonymized_leads=%d scrubbed_ips=%d abuse_signals=%d advanced_periods=%d recovered_payments=%d unrecorded_payments=%d oldest_unrecorded_payment=%s failed=%d',
            (int) $enabled,
            $promoted,
            $reminders,
            $expired,
            $staleInvites,
            $repaired,
            $overdue,
            $purgedLeads,
            $anonymizedLeads,
            $scrubbedIps,
            $abuseSignals,
            $advanced,
            $recovered,
            $unrecordedCount,
            $oldestUnrecorded?->getKey() ?? '-',
            $failed,
        ));

        if ($oldestUnrecorded !== null) {
            Log::warning('organization.licence.payment_unrecorded', [
                'count' => $unrecordedCount,
                'oldest_payment_id' => (int) $oldestUnrecorded->getKey(),
                'oldest_paid_at' => $oldestUnrecorded->paid_at?->toIso8601String(),
            ]);
        }

        return self::SUCCESS;
    }

    /**
     * Idempotency comes from the unique (organization_subscription_id, days,
     * period_key) index on `subscription_reminder_sends`: a claim that loses the race
     * sends nothing. `subscription_id` stays null so the personal reminder index —
     * which would collide across every school sharing an expiry date — never applies.
     */
    private function sendExpiryReminders(): int
    {
        $offsets = collect((array) config('organizations.licence_reminder_days', []))
            ->map(fn (mixed $days): int => max(0, (int) $days))
            ->filter()
            ->unique()
            ->all();

        if ($offsets === []) {
            return 0;
        }

        $notifications = app(OrganizationNotificationService::class);
        $freeze = app(ContentFreeze::class);
        $sent = 0;

        foreach ($offsets as $days) {
            $windowStart = now()->addDays($days)->startOfDay();
            $windowEnd = now()->addDays($days)->endOfDay();

            OrganizationSubscription::query()
                ->with('organization')
                ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
                ->whereNotNull('current_period_ends_at')
                ->whereBetween('current_period_ends_at', [$windowStart, $windowEnd])
                ->lazyById(100)
                ->each(function (OrganizationSubscription $licence) use ($days, $freeze, $notifications, &$sent): void {
                    $periodKey = $licence->current_period_ends_at->format('Y-m-d');

                    $claimed = DB::table('subscription_reminder_sends')->insertOrIgnore([
                        'subscription_id' => null,
                        'organization_subscription_id' => $licence->getKey(),
                        'days' => $days,
                        'period_key' => $periodKey,
                        'created_at' => now(),
                    ]);

                    if ($claimed !== 1) {
                        // A claim that reports nothing written with no prior row is not a
                        // lost race, and it would otherwise skip the reminder in silence.
                        // It does not catch an out-of-range `days`: MySQL's `IGNORE` clamps
                        // such a value and reports the insert as a success, which the
                        // personal sweep reads back explicitly for its negative offsets.
                        $alreadyClaimed = DB::table('subscription_reminder_sends')
                            ->where('organization_subscription_id', $licence->getKey())
                            ->where('days', $days)
                            ->where('period_key', $periodKey)
                            ->exists();

                        if (! $alreadyClaimed) {
                            Log::error('organization.licence.reminder_claim_rejected', [
                                'licence_id' => (int) $licence->getKey(),
                                'days' => $days,
                            ]);
                        }

                        return;
                    }

                    $organization = $licence->organization;

                    if (! $organization instanceof Organization) {
                        return;
                    }

                    $managers = $notifications->managers($organization);

                    if ($managers->isEmpty()) {
                        return;
                    }

                    // Measured once for the licence: every administrator reads the
                    // same figure, and a per-admin call would re-run both aggregates.
                    $seated = OrganizationMember::query()
                        ->where('organization_id', $organization->getKey())
                        ->whereIn('seat_status', SeatStatus::seatConsumingValues())
                        ->pluck('user_id')
                        ->all();
                    $sets = $freeze->wouldFreezeCount($seated);

                    foreach ($managers as $admin) {
                        $notifications->licenceExpiring($admin, $organization, $days, $sets, count($seated));
                        $sent++;
                    }
                });
        }

        return $sent;
    }

    private function expireLicences(OrganizationLicenceService $licences, int &$failed): int
    {
        $expired = 0;

        foreach ($licences->licencesDueForExpiry() as $licence) {
            try {
                $expired += (int) ! $licences->expire($licence)->grantsAccess();
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        }

        return $expired;
    }

    /**
     * Drift means a seat was counted twice or lost; it is repaired and reported as an
     * anomaly rather than silently corrected.
     */
    private function repairSeatCounters(SeatCapacityService $capacity, int &$failed): int
    {
        $repaired = 0;

        OrganizationSubscription::query()
            ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
            ->orderBy('id')
            ->chunkById(100, function ($licences) use (&$repaired, &$failed, $capacity): void {
                foreach ($licences as $licence) {
                    try {
                        $repaired += (int) $this->repairSeatCounter($capacity, $licence);
                    } catch (Throwable $exception) {
                        report($exception);
                        $failed++;
                    }
                }
            });

        return $repaired;
    }

    private function repairSeatCounter(SeatCapacityService $capacity, OrganizationSubscription $licence): bool
    {
        $counted = OrganizationMember::query()
            ->where('organization_id', $licence->organization_id)
            ->whereIn('seat_status', SeatStatus::seatConsumingValues())
            ->count();

        if ($counted === (int) $licence->seats_used) {
            return false;
        }

        // Recount under the licence lock: the unlocked figure above is only the cheap
        // filter, and writing it would overwrite a seat change that landed between the
        // count and this repair.
        $written = DB::transaction(function () use ($licence, $capacity): ?array {
            [, $locked] = $capacity->lockSchoolAndLicence((int) $licence->organization_id);

            if ($locked === null) {
                return null;
            }

            $current = OrganizationMember::query()
                ->where('organization_id', $locked->organization_id)
                ->whereIn('seat_status', SeatStatus::seatConsumingValues())
                ->count();

            if ($current === (int) $locked->seats_used) {
                return null;
            }

            $was = (int) $locked->seats_used;
            $locked->forceFill(['seats_used' => $current])->save();

            return ['was' => $was, 'now' => $current];
        }, 3);

        if ($written === null) {
            return false;
        }

        Log::warning('organization.seats_used.drift_repaired', [
            'licence_id' => (int) $licence->getKey(),
            'organization_id' => (int) $licence->organization_id,
            'was' => $written['was'],
            'now' => $written['now'],
        ]);

        return true;
    }
}
