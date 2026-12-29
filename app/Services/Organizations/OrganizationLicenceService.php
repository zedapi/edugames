<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\PaymentStatus;
use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Models\Organization;
use App\Models\OrganizationAuditLog;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class OrganizationLicenceService
{
    public const ACTION_SEATS_REVERSED = 'licence.seats_reversed';

    public const ACTION_SEATS_REVERSAL_INCOMPLETE = 'licence.seats_reversal_incomplete';

    public const QUOTED_SEATS_NEXT = 'seats_next_quoted';

    public function __construct(
        private readonly SeatService $seats,
        private readonly OrganizationQuoteService $quotes,
        private readonly OrganizationAuditService $audit,
    ) {}

    /**
     * Pending licence created at checkout, before the provider is handed the intent.
     * There is at most one licence row per organization: a renewal extends it.
     *
     * A live licence is returned untouched — a renewal is priced from the intent, not
     * from this row. A licence that grants nothing (pending, expired, cancelled) is
     * re-quoted, because activation falls back to these columns when the intent
     * carries no seat count of its own.
     *
     * @param  array<string, mixed>  $quote
     */
    public function createPending(Organization $organization, Plan $plan, array $quote, string $channel): OrganizationSubscription
    {
        return DB::transaction(function () use ($organization, $plan, $quote, $channel): OrganizationSubscription {
            // The read below decides whether to insert, so two concurrent first-time
            // checkouts would both find nothing and both insert. `org_subs_org_unique`
            // makes that impossible; locking the parent makes it serialise here
            // instead of surfacing as a 1062 the caller cannot act on.
            Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();

            return $this->upsertPendingLicence($organization, $plan, $quote, $channel);
        });
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function upsertPendingLicence(Organization $organization, Plan $plan, array $quote, string $channel): OrganizationSubscription
    {
        $existing = OrganizationSubscription::query()
            ->where('organization_id', $organization->getKey())
            ->orderByDesc('id')
            ->first();

        if ($existing instanceof OrganizationSubscription) {
            if ($existing->grantsAccess()) {
                return $existing;
            }

            $existing->forceFill([
                'plan_id' => $plan->getKey(),
                'status' => OrganizationSubscriptionStatus::Pending->value,
                'seats_paid' => (int) $quote['seats'],
                'unit_price_minor' => (int) $quote['unit_price_minor'],
                'total_price_minor' => (int) $quote['total_gross_minor'],
                'currency' => (string) $quote['currency'],
                'billing_period' => (string) ($plan->billing_period ?: 'yearly'),
                'duration_months' => max(1, (int) $plan->duration_months),
                'purchase_channel' => $channel,
            ])->save();

            return $existing->refresh();
        }

        return OrganizationSubscription::query()->create([
            'organization_id' => $organization->getKey(),
            'active_organization_id' => null,
            'plan_id' => $plan->getKey(),
            'status' => OrganizationSubscriptionStatus::Pending->value,
            'seats_paid' => (int) $quote['seats'],
            'seats_used' => 0,
            'unit_price_minor' => (int) $quote['unit_price_minor'],
            'total_price_minor' => (int) $quote['total_gross_minor'],
            'currency' => (string) $quote['currency'],
            'billing_period' => (string) ($plan->billing_period ?: 'yearly'),
            'duration_months' => max(1, (int) $plan->duration_months),
            'purchase_channel' => $channel,
        ]);
    }

    /**
     * Turn a paid licence live. Idempotent: a licence already access-granting for the
     * same period is returned untouched, which is what makes a webhook replay safe.
     *
     * @param  array<string, mixed>  $quote
     */
    public function activate(OrganizationSubscription $licence, array $quote, ?int $grantedByAdminId = null): OrganizationSubscription
    {
        return DB::transaction(function () use ($licence, $quote, $grantedByAdminId): OrganizationSubscription {
            $locked = OrganizationSubscription::query()
                ->whereKey($licence->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->grantsAccess()) {
                return $this->renew($locked, $quote);
            }

            $now = now();
            $endsAt = $now->copy()->addMonthsNoOverflow(max(1, (int) $locked->duration_months));

            $locked->forceFill([
                'status' => OrganizationSubscriptionStatus::Active->value,
                'active_organization_id' => $locked->organization_id,
                'seats_paid' => (int) ($quote['seats'] ?? $locked->seats_paid),
                'unit_price_minor' => (int) ($quote['unit_price_minor'] ?? $locked->unit_price_minor),
                'total_price_minor' => (int) ($quote['total_gross_minor'] ?? $locked->total_price_minor),
                'current_period_starts_at' => $now,
                'usage_period_starts_at' => $now,
                'current_period_ends_at' => $endsAt,
                'starts_at' => $locked->starts_at ?: $now,
                'ends_at' => $endsAt,
                'cancel_at_period_end' => false,
                'cancelled_at' => null,
                'cancellation_reason' => null,
                'granted_by_admin_id' => $grantedByAdminId,
            ])->save();

            $this->activateOwnerSeat($locked);
            $this->restoreExpiredSeats($locked);

            $this->audit->record($locked->organization_id, 'licence.activated', $grantedByAdminId, null, [
                'licence_id' => (int) $locked->getKey(),
                'seats_paid' => (int) $locked->seats_paid,
            ]);

            Log::info('organization.licence.activated', [
                'organization_id' => (int) $locked->organization_id,
                'licence_id' => (int) $locked->getKey(),
                'seats_paid' => (int) $locked->seats_paid,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Admin-granted licence, for a school that arranged the deal off-platform. The
     * price is still quoted from the ladder so the seat total the admin sees is the
     * one the invoice would have charged, and the grant is attributed for audit.
     */
    public function grantByAdmin(Organization $organization, Plan $plan, int $seats, ?int $durationMonths, User $admin): OrganizationSubscription
    {
        $quote = $this->quotes->quote($plan, $seats, OrganizationQuoteService::CHANNEL_INVOICE);

        return DB::transaction(function () use ($organization, $plan, $quote, $durationMonths, $admin): OrganizationSubscription {
            $licence = $this->createPending($organization, $plan, $quote, 'admin');

            $licence->forceFill([
                'purchase_channel' => 'admin',
                'duration_months' => max(1, $durationMonths ?: (int) $plan->duration_months),
            ])->save();

            return $this->activate($licence, $quote, (int) $admin->getKey());
        });
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    public function renew(OrganizationSubscription $licence, array $quote): OrganizationSubscription
    {
        return DB::transaction(function () use ($licence, $quote): OrganizationSubscription {
            $locked = OrganizationSubscription::query()
                ->whereKey($licence->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $seatsPending = $locked->seats_next === null ? null : (int) $locked->seats_next;
            $seatsRequested = (int) ($quote['seats'] ?? $seatsPending ?? $locked->seats_paid);

            // Seats already paid for cannot be dropped by a renewal bought while the
            // licence is still live; a reduction is deferred to seats_next by the
            // checkout, which takes no payment for it. "Live" is `isUsable()`, not
            // `grantsAccess()`: between the period ending and the hourly sweep flipping
            // the status the school is entitled to nothing, so clamping up there would
            // hand back seats the renewal did not pay for.
            //
            // A renewal bought at exactly the recorded `seats_next` is the one case the
            // clamp must not catch: that figure is the school's own request for the next
            // period and this renewal opens it. Clamping it too left the reduction
            // deferred forever, since nothing else ever applied it.
            $quotedSeatsNext = isset($quote[self::QUOTED_SEATS_NEXT]) ? (int) $quote[self::QUOTED_SEATS_NEXT] : null;

            // A payment priced at the recorded reduction must not be clamped up once that figure moved.
            if ($locked->isUsable()
                && $seatsRequested === $quotedSeatsNext
                && $seatsRequested < (int) $locked->seats_paid
                && $seatsPending !== $quotedSeatsNext) {
                throw SeatConflictException::of(SeatConflictException::SEATS_NEXT_CHANGED);
            }

            $seatsNew = $locked->isUsable() && $seatsRequested !== $seatsPending
                ? max($seatsRequested, (int) $locked->seats_paid)
                : $seatsRequested;

            if ($seatsNew < $locked->seats_used) {
                throw SeatConflictException::of(SeatConflictException::SEATS_BELOW_USED, [
                    'used' => (int) $locked->seats_used,
                ]);
            }

            $now = now();
            // A late renewal restarts from now rather than back-dating a period the
            // school could not use.
            $baseEnd = $locked->current_period_ends_at && $locked->current_period_ends_at->greaterThan($now)
                ? $locked->current_period_ends_at->copy()
                : $now->copy();
            $newEnd = $baseEnd->copy()->addMonthsNoOverflow(max(1, (int) $locked->duration_months));

            // feature_usages, the reassignment window and the expiry grace all key on
            // this anchor, so it can never be in the future: a renewal bought before the
            // period ends adds its days to $newEnd instead of opening a new period.
            $extendsLivePeriod = $baseEnd->greaterThan($now);
            $periodStart = $extendsLivePeriod ? $now->copy() : $baseEnd->copy();

            // The quota anchor is the one thing the clamp above must not move: an
            // extension keeps the period the seats are already spending, so a seat
            // released and re-activated afterwards rejoins that same bucket instead
            // of being handed a fresh allowance.
            $usageStart = $extendsLivePeriod
                ? ($locked->usagePeriodAnchor() ?: $periodStart)
                : $periodStart;

            $locked->forceFill([
                'status' => OrganizationSubscriptionStatus::Active->value,
                'active_organization_id' => $locked->organization_id,
                'seats_paid' => $seatsNew,
                // A pending reduction survives a renewal that did not carry it out:
                // clearing it unconditionally silently discards the figure the console
                // told the school it had saved.
                'seats_next' => $seatsPending === $seatsNew ? null : $seatsPending,
                'unit_price_minor' => (int) ($quote['unit_price_minor'] ?? $locked->unit_price_minor),
                'total_price_minor' => (int) ($quote['total_gross_minor'] ?? $locked->total_price_minor),
                'current_period_starts_at' => $periodStart,
                'usage_period_starts_at' => $usageStart,
                'current_period_ends_at' => $newEnd,
                'starts_at' => $locked->starts_at ?: $now,
                'ends_at' => $newEnd,
                'cancel_at_period_end' => false,
                'cancelled_at' => null,
                'cancellation_reason' => null,
            ])->save();

            $mirrorIds = OrganizationMember::query()
                ->where('organization_id', $locked->organization_id)
                ->whereIn('seat_status', SeatStatus::seatConsumingValues())
                ->whereNotNull('subscription_id')
                ->pluck('subscription_id')
                ->all();

            // Advancing a mirror's period anchor is what gives each teacher a fresh
            // feature_usages bucket, so only a period that actually rolled over may do
            // it; an extended period keeps the bucket the seat is already spending.
            Subscription::query()
                ->whereIn('id', $mirrorIds)
                ->get()
                ->each(function (Subscription $mirror) use ($extendsLivePeriod, $periodStart, $newEnd): void {
                    $anchor = $mirror->current_period_starts_at;

                    if (! $extendsLivePeriod || $anchor === null || $anchor->greaterThan($periodStart)) {
                        $anchor = $periodStart;
                    }

                    Subscription::query()
                        ->whereKey($mirror->getKey())
                        ->update([
                            'current_period_starts_at' => $anchor,
                            'current_period_ends_at' => $newEnd,
                            'ends_at' => $newEnd,
                            'updated_at' => now(),
                        ]);
                });

            $this->activateOwnerSeat($locked);
            $restored = $this->restoreExpiredSeats($locked);

            $this->audit->record($locked->organization_id, 'licence.renewed', null, null, [
                'licence_id' => (int) $locked->getKey(),
                'seats_paid' => $seatsNew,
                'seats_requested' => $seatsRequested,
                'restored_seats' => $restored,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Licence expiry releases every seat, so a school that renews late would otherwise
     * find its own teachers gone. Restores them oldest-first, up to seats_paid.
     */
    public function restoreExpiredSeats(OrganizationSubscription $licence): int
    {
        $graceDays = max(0, (int) config('organizations.licence_grace_days', 30));
        $anchor = $licence->current_period_starts_at ?: now();
        $graceUntil = $anchor->copy()->subDays($graceDays);
        $ownerId = (int) Organization::query()->whereKey($licence->organization_id)->value('owner_user_id');

        $candidates = OrganizationMember::query()
            ->with('user:id')
            ->where('organization_id', $licence->organization_id)
            ->where('seat_status', SeatStatus::Removed->value)
            ->whereIn('seat_released_reason', [
                OrganizationMember::RELEASE_LICENCE_EXPIRED,
                OrganizationMember::RELEASE_LICENCE_REVERSED,
            ])
            ->where('seat_released_at', '>=', $graceUntil)
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$ownerId])
            ->orderBy('seat_released_at')
            ->orderBy('id')
            ->get();

        $restored = 0;

        foreach ($candidates as $member) {
            $licence->refresh();

            try {
                $refusal = match (true) {
                    ! $member->user instanceof User => 'account_missing',
                    $licence->seats_used >= $licence->seats_paid => SeatConflictException::NO_FREE_SEAT,
                    default => null,
                };

                if ($refusal === null) {
                    $this->seats->activate($member, forfeitPersonal: false, ignoreCooldown: true);
                    $restored++;
                }
            } catch (SeatConflictException $exception) {
                $refusal = $exception->reason;
            } catch (Throwable $exception) {
                throw_if($exception instanceof DeadlockException, $exception);
                report($exception);
                $refusal = 'failed';
            }

            if ($refusal === null) {
                continue;
            }

            $this->audit->record((int) $licence->organization_id, 'seat.restore_skipped', null, (int) $member->user_id, [
                'member_id' => (int) $member->getKey(),
                'reason' => $refusal,
            ]);

            Log::warning('organization.seat.restore_failed', [
                'organization_id' => (int) $licence->organization_id,
                'reason' => $refusal,
            ]);
        }

        return $restored;
    }

    /**
     * G7: a reversed organization payment must take the licence and every seat with
     * it, in the caller's transaction. A refunded school keeping working seats is the
     * failure this closes.
     *
     * A reversed mid-period seat top-up is the one exception: it paid for added seats,
     * not for the licence, so only those seats are taken back.
     */
    public function reverseForPayment(Payment $payment, string $reason): ?OrganizationSubscription
    {
        if ($payment->organization_subscription_id === null) {
            return null;
        }

        $licence = OrganizationSubscription::query()
            ->whereKey($payment->organization_subscription_id)
            ->lockForUpdate()
            ->first();

        if (! $licence instanceof OrganizationSubscription) {
            return null;
        }

        $refundedSeats = $this->refundedTopUpSeats($payment);

        if ($refundedSeats > 0) {
            return $this->reverseSeatTopUp($licence, $payment, $refundedSeats);
        }

        $this->expire($licence);

        $licence->forceFill([
            'status' => OrganizationSubscriptionStatus::Cancelled->value,
            'active_organization_id' => null,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
        ])->save();

        $this->audit->record($licence->organization_id, 'licence.reversed', null, null, [
            'licence_id' => (int) $licence->getKey(),
            'payment_id' => (int) $payment->getKey(),
        ]);

        return $licence->refresh();
    }

    /**
     * Seats a refunded payment bought as a mid-period top-up. A payment whose intent
     * is missing or carries no add-seats action reads as 0, so an unreadable reversal
     * falls back to taking the whole licence rather than trimming it.
     */
    private function refundedTopUpSeats(Payment $payment): int
    {
        $payment->loadMissing('intent');
        $metadata = $payment->intent?->metadata;

        if (data_get($metadata, 'licence_action') !== CheckoutService::LICENCE_ACTION_ADD_SEATS) {
            return 0;
        }

        return max(0, (int) data_get($metadata, 'added_seats', 0));
    }

    /**
     * Removes only the refunded seats, floored at the seats currently occupied so no
     * working teacher is evicted, and reverses the top-up's charge on the licence
     * total. The licence keeps its status, its period and every other seat.
     */
    private function reverseSeatTopUp(
        OrganizationSubscription $licence,
        Payment $payment,
        int $refundedSeats,
    ): OrganizationSubscription {
        if ($this->seatTopUpAlreadyReversed($licence, $payment)) {
            return $licence;
        }

        $seatsBefore = (int) $licence->seats_paid;
        $seatsAfter = max((int) $licence->seats_used, $seatsBefore - $refundedSeats);
        $removedSeats = $seatsBefore - $seatsAfter;

        $licence->forceFill([
            'seats_paid' => $seatsAfter,
            'total_price_minor' => max(0, (int) $licence->total_price_minor - (int) $payment->amount_minor),
        ])->save();

        $this->audit->record($licence->organization_id, self::ACTION_SEATS_REVERSED, null, null, [
            'licence_id' => (int) $licence->getKey(),
            'payment_id' => (int) $payment->getKey(),
            'refunded_seats' => $refundedSeats,
            'removed_seats' => $removedSeats,
            'seats_paid' => $seatsAfter,
        ]);

        // A fully occupied licence keeps every seat the refund was meant to remove, so
        // the money went back and the capacity did not. That is a reconciliation case,
        // not a normal outcome, and it must not pass silently.
        if ($removedSeats < $refundedSeats) {
            $this->audit->record($licence->organization_id, self::ACTION_SEATS_REVERSAL_INCOMPLETE, null, null, [
                'licence_id' => (int) $licence->getKey(),
                'payment_id' => (int) $payment->getKey(),
                'refunded_seats' => $refundedSeats,
                'removed_seats' => $removedSeats,
                'shortfall_seats' => $refundedSeats - $removedSeats,
                'seats_paid' => $seatsAfter,
                'seats_used' => (int) $licence->seats_used,
            ]);

            Log::warning('organization.licence.seats_reversal_incomplete', [
                'organization_id' => (int) $licence->organization_id,
                'licence_id' => (int) $licence->getKey(),
                'payment_id' => (int) $payment->getKey(),
                'refunded_seats' => $refundedSeats,
                'removed_seats' => $removedSeats,
                'shortfall_seats' => $refundedSeats - $removedSeats,
                'seats_used' => (int) $licence->seats_used,
            ]);
        }

        Log::info('organization.licence.seats_reversed', [
            'organization_id' => (int) $licence->organization_id,
            'licence_id' => (int) $licence->getKey(),
            'payment_id' => (int) $payment->getKey(),
            'removed_seats' => $removedSeats,
            'seats_paid' => $seatsAfter,
        ]);

        return $licence->refresh();
    }

    private function seatTopUpAlreadyReversed(OrganizationSubscription $licence, Payment $payment): bool
    {
        return OrganizationAuditLog::query()
            ->where('organization_id', $licence->organization_id)
            ->where('action', self::ACTION_SEATS_REVERSED)
            ->where('context->payment_id', (int) $payment->getKey())
            ->exists();
    }

    public function expire(OrganizationSubscription $licence): OrganizationSubscription
    {
        return DB::transaction(function () use ($licence): OrganizationSubscription {
            $locked = OrganizationSubscription::query()
                ->whereKey($licence->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->grantsAccess()) {
                return $locked;
            }

            $locked->forceFill([
                'status' => OrganizationSubscriptionStatus::Expired->value,
                'active_organization_id' => null,
            ])->save();

            // Chunked, not loaded whole: the release stays inside this transaction
            // because `RefundService` requires a refunded licence to take its seats
            // with it atomically, so only the working set is bounded here.
            OrganizationMember::query()
                ->where('organization_id', $locked->organization_id)
                ->whereIn('seat_status', SeatStatus::seatConsumingValues())
                ->chunkById(50, function ($members): void {
                    foreach ($members as $member) {
                        $this->seats->release($member, OrganizationMember::RELEASE_LICENCE_EXPIRED);
                    }
                });

            $locked->forceFill(['seats_used' => 0])->save();

            $this->audit->record($locked->organization_id, 'licence.expired', null, null, [
                'licence_id' => (int) $locked->getKey(),
            ]);

            Log::info('organization.licence.expired', [
                'organization_id' => (int) $locked->organization_id,
                'licence_id' => (int) $locked->getKey(),
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Mid-period seat addition. The added seats are charged prorated at the band the
     * new total reaches; existing seats keep their snapshot until renewal.
     *
     * @param  array<string, mixed>  $quote
     */
    public function addSeats(OrganizationSubscription $licence, array $quote): OrganizationSubscription
    {
        return DB::transaction(function () use ($licence, $quote): OrganizationSubscription {
            $locked = OrganizationSubscription::query()
                ->whereKey($licence->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isUsable()) {
                throw SeatConflictException::of(SeatConflictException::LICENCE_INACTIVE);
            }

            $added = max(1, (int) ($quote['added_seats'] ?? 0));

            $locked->forceFill([
                'seats_paid' => (int) $locked->seats_paid + $added,
                'total_price_minor' => (int) $locked->total_price_minor + (int) ($quote['total_gross_minor'] ?? 0),
            ])->save();

            $this->audit->record($locked->organization_id, 'licence.seats_added', null, null, [
                'licence_id' => (int) $locked->getKey(),
                'added_seats' => $added,
                'seats_paid' => (int) $locked->seats_paid,
            ]);

            return $locked->refresh();
        });
    }

    public function renewalAwaitsReview(OrganizationSubscription $licence): bool
    {
        $intent = PaymentIntent::query()
            ->where('organization_subscription_id', $licence->getKey())
            ->where('status', 'paid')
            ->where(fn ($renewal) => $renewal
                ->whereNull('metadata->licence_action')
                ->orWhere('metadata->licence_action', '!=', CheckoutService::LICENCE_ACTION_ADD_SEATS))
            ->orderByDesc('confirmed_at')
            ->orderByDesc('id')
            ->first();

        if (! $intent instanceof PaymentIntent || blank(data_get($intent->metadata, 'licence_activation_error'))) {
            return false;
        }

        if (! Payment::query()
            ->where('payment_intent_id', $intent->getKey())
            ->where('status', PaymentStatus::Paid->value)
            ->exists()) {
            return false;
        }

        $paidAt = $intent->confirmed_at ?? $intent->updated_at;
        $periodStart = $licence->current_period_starts_at;

        return ! $paidAt instanceof Carbon
            || ! $periodStart instanceof Carbon
            || $periodStart->lessThan($paidAt);
    }

    public function setSeatsNext(OrganizationSubscription $licence, ?int $seatsNext): OrganizationSubscription
    {
        $plan = Plan::query()->find($licence->plan_id);

        if ($seatsNext !== null && $plan instanceof Plan) {
            // Clamped against the seats actually in use as well as the plan band: a
            // figure below `seats_used` is only refused by `renew()`, which runs after
            // the provider has captured.
            $min = max(1, (int) $plan->seat_min, (int) $licence->seats_used);
            $max = max($min, $this->quotes->maxOnlineSeats($plan));
            $seatsNext = max($min, min($max, $seatsNext));
        }

        $licence->forceFill(['seats_next' => $seatsNext])->save();

        $this->audit->record($licence->organization_id, 'licence.seats_next_set', null, null, [
            'seats_next' => $seatsNext,
        ]);

        return $licence->refresh();
    }

    /**
     * Licences whose paid period has run out and whose seats must be released. Lazy by
     * id so the sweep never holds the whole due set, and so a row this sweep expires
     * drops out of the cursor instead of being visited twice.
     *
     * @return \Illuminate\Support\LazyCollection<int, OrganizationSubscription>
     */
    public function licencesDueForExpiry(?Carbon $now = null): \Illuminate\Support\LazyCollection
    {
        $reference = $now ?: now();

        return OrganizationSubscription::query()
            ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
            ->whereNotNull('current_period_ends_at')
            ->where('current_period_ends_at', '<', $reference)
            ->lazyById(100);
    }

    private function activateOwnerSeat(OrganizationSubscription $licence): void
    {
        $organization = Organization::query()->find($licence->organization_id);

        if (! $organization instanceof Organization) {
            return;
        }

        $owner = OrganizationMember::query()
            ->where('organization_id', $licence->organization_id)
            ->where('user_id', $organization->owner_user_id)
            ->first();

        if (! $owner instanceof OrganizationMember || $owner->consumesSeat()) {
            return;
        }

        try {
            $this->seats->activate($owner, forfeitPersonal: false, ignoreCooldown: true);

            return;
        } catch (SeatConflictException $exception) {
            $refusal = $exception->reason;
        } catch (Throwable $exception) {
            throw_if($exception instanceof DeadlockException, $exception);
            $refusal = $exception instanceof ModelNotFoundException ? 'account_missing' : 'failed';

            if ($refusal === 'failed') {
                report($exception);
            }
        }

        if (! $owner->endedWithLicence()) {
            $this->audit->record((int) $licence->organization_id, 'seat.restore_skipped', null, (int) $owner->user_id, [
                'member_id' => (int) $owner->getKey(),
                'reason' => $refusal,
            ]);
        }

        Log::warning('organization.seat.owner_activation_failed', [
            'organization_id' => (int) $licence->organization_id,
            'reason' => $refusal,
        ]);
    }
}
