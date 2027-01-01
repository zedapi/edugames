<?php

namespace App\Services\Organizations;

use WeakMap;
use App\Models\OrganizationAuditLog;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\PaymentStatus;
use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Jobs\SendLicenceReviewAlertJob;
use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Billing\RefundRules;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class OrganizationLicenceService
{
    use DetectsConcurrencyErrors;

    public const ACTION_SEATS_REVERSED = 'licence.seats_reversed';

    public const ACTION_SEATS_REVERSAL_INCOMPLETE = 'licence.seats_reversal_incomplete';

    /** A timestamp column of the production database ends in January 2038. */
    public const LAST_DAY = '2037-12-31';

    public const ACTION_REFUND_REVIEW = 'licence.refund_review';

    public const REVIEW_PARTIAL_REFUND = 'partial_refund';

    public const REVIEW_REFUND_WITHOUT_ENTRY = 'refund_without_entry';

    public const REVIEW_ROW_LEFT_BY_REFUND = 'row_left_by_refund';

    public const REVIEW_PAYMENT_WITHOUT_ROW = 'payment_without_row';

    public const REVIEW_REFUND_LEFT_GAP = 'refund_left_gap';

    public const REVIEW_SEATS_WITHOUT_PERIOD = 'seats_without_period';

    public const ACTION_RECOVERY_FAILED = 'licence.recovery_failed';

    public const RECOVERY_ATTEMPTS = 5;

    private const RECOVERY_BATCH = 100;

    /** @var WeakMap<OrganizationSubscription, Organization> the school rows locked with the licences */
    private WeakMap $schools;

    public function __construct(
        private readonly SeatService $seats,
        private readonly OrganizationQuoteService $quotes,
        private readonly OrganizationAuditService $audit,
        private readonly OrganizationLicenceLedger $ledger,
        private readonly SeatCapacityService $capacity,
        private readonly LicencePaymentWriter $payments,
        private readonly AdminAuditLogService $adminAudit,
        private readonly LicenceRecoveryCounter $recoveries,
    ) {
        $this->schools = new WeakMap;
    }

    /**
     * Pending licence created at checkout, before the provider is handed the intent.
     * There is at most one licence row per organization: a renewal extends it.
     *
     * A live licence is returned untouched — a renewal is priced from the intent, not
     * from this row. A licence that grants nothing (pending, expired, cancelled) is
     * re-quoted.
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

            $existing = OrganizationSubscription::query()
                ->where('organization_id', $organization->getKey())
                ->orderByDesc('id')
                ->first();

            return $existing instanceof OrganizationSubscription && $existing->grantsAccess()
                ? $existing
                : $this->ledger->quotePending($organization, $existing, $plan, $quote, $channel);
        });
    }

    /**
     * Opens a licence that gives nothing yet; on a running one it buys the next period.
     *
     * @param  array<string, mixed>  $quote
     */
    public function activate(OrganizationSubscription $licence, array $quote, ?int $grantedByAdminId = null): OrganizationSubscription
    {
        return DB::transaction(function () use ($licence, $quote, $grantedByAdminId): OrganizationSubscription {
            $locked = $this->lock($licence);

            return $this->applyPeriod($locked, LicenceOrder::period($quote, $locked->plan?->duration_months, $grantedByAdminId));
        });
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    public function renew(OrganizationSubscription $licence, array $quote): OrganizationSubscription
    {
        return $this->activate($licence, $quote);
    }

    /**
     * Admin-granted licence, for a school that arranged the deal off-platform. The
     * price is still quoted from the ladder so the seat total the admin sees is the
     * one the invoice would have charged, and the grant is attributed for audit. The
     * same grant number gives nothing a second time, which `$repeated` tells the caller.
     * Money taken for it outside the site is written with it or not at all.
     */
    public function grantByAdmin(
        Organization $organization,
        Plan $plan,
        int $seats,
        ?int $durationMonths,
        User $admin,
        ?string $grantKey = null,
        ?ReceivedMoney $received = null,
        bool &$repeated = false,
    ): OrganizationSubscription {
        if ($received !== null) {
            Gate::forUser($admin)->authorize('enterLicencePayment', $organization);
        }

        $quote = $this->quotes->quote($plan, $seats, OrganizationQuoteService::CHANNEL_INVOICE);
        $quote['duration_months'] = $durationMonths ?: (int) $plan->duration_months;

        return DB::transaction(function () use ($organization, $plan, $quote, $admin, $grantKey, $received, &$repeated): OrganizationSubscription {
            $repeated = false;
            $school = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();

            if ($school->isClosed()) {
                throw SeatConflictException::of(SeatConflictException::SCHOOL_CLOSED);
            }

            $granted = $grantKey === null
                ? null
                : OrganizationLicenceEntry::query()->where('grant_key', $grantKey)->first()?->licence;

            if ($granted instanceof OrganizationSubscription) {
                $repeated = true;

                return $granted;
            }

            $locked = $this->lock($this->createPending($organization, $plan, $quote, 'admin'));

            $licence = $this->applyPeriod(
                $locked,
                LicenceOrder::period($quote, (int) $plan->duration_months, (int) $admin->getKey(), $grantKey),
            );

            if ($received !== null) {
                $entry = $this->givenWithoutPayment($licence)->latest('id')->firstOrFail();
                $this->enterPayment($licence, $entry, $received, $admin, (int) $plan->duration_months);
            }

            return $licence;
        }, 3);
    }

    /**
     * What the window of a grant may take at most: the price of the months it gives.
     */
    public function grantPriceMinor(Plan $plan, int $seats, int $months): int
    {
        $quote = $this->quotes->quote($plan, $seats, OrganizationQuoteService::CHANNEL_INVOICE);

        return (new OrganizationLicenceEntry([
            'total_price_minor' => $quote['total_gross_minor'],
            'months' => $months,
        ]))->priceMinor((int) $plan->duration_months);
    }

    /**
     * Rows of a running licence money can still be entered for.
     *
     * @return Collection<int, OrganizationLicenceEntry>
     */
    public function entriesWithoutPayment(Organization $organization): Collection
    {
        $licence = $organization->currentLicence();

        return $licence?->isUsable() === true
            ? $this->givenWithoutPayment($licence)->with('licence.plan')->orderBy('starts_at')->orderBy('id')->get()->toBase()
            : collect();
    }

    /**
     * Money that already stands beside the first period, and could not be attached to its
     * row, keeps that row closed to a second payment.
     *
     * @return Builder<OrganizationLicenceEntry>
     */
    private function givenWithoutPayment(OrganizationSubscription $licence): Builder
    {
        return OrganizationLicenceEntry::query()
            ->givenWithoutPayment()
            ->where('organization_subscription_id', $licence->getKey())
            ->when($this->ledger->paymentsWithoutRow($licence)->isNotEmpty(), fn (Builder $entries) => $entries
                ->where(fn (Builder $later) => $later
                    ->whereNull('reason')
                    ->orWhere('reason', '!=', OrganizationLicenceEntry::REASON_ADOPTED)));
    }

    /**
     * Enters money taken outside the site for a licence that is already on: no seat, no
     * date and no status moves. Null when the row already carries a payment.
     */
    public function enterPaymentFor(Organization $organization, int $entryId, ReceivedMoney $received, User $admin): ?Payment
    {
        Gate::forUser($admin)->authorize('enterLicencePayment', $organization);

        return DB::transaction(function () use ($organization, $entryId, $received, $admin): ?Payment {
            [, $licence] = $this->capacity->lockSchoolAndLicence((int) $organization->getKey());
            $entry = $licence?->isUsable() === true
                ? OrganizationLicenceEntry::query()
                    ->where('organization_subscription_id', $licence->getKey())
                    ->whereKey($entryId)
                    ->lockForUpdate()
                    ->first()
                : null;

            if ($entry?->payment?->isEnteredByHand() === true) {
                return null;
            }

            if ($licence === null || $entry === null || ! $this->givenWithoutPayment($licence)->whereKey($entry->getKey())->exists()) {
                throw ValidationException::withMessages(['entry_id' => __('admin.organizations.received_entry_unavailable')]);
            }

            return $this->enterPayment($licence, $entry, $received, $admin, (int) $licence->plan?->duration_months);
        }, 3);
    }

    private function enterPayment(
        OrganizationSubscription $locked,
        OrganizationLicenceEntry $entry,
        ReceivedMoney $received,
        User $admin,
        int $planMonths,
    ): Payment {
        $received->assertFits($locked, $entry, $entry->priceMinor($planMonths));

        $organization = Organization::query()->with('owner')->findOrFail($locked->organization_id);
        $key = Payment::LICENCE_ENTRY_NOTE_PREFIX.$entry->getKey();
        $payment = $this->payments->write(
            $locked,
            $organization,
            $key,
            $key.'|'.$received->reference,
            (int) $entry->seats,
            $received->amountMinor,
            (string) $locked->currency,
            $received->receivedAt,
        );

        $entry->forceFill(['payment_id' => $payment->getKey(), 'received_via' => $received->via])->save();

        $this->adminAudit->record(
            $admin,
            $organization->owner,
            'payment.entered_by_hand',
            __('admin.audit.summaries.payment_entered_by_hand'),
            after: [
                'organization_id' => (int) $organization->getKey(),
                'licence_id' => (int) $locked->getKey(),
                'licence_entry_id' => (int) $entry->getKey(),
                'payment_id' => $payment->displayReference(),
                'payment_amount_minor' => $received->amountMinor,
                'received_on' => $received->receivedAt->copy()->setTimezone(ReceivedMoney::TIMEZONE)->toDateString(),
                'received_via' => $received->via,
            ],
        );
        $this->audit->record($organization, 'licence.payment_entered', (int) $admin->getKey(), null, [
            'licence_id' => (int) $locked->getKey(),
        ]);

        return $payment;
    }

    /**
     * Mid-period seat addition. The added seats are charged prorated at the band the
     * new total reaches and run to the ends the order was priced for.
     *
     * @param  array<string, mixed>  $quote
     */
    public function addSeats(OrganizationSubscription $licence, array $quote): OrganizationSubscription
    {
        return DB::transaction(function () use ($licence, $quote): OrganizationSubscription {
            $locked = $this->lock($licence);
            $seats = max(1, (int) ($quote['added_seats'] ?? 0));
            $totalMinor = (int) ($quote['total_gross_minor'] ?? 0);

            return $this->applySeats($locked, new LicenceOrder(
                kind: OrganizationLicenceEntry::KIND_SEATS,
                seats: $seats,
                unitPriceMinor: (int) ($quote['unit_price_minor'] ?? 0),
                totalMinor: $totalMinor,
                parts: $quote['seat_parts'] ?? [[
                    'seats' => $seats,
                    'ends_at' => $this->ledger->termAt($locked, now())->endsAt,
                    'total_minor' => $totalMinor,
                ]],
            ));
        });
    }

    /**
     * What a captured payment bought is applied, or held for our staff with its reason. It
     * never throws anything but a database concurrency error, which the caller retries
     * whole: the money is recorded whatever happens to the licence.
     */
    public function settle(OrganizationSubscription $licence, LicenceOrder $order): ?SeatConflictException
    {
        try {
            return DB::transaction(fn (): ?SeatConflictException => $this->settleLocked($this->lock($licence), $order));
        } catch (Throwable $exception) {
            if ($this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            Log::error('organization.licence.settlement_failed', [
                'licence_id' => (int) $licence->getKey(),
                'payment_id' => $order->paymentId,
                'invoice_id' => $order->invoiceId,
                'exception' => $exception::class,
            ]);
            report($exception);
            $this->holdAfterFailure($licence, $order);
            $this->alertStaff($licence, $order->paymentId, SeatConflictException::PROCESSING_FAILED);

            return SeatConflictException::of(SeatConflictException::PROCESSING_FAILED);
        }
    }

    /**
     * The failure took the held row with it, so the row is written once more by itself: our
     * staff decide on rows alone.
     */
    private function holdAfterFailure(OrganizationSubscription $licence, LicenceOrder $order): void
    {
        try {
            DB::transaction(function () use ($licence, $order): void {
                $locked = $this->lock($licence);

                if ($this->entriesOfOrder($order)->isEmpty()) {
                    $this->hold($locked, $order, SeatConflictException::PROCESSING_FAILED);
                }
            });
        } catch (Throwable $exception) {
            if ($this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            report($exception);
        }
    }

    /**
     * @return Builder<Payment> oldest first
     */
    public function unrecordedPayments(?int $organizationId = null): Builder
    {
        return Payment::query()
            ->heldWithoutRow()
            ->when($organizationId !== null, fn (Builder $payments) => $payments
                ->whereHas('organizationSubscription', fn (Builder $licence) => $licence->where('organization_id', $organizationId)))
            ->orderBy('paid_at')
            ->orderBy('id');
    }

    /**
     * Writes the missing review rows. Money is never collected again, and a payment that
     * failed `RECOVERY_ATTEMPTS` times is left to our staff.
     */
    public function recoverUnrecorded(int &$failed = 0): int
    {
        $recovered = 0;

        foreach ([true, false] as $undated) {
            $after = null;
            $afterId = 0;

            while (($batch = $this->unrecordedPage($after, $afterId, $undated))->isNotEmpty()) {
                $last = $batch->last();

                if (! $last instanceof Payment) {
                    break;
                }

                $after = $last->getAttribute('paid_at');
                $afterId = (int) $last->getKey();
                $ids = array_values($batch->map(fn (Payment $payment): int => (int) $payment->getKey())->all());
                $recoveries = rescue(fn (): array => $this->recoveries->states($ids), []);

                foreach ($batch as $payment) {
                    $id = (int) $payment->getKey();

                    if (($recoveries[$id]['attempts'] ?? 0) >= self::RECOVERY_ATTEMPTS) {
                        if (! $recoveries[$id]['alerted']) {
                            $this->alertUnrecorded($payment);
                        }

                        continue;
                    }

                    try {
                        $recovered += (int) $this->writeHeldRow($payment);
                    } catch (Throwable $exception) {
                        report($exception);
                        $failed++;
                        $this->noteRecoveryFailure($payment);
                    }
                }
            }
        }

        return $recovered;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Payment>
     */
    private function unrecordedPage(mixed $after, int $afterId, bool $undated): \Illuminate\Database\Eloquent\Collection
    {
        return $this->unrecordedPayments()
            ->when(
                $undated,
                fn (Builder $payments) => $payments
                    ->whereNull('payments.paid_at')
                    ->where('payments.id', '>', $afterId),
                fn (Builder $payments) => $payments
                    ->whereNotNull('payments.paid_at')
                    ->when($after !== null, fn (Builder $dated) => $dated
                        ->where(fn (Builder $page) => $page
                            ->where('payments.paid_at', '>', $after)
                            ->orWhere(fn (Builder $same) => $same
                                ->where('payments.paid_at', '=', $after)
                                ->where('payments.id', '>', $afterId))))
            )
            ->limit(self::RECOVERY_BATCH)
            ->get();
    }

    /**
     * The same write on the word of our staff, however often it failed before. The request
     * is audited ahead of it, so it stands when the write fails again.
     */
    public function recordHeldFor(Organization $organization, Payment $payment, User $admin): bool
    {
        Gate::forUser($admin)->authorize('manageLicence', $organization);

        if (! $this->unrecordedPayments((int) $organization->getKey())->whereKey($payment->getKey())->exists()) {
            return false;
        }

        $this->adminAudit->record(
            $admin,
            $organization->owner,
            'payment.review_row_requested',
            __('admin.audit.summaries.payment_review_row_requested'),
            after: [
                'organization_id' => (int) $organization->getKey(),
                'payment_id' => $payment->displayReference(),
                'payment_amount_minor' => (int) $payment->amount_minor,
            ],
        );

        return $this->writeHeldRow($payment, $organization, $admin);
    }

    private function writeHeldRow(Payment $payment, ?Organization $organization = null, ?User $admin = null): bool
    {
        return DB::transaction(function () use ($payment, $organization, $admin): bool {
            $intent = $payment->payment_intent_id === null
                ? null
                : PaymentIntent::query()->whereKey($payment->payment_intent_id)->lockForUpdate()->first();
            $invoice = $intent !== null
                ? null
                : OrganizationInvoice::query()
                    ->where('organization_subscription_id', $payment->organization_subscription_id)
                    ->where('number', substr((string) $payment->note, strlen(OrganizationInvoiceService::PAYMENT_NOTE_PREFIX)))
                    ->lockForUpdate()
                    ->first();
            $held = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->first();

            if (! $held instanceof Payment || $held->status !== PaymentStatus::Paid) {
                return false;
            }

            if ($intent === null && $invoice === null) {
                return false;
            }

            $locked = $this->lock(OrganizationSubscription::query()->findOrFail($held->organization_subscription_id));
            $order = $intent !== null
                ? LicenceOrder::fromIntent($intent, $held)
                : LicenceOrder::fromInvoice($invoice, $held);

            if ($organization !== null && $admin !== null) {
                Gate::forUser($admin->fresh())->authorize('manageLicence', $this->schoolOf($locked));
            }

            if ($this->entriesOfOrder($order)->isNotEmpty()
                || ! $this->unrecordedPayments($organization === null ? null : (int) $organization->getKey())->whereKey($held->getKey())->exists()) {
                return false;
            }

            $this->hold($locked, $order, SeatConflictException::PROCESSING_FAILED);
            $this->alertStaff($locked, $order->paymentId, SeatConflictException::PROCESSING_FAILED);

            return true;
        }, 3);
    }

    private function noteRecoveryFailure(Payment $payment): void
    {
        $paymentId = (int) $payment->getKey();

        try {
            $this->recoveries->countFailure($paymentId);
        } catch (Throwable $exception) {
            report($exception);
            $this->alertUncounted($payment);

            return;
        }

        $alerted = $this->alertUnrecorded($payment);

        try {
            $licence = OrganizationSubscription::query()->findOrFail($payment->organization_subscription_id);

            $this->audit->record((int) $licence->organization_id, self::ACTION_RECOVERY_FAILED, null, null, [
                'licence_id' => (int) $licence->getKey(),
                'payment_id' => $paymentId,
            ] + ($alerted ? ['alerted' => true] : []));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * One alert for a payment past the limit. An alert the queue refused is given back, so
     * the next run raises it.
     */
    private function alertUnrecorded(Payment $payment): bool
    {
        $paymentId = (int) $payment->getKey();

        try {
            if (! $this->recoveries->claimAlert($paymentId, self::RECOVERY_ATTEMPTS)) {
                return false;
            }

            if ($this->sendUnrecordedAlert($payment)) {
                return true;
            }

            $this->recoveries->releaseAlert($paymentId);
        } catch (Throwable $exception) {
            report($exception);
        }

        return false;
    }

    /**
     * The failure could not be counted, so nothing tells how often it happened: our staff
     * hear of it at once, and not again for a day.
     */
    private function alertUncounted(Payment $payment): void
    {
        $key = 'organizations:licence-recovery-uncounted:'.$payment->getKey();

        try {
            $first = Cache::add($key, true, now()->addDay());
        } catch (Throwable $exception) {
            report($exception);
            $first = true;
        }

        if ($first && ! $this->sendUnrecordedAlert($payment)) {
            rescue(fn () => Cache::forget($key));
        }
    }

    private function sendUnrecordedAlert(Payment $payment): bool
    {
        try {
            $licence = OrganizationSubscription::query()->findOrFail($payment->organization_subscription_id);
            SendLicenceReviewAlertJob::dispatch((int) $licence->organization_id, (int) $payment->getKey(), SeatConflictException::PROCESSING_FAILED);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    private function hold(OrganizationSubscription $locked, LicenceOrder $order, string $reason): void
    {
        $this->ledger->defer($locked, $order, $reason);

        $this->audit->record($locked->organization_id, 'licence.payment_held', null, null, [
            'licence_id' => (int) $locked->getKey(),
            'payment_id' => $order->paymentId,
            'invoice_id' => $order->invoiceId,
            'reason' => $reason,
        ]);
    }

    private function settleLocked(OrganizationSubscription $locked, LicenceOrder $order): ?SeatConflictException
    {
        $recorded = $this->entriesOfOrder($order);

        if ($recorded->isNotEmpty()) {
            $held = $recorded->firstWhere('status', OrganizationLicenceEntry::STATUS_DEFERRED);

            return $held === null ? null : SeatConflictException::of((string) $held->reason);
        }

        try {
            DB::transaction(fn (): OrganizationSubscription => $order->kind === OrganizationLicenceEntry::KIND_SEATS
                ? $this->applySeats($locked, $order)
                : $this->applyPeriod($locked, $order));

            return null;
        } catch (SeatConflictException $exception) {
            $conflict = $exception;
        } catch (Throwable $exception) {
            if ($this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            report($exception);
            $conflict = SeatConflictException::of(SeatConflictException::PROCESSING_FAILED);
        }

        $this->hold($locked->refresh(), $order, $conflict->reason);

        Log::error('organization.licence.activation_deferred', [
            'licence_id' => (int) $locked->getKey(),
            'payment_id' => $order->paymentId,
            'invoice_id' => $order->invoiceId,
            'reason' => $conflict->reason,
        ]);

        $this->alertStaff($locked, $order->paymentId, $conflict->reason);

        return $conflict;
    }

    /**
     * Why this order could not be applied if its money came now. Read without a lock, so a
     * provider that asks before it takes the money can be told no; the settlement asks the
     * same question again under the lock.
     */
    public function orderRefusal(PaymentIntent $intent): ?SeatConflictException
    {
        $licence = OrganizationSubscription::query()->with('plan')->find($intent->organization_subscription_id);

        if (! $licence instanceof OrganizationSubscription) {
            return SeatConflictException::of(SeatConflictException::LICENCE_INACTIVE);
        }

        if (($closed = $this->schoolConflict($licence)) !== null) {
            return $closed;
        }

        $order = LicenceOrder::fromIntent($intent);

        if ($this->awaitsReview($licence, $order->kind)) {
            return SeatConflictException::of(SeatConflictException::PAYMENT_UNDER_REVIEW);
        }

        return $order->kind === OrganizationLicenceEntry::KIND_SEATS
            ? $this->seatsConflict($licence, $this->partsOf($licence, $order), now())
            : $this->periodConflict($licence, $order->seats ?: (int) $licence->seats_paid, $order->months, now(), true);
    }

    /**
     * The number the form for the next period opens with.
     */
    public function seatsForNextPeriod(OrganizationSubscription $licence, Plan $plan): int
    {
        $wanted = max($this->usedSeats($licence), (int) ($licence->seats_next ?? $licence->seats_paid));

        return max((int) $plan->seat_min, min($this->quotes->maxOnlineSeats($plan), $wanted));
    }

    /**
     * The columns end with the last settled period, so a page that names one period reads
     * the rows.
     *
     * @return array{running: LicenceTerm, next: LicenceTerm|null}
     */
    public function terms(OrganizationSubscription $licence): array
    {
        $entries = $this->ledger->applied($licence);
        $running = $this->ledger->term($entries, now());
        $nextStartsAt = $running->next?->starts_at;

        return [
            'running' => $running,
            'next' => $nextStartsAt === null ? null : $this->ledger->term($entries, $nextStartsAt),
        ];
    }

    /**
     * What a page asks before it offers or takes a payment for a period. The school is asked
     * itself: a superadmin passes the policy that stops other heads.
     */
    public function purchaseRefusal(?OrganizationSubscription $licence, ?int $seats = null, int $months = 12, ?Organization $school = null): ?SeatConflictException
    {
        $school ??= $licence === null ? null : $this->schoolOf($licence);

        if ($school !== null && ($closed = $this->schoolRefusal($school)) !== null) {
            return $closed;
        }

        if (! $licence instanceof OrganizationSubscription) {
            return null;
        }

        if ($this->awaitsReview($licence, OrganizationLicenceEntry::KIND_PERIOD)) {
            return SeatConflictException::of(SeatConflictException::PAYMENT_UNDER_REVIEW);
        }

        return $this->periodConflict($licence, $seats ?? max((int) $licence->seats_paid, $this->usedSeats($licence)), $months, now(), true);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SeatConflictException
     */
    public function seatsQuote(OrganizationSubscription $licence, Plan $plan, int $addedSeats): array
    {
        if (($closed = $this->schoolConflict($licence)) !== null) {
            throw $closed;
        }

        $now = now();
        $entries = $this->ledger->applied($licence);
        $term = $this->ledger->term($entries, $now);

        if (! $licence->isUsable($now) || $term->period?->starts_at === null || $term->endsAt === null) {
            throw SeatConflictException::of(SeatConflictException::LICENCE_INACTIVE);
        }

        if ($this->awaitsReview($licence, OrganizationLicenceEntry::KIND_SEATS)) {
            throw SeatConflictException::of(SeatConflictException::PAYMENT_UNDER_REVIEW);
        }

        $nextStartsAt = $term->next?->starts_at;

        $quote = $this->quotes->addSeatsQuote(
            $plan,
            $term->seats,
            $addedSeats,
            $term->period->starts_at,
            $term->endsAt,
            $nextStartsAt?->lessThan($term->endsAt) ? $nextStartsAt : null,
            $nextStartsAt === null ? 0 : $this->ledger->term($entries, $nextStartsAt)->seats,
        );

        if (($conflict = $this->seatsConflict($licence, $quote['seat_parts'], $now)) !== null) {
            throw $conflict;
        }

        return $quote;
    }

    private function applyPeriod(
        OrganizationSubscription $locked,
        LicenceOrder $order,
        ?OrganizationLicenceEntry $held = null,
        ?int $decidedByAdminId = null,
    ): OrganizationSubscription {
        $now = now()->startOfSecond();
        $order = $order->seats > 0 ? $order : $order->withSeats((int) $locked->seats_paid);
        $conflict = ($order->isPaid() ? $this->schoolConflict($locked, $held !== null) : null)
            ?? $this->periodConflict($locked, $order->seats, $order->months, $now, $order->isPaid(), $held !== null);

        if ($conflict !== null) {
            throw $conflict;
        }

        $wasGranting = $locked->grantsAccess();
        $this->ledger->adopt($locked);
        $runsUntil = $this->ledger->termAt($locked, $now)->endsAt;
        $startsAnew = $runsUntil === null || ! $wasGranting;
        $this->lockPeople($locked);

        $this->ledger->recordPeriod($locked, $order, $runsUntil ?? $now, $held, $decidedByAdminId);

        $locked->forceFill([
            'status' => OrganizationSubscriptionStatus::Active->value,
            'active_organization_id' => $locked->organization_id,
            'seats_next' => null,
            'starts_at' => $locked->starts_at ?: $now,
            'cancel_at_period_end' => false,
            'cancelled_at' => null,
            'cancellation_reason' => null,
        ]);

        if ($startsAnew) {
            $locked->forceFill([
                'usage_period_starts_at' => $now,
                'granted_by_admin_id' => $order->adminId ?? ($wasGranting ? $locked->granted_by_admin_id : null),
            ]);
        }

        $this->ledger->writeColumns($locked, $now);
        $restored = $startsAnew ? $this->seatPeople($locked) : 0;
        $this->syncMirrors($locked, $startsAnew, $now);

        $this->audit->record($locked->organization_id, $wasGranting ? 'licence.renewed' : 'licence.activated', $order->adminId, null, [
            'licence_id' => (int) $locked->getKey(),
            'seats_paid' => $order->seats,
            'restored_seats' => $restored,
        ]);

        Log::info($wasGranting ? 'organization.licence.renewed' : 'organization.licence.activated', [
            'organization_id' => (int) $locked->organization_id,
            'licence_id' => (int) $locked->getKey(),
            'seats_paid' => $order->seats,
        ]);

        return $locked->refresh();
    }

    /**
     * @param  Collection<int, OrganizationLicenceEntry>|null  $held
     */
    private function applySeats(
        OrganizationSubscription $locked,
        LicenceOrder $order,
        ?Collection $held = null,
        ?int $decidedByAdminId = null,
    ): OrganizationSubscription {
        $now = now()->startOfSecond();
        $parts = $this->partsOf($locked, $order);
        $conflict = ($order->isPaid() ? $this->schoolConflict($locked, $held !== null) : null)
            ?? $this->seatsConflict($locked, $parts, $now, $held !== null);

        if ($conflict !== null) {
            throw $conflict;
        }

        $this->ledger->adopt($locked);

        foreach ($parts as $index => $part) {
            $this->ledger->recordSeats(
                $locked,
                $order,
                $part,
                $index + 1,
                $now,
                $held?->firstWhere('part', $index + 1),
                $decidedByAdminId,
            );
        }

        $this->ledger->writeColumns($locked, $now);

        $this->audit->record($locked->organization_id, 'licence.seats_added', null, null, [
            'licence_id' => (int) $locked->getKey(),
            'added_seats' => $order->seats,
            'seats_paid' => (int) $locked->seats_paid,
        ]);

        return $locked->refresh();
    }

    private function schoolConflict(OrganizationSubscription $licence, bool $decided = false): ?SeatConflictException
    {
        return $this->schoolRefusal($this->schoolOf($licence), $decided);
    }

    /**
     * Our staff may apply money to a suspended school; a closed one takes nothing.
     */
    private function schoolRefusal(?Organization $school, bool $decided = false): ?SeatConflictException
    {
        return match (true) {
            $school === null, $school->isClosed() => SeatConflictException::of(SeatConflictException::SCHOOL_CLOSED),
            ! $decided && $school->isSuspended() => SeatConflictException::of(SeatConflictException::SCHOOL_SUSPENDED),
            default => null,
        };
    }

    private function periodConflict(
        OrganizationSubscription $licence,
        int $seats,
        int $months,
        Carbon $now,
        bool $paid,
        bool $decided = false,
    ): ?SeatConflictException {
        $entries = $this->ledger->applied($licence);
        $term = $this->ledger->term($entries, $now);
        $startsAt = $term->endsAt ?? $now;
        $endsAt = $startsAt->copy()->addMonthsNoOverflow(max(1, $months));
        $periods = $entries->where('kind', OrganizationLicenceEntry::KIND_PERIOD);
        $overlapsLater = $periods->contains(fn (OrganizationLicenceEntry $entry): bool => $entry->starts_at?->greaterThan($startsAt) === true
            && $entry->starts_at->lessThan($endsAt));

        if ($overlapsLater || ($paid && ! $decided && $term->next !== null)) {
            return SeatConflictException::of(SeatConflictException::NEXT_YEAR_PAID, [
                'date' => $periods->last()?->ends_at?->format('d.m.Y') ?? '—',
            ]);
        }

        if ($endsAt->greaterThan(Carbon::parse(self::LAST_DAY)->endOfDay())) {
            return SeatConflictException::of(SeatConflictException::PERIOD_TOO_LONG, [
                'date' => Carbon::parse(self::LAST_DAY)->format('d.m.Y'),
            ]);
        }

        $used = $this->usedSeats($licence);

        if (! $decided && $seats < $used) {
            return SeatConflictException::of(SeatConflictException::SEATS_BELOW_USED, ['used' => $used]);
        }

        $stillRunning = $entries
            ->where('kind', OrganizationLicenceEntry::KIND_SEATS)
            ->filter(fn (OrganizationLicenceEntry $entry): bool => $entry->ends_at?->greaterThan($startsAt) === true)
            ->sum('seats');

        return $seats + (int) $stillRunning > $this->maxSeats($licence) ? $this->overLimit($licence) : null;
    }

    /**
     * @param  list<array{seats: int, ends_at: Carbon|null, total_minor: int}>  $parts
     */
    private function seatsConflict(OrganizationSubscription $licence, array $parts, Carbon $now, bool $decided = false): ?SeatConflictException
    {
        $entries = $this->ledger->applied($licence);
        $term = $this->ledger->term($entries, $now);

        if (! $licence->isUsable($now) || $term->endsAt === null) {
            return SeatConflictException::of(SeatConflictException::LICENCE_INACTIVE);
        }

        foreach ($parts as $part) {
            if ($part['ends_at'] === null
                || $part['ends_at']->lessThanOrEqualTo($now)
                || (! $decided && $part['ends_at']->greaterThan($term->endsAt))) {
                return SeatConflictException::of(SeatConflictException::PRICED_TERM_PASSED);
            }
        }

        $moments = $entries
            ->where('kind', OrganizationLicenceEntry::KIND_PERIOD)
            ->pluck('starts_at')
            ->filter(fn (?Carbon $startsAt): bool => $startsAt?->greaterThan($now) === true)
            ->push($now);

        foreach ($moments as $moment) {
            $added = array_sum(array_map(
                static fn (array $part): int => $part['ends_at']?->greaterThan($moment) === true ? $part['seats'] : 0,
                $parts,
            ));

            if ($added > 0 && $this->ledger->term($entries, $moment)->seats + $added > $this->maxSeats($licence)) {
                return $this->overLimit($licence);
            }
        }

        return null;
    }

    /**
     * Between the end of a licence and the hourly job its seats are still taken, though the
     * licence counts none; a renewal below them would give away the difference.
     */
    private function usedSeats(OrganizationSubscription $licence): int
    {
        return $licence->isUsable() ? $this->capacity->numbers($licence)['used'] : (int) $licence->seats_used;
    }

    private function maxSeats(OrganizationSubscription $licence): int
    {
        return $licence->plan instanceof Plan
            ? $this->quotes->maxOnlineSeats($licence->plan)
            : (int) config('organizations.seats_max_online', 99);
    }

    private function overLimit(OrganizationSubscription $licence): SeatConflictException
    {
        return SeatConflictException::of(SeatConflictException::SEATS_OVER_LIMIT, ['max' => $this->maxSeats($licence)]);
    }

    /**
     * @return list<array{seats: int, ends_at: Carbon|null, total_minor: int}>
     */
    private function partsOf(OrganizationSubscription $licence, LicenceOrder $order): array
    {
        return $order->parts ?? [[
            'seats' => $order->seats,
            'ends_at' => $order->orderedAt === null ? null : $this->ledger->endKnownAt($licence, $order->orderedAt),
            'total_minor' => (int) $order->totalMinor,
        ]];
    }

    /**
     * The common order of locks: school, licence, its rows, invitations, members, users,
     * subscriptions. A payment, its order or an invoice is locked before all of them.
     */
    private function lock(OrganizationSubscription $licence): OrganizationSubscription
    {
        [$school, $locked] = $this->capacity->lockSchoolAndLicence((int) $licence->organization_id);

        if ($school === null || $locked?->is($licence) !== true) {
            throw (new ModelNotFoundException)->setModel(OrganizationSubscription::class, [$licence->getKey()]);
        }

        $this->schools[$locked] = $school;

        return $this->ledger->hold($locked);
    }

    private function schoolOf(OrganizationSubscription $licence): ?Organization
    {
        return $this->schools[$licence] ?? Organization::query()->find($licence->organization_id);
    }

    private function lockPeople(OrganizationSubscription $locked): void
    {
        OrganizationInvite::query()
            ->where('organization_id', $locked->organization_id)
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        OrganizationMember::query()
            ->where('organization_id', $locked->organization_id)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
    }

    private function seatPeople(OrganizationSubscription $locked): int
    {
        $this->activateOwnerSeat($locked);
        $restored = $this->restoreExpiredSeats($locked);
        $this->capacity->withdrawBeyondCapacity($locked->refresh());

        return $restored;
    }

    /**
     * Advancing a mirror's period anchor is what gives each teacher a fresh
     * feature_usages bucket, so only a licence that starts anew may do it; a year paid
     * ahead keeps the bucket the seat is already spending.
     */
    private function syncMirrors(OrganizationSubscription $locked, bool $restartAnchor, Carbon $now): void
    {
        $mirrorIds = OrganizationMember::query()
            ->where('organization_id', $locked->organization_id)
            ->whereIn('seat_status', SeatStatus::seatConsumingValues())
            ->whereNotNull('subscription_id')
            ->lockForUpdate()
            ->pluck('subscription_id')
            ->all();

        Subscription::query()
            ->whereIn('id', $mirrorIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(function (Subscription $mirror) use ($locked, $restartAnchor, $now): void {
                $anchor = $mirror->current_period_starts_at;

                if ($restartAnchor || $anchor === null || $anchor->greaterThan($now)) {
                    $anchor = $now;
                }

                Subscription::query()
                    ->whereKey($mirror->getKey())
                    ->update([
                        'current_period_starts_at' => $anchor,
                        'current_period_ends_at' => $locked->current_period_ends_at,
                        'ends_at' => $locked->current_period_ends_at,
                        'updated_at' => now(),
                    ]);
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
        $ownerId = (int) $this->schoolOf($licence)?->owner_user_id;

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
            ->lockForUpdate()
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
     * A refund takes back exactly the rows its payment wrote, in the caller's transaction,
     * and nobody loses a seat through it unless the running period itself goes. A payment
     * without a row changes nothing and goes to our staff.
     */
    public function reverseForPayment(Payment $payment, string $reason): ?OrganizationSubscription
    {
        if ($payment->organization_subscription_id === null) {
            return null;
        }

        $licence = OrganizationSubscription::query()->find($payment->organization_subscription_id);

        if (! $licence instanceof OrganizationSubscription) {
            return null;
        }

        $licence = $this->lock($licence);

        if ($payment->isEnteredByHand()) {
            $this->ledger->adopt($licence, $payment);
        }

        $entries = OrganizationLicenceEntry::query()
            ->where('payment_id', $payment->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($entries->isEmpty()) {
            $this->requestRefundReview($licence, $payment, self::REVIEW_REFUND_WITHOUT_ENTRY);

            return $licence;
        }

        $this->ledger->adopt($licence);
        $now = now();

        foreach ($entries as $entry) {
            if ($entry->status === OrganizationLicenceEntry::STATUS_REVERSED
                || $entry->reason === OrganizationLicenceEntry::REASON_REFUND_KEPT) {
                continue;
            }

            if ($entry->status === OrganizationLicenceEntry::STATUS_APPLIED
                && $entry->kind === OrganizationLicenceEntry::KIND_PERIOD
                && $entry->covers($now)
                && $this->ledger->termAt($licence, $now)->next !== null) {
                if ($entry->reason !== OrganizationLicenceEntry::REASON_REFUND_WAITS) {
                    $entry->forceFill(['reason' => OrganizationLicenceEntry::REASON_REFUND_WAITS])->save();
                    $this->requestRefundReview($licence, $payment, OrganizationLicenceEntry::REASON_REFUND_WAITS);
                }

                continue;
            }

            $this->takeBack($licence, $entry, OrganizationLicenceEntry::REASON_REFUNDED, $reason, $now);
        }

        return $licence->refresh();
    }

    public function reportPartialRefund(Payment $payment): void
    {
        $licence = $payment->organization_subscription_id === null
            ? null
            : OrganizationSubscription::query()->find($payment->organization_subscription_id);

        if ($licence instanceof OrganizationSubscription) {
            $this->requestRefundReview($licence, $payment, self::REVIEW_PARTIAL_REFUND);
        }
    }

    private function takeBack(
        OrganizationSubscription $locked,
        OrganizationLicenceEntry $entry,
        string $entryReason,
        string $closingReason,
        Carbon $now,
        ?int $decidedByAdminId = null,
    ): void {
        $wasApplied = $entry->status === OrganizationLicenceEntry::STATUS_APPLIED;
        $wasRunning = $wasApplied && $entry->covers($now);
        $wasAhead = $wasApplied && $entry->starts_at?->greaterThan($now) === true;
        $seatsBefore = (int) $locked->seats_paid;

        $this->ledger->reverse($entry, $entryReason, $decidedByAdminId);

        if (! $wasRunning && ! $wasAhead) {
            return;
        }

        $this->lockPeople($locked);

        if ($entry->kind === OrganizationLicenceEntry::KIND_PERIOD && $wasRunning) {
            $this->closeForRefund($locked, $entry, $closingReason, $now);

            return;
        }

        if (! $locked->grantsAccess()) {
            return;
        }

        $term = $this->ledger->writeColumns($locked, $now);
        $this->capacity->withdrawBeyondCapacity($locked);
        $this->syncMirrors($locked, false, $now);

        $shortfall = max(0, (int) $locked->seats_used - (int) $locked->seats_paid);
        $context = [
            'licence_id' => (int) $locked->getKey(),
            'payment_id' => $entry->payment_id,
            'refunded_seats' => (int) $entry->seats,
            'removed_seats' => max(0, $seatsBefore - (int) $locked->seats_paid),
            'seats_paid' => (int) $locked->seats_paid,
        ];

        $this->audit->record(
            $locked->organization_id,
            $entry->kind === OrganizationLicenceEntry::KIND_SEATS ? self::ACTION_SEATS_REVERSED : 'licence.period_reversed',
            $decidedByAdminId,
            null,
            $context,
        );

        if ($shortfall > 0) {
            $this->audit->record($locked->organization_id, self::ACTION_SEATS_REVERSAL_INCOMPLETE, $decidedByAdminId, null, $context + [
                'shortfall_seats' => $shortfall,
                'seats_used' => (int) $locked->seats_used,
            ]);

            Log::warning('organization.licence.seats_reversal_incomplete', $context + [
                'organization_id' => (int) $locked->organization_id,
                'shortfall_seats' => $shortfall,
                'seats_used' => (int) $locked->seats_used,
            ]);
        }

        if ($term->endsAt !== null && $term->next?->starts_at?->greaterThan($term->endsAt) === true) {
            $this->requestRefundReview($locked, $entry->payment, self::REVIEW_REFUND_LEFT_GAP);
        }

        Log::info('organization.licence.entry_reversed', $context + [
            'organization_id' => (int) $locked->organization_id,
            'kind' => $entry->kind,
        ]);
    }

    private function closeForRefund(OrganizationSubscription $locked, OrganizationLicenceEntry $entry, string $reason, Carbon $now): void
    {
        if (! $locked->grantsAccess()) {
            return;
        }

        $locked->forceFill([
            'status' => OrganizationSubscriptionStatus::Cancelled->value,
            'active_organization_id' => null,
            'cancelled_at' => $now,
            'cancellation_reason' => mb_substr($reason, 0, 255),
        ])->save();

        $this->releaseSeats($locked, OrganizationMember::RELEASE_LICENCE_REVERSED);

        $this->audit->record($locked->organization_id, 'licence.reversed', null, null, [
            'licence_id' => (int) $locked->getKey(),
            'payment_id' => $entry->payment_id,
        ]);

        Log::info('organization.licence.closed_by_refund', [
            'organization_id' => (int) $locked->organization_id,
            'licence_id' => (int) $locked->getKey(),
            'payment_id' => $entry->payment_id,
        ]);

        $addedSeatsRemain = $locked->entries()
            ->where('status', OrganizationLicenceEntry::STATUS_APPLIED)
            ->where('kind', OrganizationLicenceEntry::KIND_SEATS)
            ->where('ends_at', '>', $now)
            ->lockForUpdate()
            ->first() !== null;

        if ($addedSeatsRemain) {
            $this->requestRefundReview($locked, $entry->payment, self::REVIEW_SEATS_WITHOUT_PERIOD);
        }
    }

    private function requestRefundReview(OrganizationSubscription $licence, ?Payment $payment, string $reason): void
    {
        $this->requestReview($licence, $payment, $reason, self::ACTION_REFUND_REVIEW);
    }

    private function requestReview(OrganizationSubscription $licence, ?Payment $payment, string $reason, string $action): void
    {
        $paymentId = $payment === null ? null : (int) $payment->getKey();

        $this->audit->record($licence->organization_id, $action, null, null, [
            'licence_id' => (int) $licence->getKey(),
            'payment_id' => $paymentId,
            'reason' => $reason,
        ]);

        Log::warning($action === self::ACTION_REFUND_REVIEW ? 'organization.licence.refund_review' : 'organization.licence.payment_without_row', [
            'organization_id' => (int) $licence->organization_id,
            'licence_id' => (int) $licence->getKey(),
            'payment_id' => $paymentId,
            'reason' => $reason,
        ]);

        $this->alertStaff($licence, $paymentId, $reason);
    }

    private function alertStaff(OrganizationSubscription $licence, ?int $paymentId, string $reason): void
    {
        $organizationId = (int) $licence->organization_id;

        DB::afterCommit(static function () use ($organizationId, $paymentId, $reason): void {
            try {
                SendLicenceReviewAlertJob::dispatch($organizationId, $paymentId, $reason);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * Our staff end a wait: "Apply" gives what was paid for, "Money returned" takes it back.
     * Returns false when somebody else has already decided.
     *
     * @param  list<int>  $reviewedGrantIds  the grants the operator was shown and confirmed
     *
     * @throws SeatConflictException
     */
    public function decide(OrganizationLicenceEntry $entry, User $admin, bool $apply, bool $separateFromGrant = false, array $reviewedGrantIds = []): bool
    {
        return DB::transaction(function () use ($entry, $admin, $apply, $separateFromGrant, $reviewedGrantIds): bool {
            $payment = $entry->payment_id === null
                ? null
                : Payment::query()->whereKey($entry->payment_id)->lockForUpdate()->first();
            $refundOpen = $payment !== null && RefundRules::hasOpenClaim((int) $payment->getKey());
            $licence = $this->lock(OrganizationSubscription::query()->findOrFail($entry->organization_subscription_id));

            Gate::forUser($admin)->authorize('manageLicence', $licence->organization);

            $waiting = $this->waitingWith($entry);

            if ($waiting->isEmpty()) {
                return false;
            }

            $adminId = (int) $admin->getKey();
            $first = $waiting->firstOrFail();
            $wasDeferred = $first->status === OrganizationLicenceEntry::STATUS_DEFERRED;

            if (! $apply && $wasDeferred && $payment?->status === PaymentStatus::Paid) {
                throw SeatConflictException::of(SeatConflictException::PAYMENT_NOT_RETURNED);
            }

            if (! $apply) {
                $this->ledger->adopt($licence);
                $now = now();

                $waiting->each(fn (OrganizationLicenceEntry $waits) => $this->takeBack(
                    $licence,
                    $waits,
                    OrganizationLicenceEntry::REASON_RETURNED,
                    OrganizationLicenceEntry::REASON_RETURNED,
                    $now,
                    $adminId,
                ));
            } elseif (! $wasDeferred) {
                $waiting->each(fn (OrganizationLicenceEntry $waits) => $waits->forceFill([
                    'reason' => OrganizationLicenceEntry::REASON_REFUND_KEPT,
                    'decided_by_admin_id' => $adminId,
                ])->save());
            } elseif ($payment instanceof Payment && $payment->status !== PaymentStatus::Paid) {
                throw SeatConflictException::of(SeatConflictException::PAYMENT_RETURNED);
            } elseif ($refundOpen) {
                throw $this->refundStillOpen('separate_from_grant', $payment);
            } else {
                $grants = $this->grantIdsSince($licence, $first);
                $besideGrant = $grants !== [];

                if ($besideGrant && ! $separateFromGrant) {
                    throw ValidationException::withMessages(['separate_from_grant' => __('admin.organizations.review_grant_overlap')]);
                }

                if ($grants !== array_map(intval(...), $reviewedGrantIds)) {
                    throw ValidationException::withMessages(['separate_from_grant' => __('admin.organizations.review_grants_changed')]);
                }

                $this->ledger->adopt($licence);
                $grants = $this->grantIdsSince($licence, $first);
                $this->applyHeld($licence, $waiting, $adminId);

                if ($besideGrant) {
                    $this->adminAudit->record(
                        $admin,
                        $payment?->user,
                        'payment.applied_beside_grant',
                        __('admin.audit.summaries.payment_applied_beside_grant'),
                        after: [
                            'licence_id' => (int) $licence->getKey(),
                            'licence_entry_id' => (int) $first->getKey(),
                            'payment_id' => $payment?->displayReference(),
                            'payment_amount_minor' => (int) $payment?->amount_minor,
                            'grant_entry_ids' => $grants,
                        ],
                    );
                }
            }

            $this->audit->record($licence->organization_id, $apply ? 'licence.payment_applied' : 'licence.payment_returned', $adminId, null, [
                'licence_id' => (int) $licence->getKey(),
                'payment_id' => $first->payment_id,
                'invoice_id' => $first->organization_invoice_id,
            ] + ($apply && ! $wasDeferred ? ['resolution' => OrganizationLicenceEntry::REASON_REFUND_KEPT] : []));

            if ($apply && $wasDeferred && $payment instanceof Payment && ($returnedMinor = $payment->settledRefundMinor()) > 0) {
                $this->adminAudit->record(
                    $admin,
                    $payment->user,
                    'payment.applied_after_partial_refund',
                    __('admin.audit.summaries.payment_applied_after_partial_refund'),
                    after: [
                        'licence_id' => (int) $licence->getKey(),
                        'payment_id' => $payment->displayReference(),
                        'payment_amount_minor' => (int) $payment->amount_minor,
                        'refunded_amount_minor' => $returnedMinor,
                    ],
                );
            }

            if ($apply && $wasDeferred && $payment instanceof Payment) {
                $this->refreshReceipt($payment);
            }

            return true;
        }, 3);
    }

    private function refundStillOpen(string $field, Payment $payment): ValidationException
    {
        return ValidationException::withMessages([$field => __('admin.organizations.review_refund_open', [
            'payment' => $payment->displayReference(),
            'settle' => __('admin.refund_requests.settle'),
            'confirm' => __('admin.actions.confirm_stale_refund'),
            'abandon' => __('admin.actions.abandon_refund'),
        ])]);
    }

    private function refreshReceipt(Payment $payment): void
    {
        DB::afterCommit(function () use ($payment): void {
            app(PaymentReceiptService::class)->discardRendered($payment);

            if ($payment->payment_intent_id !== null) {
                SendPaymentReceiptEmailJob::dispatch((int) $payment->getKey());
            }
        });
    }

    /**
     * Our staff say that a period given after this money came was given for it: the payment
     * moves to the row of that grant, so a refund of it takes that period back, and the
     * school is free to buy again. No seat, date or status of the licence moves. Returns
     * false when somebody else has already decided.
     */
    public function coverByGrant(OrganizationLicenceEntry $entry, User $admin, int $grantEntryId): bool
    {
        return DB::transaction(function () use ($entry, $admin, $grantEntryId): bool {
            if ($entry->organization_invoice_id !== null) {
                OrganizationInvoice::query()->whereKey($entry->organization_invoice_id)->lockForUpdate()->first();
            }

            $payment = Payment::query()->whereKey($entry->payment_id)->lockForUpdate()->first();
            $refundOpen = $payment !== null && RefundRules::hasOpenClaim((int) $payment->getKey());
            $licence = $this->lock(OrganizationSubscription::query()->findOrFail($entry->organization_subscription_id));

            Gate::forUser($admin)->authorize('manageLicence', $licence->organization);

            $held = $this->waitingWith($entry)->firstWhere('status', OrganizationLicenceEntry::STATUS_DEFERRED);

            if (! $held instanceof OrganizationLicenceEntry) {
                return false;
            }

            if ($payment?->status !== PaymentStatus::Paid) {
                throw SeatConflictException::of(SeatConflictException::PAYMENT_RETURNED);
            }

            if ($refundOpen) {
                throw $this->refundStillOpen('grant_entry_id', $payment);
            }

            $grant = $this->grantsCovering($held->setRelation('payment', $payment), $grantEntryId)->first();

            if (! $grant instanceof OrganizationLicenceEntry) {
                throw ValidationException::withMessages(['grant_entry_id' => __('admin.organizations.review_cover_unavailable')]);
            }

            $invoiceId = $held->organization_invoice_id;
            $held->forceFill(['payment_id' => null, 'organization_invoice_id' => null]);
            $this->ledger->reverse($held, OrganizationLicenceEntry::REASON_COVERED, (int) $admin->getKey());
            $grant->forceFill(['payment_id' => $payment->getKey(), 'organization_invoice_id' => $invoiceId])->save();

            $this->adminAudit->record(
                $admin,
                $payment->user,
                'payment.covered_by_grant',
                __('admin.audit.summaries.payment_covered_by_grant'),
                after: [
                    'licence_id' => (int) $licence->getKey(),
                    'licence_entry_id' => (int) $held->getKey(),
                    'grant_entry_id' => (int) $grant->getKey(),
                    'payment_id' => $payment->displayReference(),
                    'payment_amount_minor' => (int) $payment->amount_minor,
                    'refunded_amount_minor' => $payment->settledRefundMinor(),
                ],
            );
            $this->audit->record($licence->organization_id, 'licence.payment_covered', (int) $admin->getKey(), null, [
                'licence_id' => (int) $licence->getKey(),
                'payment_id' => (int) $payment->getKey(),
                'invoice_id' => $invoiceId,
            ]);
            $this->refreshReceipt($payment);

            return true;
        }, 3);
    }

    /**
     * Grants a held payment can be closed with: given since it was bought, carrying no money
     * yet and giving no less than it bought. A row adopted from the licence columns does not say
     * when or for what it was given, so it is not among them. Naming one locks it alone.
     *
     * @return Collection<int, OrganizationLicenceEntry>
     */
    public function grantsCovering(OrganizationLicenceEntry $entry, ?int $lockedGrantId = null): Collection
    {
        $boughtAt = $this->boughtAt($entry);

        if ($boughtAt === null
            || $entry->status !== OrganizationLicenceEntry::STATUS_DEFERRED
            || $entry->kind !== OrganizationLicenceEntry::KIND_PERIOD
            || $entry->payment?->status !== PaymentStatus::Paid) {
            return collect();
        }

        return OrganizationLicenceEntry::query()
            ->givenWithoutPayment()
            ->where('organization_subscription_id', $entry->organization_subscription_id)
            ->where(fn (Builder $written) => $written
                ->whereNull('reason')
                ->orWhere('reason', '!=', OrganizationLicenceEntry::REASON_ADOPTED))
            ->where('applied_at', '>', $boughtAt)
            ->where('seats', '>=', (int) $entry->seats)
            ->where('months', '>=', (int) $entry->months)
            ->when($lockedGrantId !== null, fn (Builder $grants) => $grants->whereKey($lockedGrantId)->lockForUpdate())
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * A period our staff gave after this money came may be what made up for it, and no
     * column says so: a person has to tell before the money gives a period of its own.
     */
    public function overlapsGrant(OrganizationLicenceEntry $entry): bool
    {
        return $entry->licence !== null && $this->grantIdsSince($entry->licence, $entry) !== [];
    }

    /**
     * A bank transfer is marked paid by our staff after the money has come, so a period given
     * since its invoice was issued may already stand for it.
     */
    private function boughtAt(OrganizationLicenceEntry $entry): ?Carbon
    {
        return $entry->invoice->issued_at ?? $entry->payment?->paid_at;
    }

    /**
     * A grant that covers another payment stays in the list: it may have been given for both.
     * The one period no row covers yet has no id, and counts as paid when money is known for it.
     *
     * @return Collection<int, OrganizationLicenceEntry>
     */
    public function grantsSince(OrganizationSubscription $licence, OrganizationLicenceEntry $entry): Collection
    {
        if ($entry->status !== OrganizationLicenceEntry::STATUS_DEFERRED || $entry->kind !== OrganizationLicenceEntry::KIND_PERIOD) {
            return collect();
        }

        $boughtAt = $this->boughtAt($entry);

        return $this->ledger->applied($licence)
            ->filter(fn (OrganizationLicenceEntry $given): bool => $given->kind === OrganizationLicenceEntry::KIND_PERIOD
                && $given->granted_by_admin_id !== null
                && $given->payment?->isEnteredByHand() !== true
                && ($boughtAt === null || $given->applied_at === null || $given->applied_at->greaterThan($boughtAt))
                && ($given->exists || $this->ledger->paymentOfGrant($licence, $given) === null))
            ->sortBy(fn (OrganizationLicenceEntry $given): int => (int) $given->getKey())
            ->values();
    }

    /**
     * @return list<int> ascending, 0 for the period no row covers yet
     */
    public function grantIdsSince(OrganizationSubscription $licence, OrganizationLicenceEntry $entry): array
    {
        return array_values($this->grantsSince($licence, $entry)
            ->map(fn (OrganizationLicenceEntry $given): int => (int) $given->getKey())
            ->all());
    }

    /**
     * @param  Collection<int, OrganizationLicenceEntry>  $held
     */
    private function applyHeld(OrganizationSubscription $locked, Collection $held, int $adminId): void
    {
        $first = $held->firstOrFail();
        $endsKnown = $held->every(fn (OrganizationLicenceEntry $entry): bool => $entry->ends_at !== null);
        $runsUntil = $this->ledger->termAt($locked, now())->period?->ends_at;

        $order = new LicenceOrder(
            kind: $first->kind,
            seats: (int) ($first->kind === OrganizationLicenceEntry::KIND_SEATS ? $held->sum('seats') : $first->seats),
            months: (int) $first->months,
            unitPriceMinor: (int) $first->unit_price_minor,
            totalMinor: (int) $held->sum('total_price_minor'),
            parts: $first->kind === OrganizationLicenceEntry::KIND_SEATS
                ? array_values($held->sortBy('part')->map(fn (OrganizationLicenceEntry $entry): array => [
                    'seats' => (int) $entry->seats,
                    'ends_at' => $endsKnown ? $entry->ends_at : $runsUntil,
                    'total_minor' => (int) $entry->total_price_minor,
                ])->all())
                : null,
            paymentId: $first->payment_id,
            invoiceId: $first->organization_invoice_id,
            adminId: $first->granted_by_admin_id,
        );

        $first->kind === OrganizationLicenceEntry::KIND_SEATS
            ? $this->applySeats($locked, $order, $held, $adminId)
            : $this->applyPeriod($locked, $order, $first, $adminId);
    }

    /**
     * @return Collection<int, OrganizationLicenceEntry>
     */
    private function waitingWith(OrganizationLicenceEntry $entry): Collection
    {
        return OrganizationLicenceEntry::query()
            ->where('organization_subscription_id', $entry->organization_subscription_id)
            ->where(fn ($same) => $same
                ->whereKey($entry->getKey())
                ->when($entry->payment_id !== null, fn ($query) => $query->orWhere('payment_id', $entry->payment_id)))
            ->awaitingDecision()
            ->orderBy('part')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @return Collection<int, OrganizationLicenceEntry>
     */
    private function entriesOfOrder(LicenceOrder $order): Collection
    {
        if (! $order->isPaid()) {
            return collect();
        }

        return OrganizationLicenceEntry::query()
            ->where(fn ($entries) => $order->paymentId !== null
                ? $entries->where('payment_id', $order->paymentId)
                : $entries->where('organization_invoice_id', $order->invoiceId))
            ->lockForUpdate()
            ->get();
    }

    /**
     * Ends the licence the caller saw run out. The end is compared under the lock: a year
     * paid between the read and the lock moves it, and that year must not be closed.
     */
    public function expire(OrganizationSubscription $licence): OrganizationSubscription
    {
        return DB::transaction(function () use ($licence): OrganizationSubscription {
            $locked = $this->lock($licence);
            $now = now();
            $endsAt = $locked->current_period_ends_at;

            if (! $locked->grantsAccess()
                || $endsAt === null
                || $endsAt->greaterThan($now)
                || $licence->current_period_ends_at?->equalTo($endsAt) !== true
                || $this->ledger->termAt($locked, $now)->period !== null) {
                return $locked;
            }

            $locked->forceFill([
                'status' => OrganizationSubscriptionStatus::Expired->value,
                'active_organization_id' => null,
            ])->save();

            $this->lockPeople($locked);
            $this->releaseSeats($locked, OrganizationMember::RELEASE_LICENCE_EXPIRED);

            $this->audit->record($locked->organization_id, 'licence.expired', null, null, [
                'licence_id' => (int) $locked->getKey(),
            ]);

            Log::info('organization.licence.expired', [
                'organization_id' => (int) $locked->organization_id,
                'licence_id' => (int) $locked->getKey(),
            ]);

            return $locked->refresh();
        }, 3);
    }

    private function releaseSeats(OrganizationSubscription $locked, string $reason): void
    {
        // Chunked, not loaded whole: the release stays inside this transaction
        // because `RefundService` requires a refunded licence to take its seats
        // with it atomically, so only the working set is bounded here.
        OrganizationMember::query()
            ->where('organization_id', $locked->organization_id)
            ->whereIn('seat_status', SeatStatus::seatConsumingValues())
            ->lockForUpdate()
            ->chunkById(50, function ($members) use ($reason): void {
                foreach ($members as $member) {
                    $this->seats->release($member, $reason);
                }
            });

        $locked->forceFill(['seats_used' => 0])->save();
    }

    /**
     * Licences whose rows say something else than their columns because time has passed: a
     * year paid ahead has begun, or added seats have run out.
     */
    public function advancePeriods(int &$failed = 0): int
    {
        $advanced = 0;

        OrganizationSubscription::query()
            ->whereHas('entries', fn ($entries) => $entries->where('status', OrganizationLicenceEntry::STATUS_APPLIED))
            ->with(['entries' => fn ($entries) => $entries
                ->with('payment:id,status')
                ->where('status', OrganizationLicenceEntry::STATUS_APPLIED)])
            ->lazyById(100)
            ->each(function (OrganizationSubscription $licence) use (&$advanced, &$failed): void {
                try {
                    $advanced += (int) $this->advanceOne($licence);
                } catch (Throwable $exception) {
                    report($exception);
                    $failed++;
                }
            });

        return $advanced;
    }

    /**
     * What the hourly job would do to this licence now, under the caller's lock.
     */
    public function catchUp(OrganizationSubscription $locked): void
    {
        $this->ledger->hold($locked);
        $now = now();

        if ($locked->grantsAccess() && $this->mustAdvance($locked, $now)) {
            $this->advance($locked, $now);
        }
    }

    private function advanceOne(OrganizationSubscription $licence): bool
    {
        if ($this->doubt($licence, now()) === null && ! $this->mustAdvance($licence, now())) {
            return false;
        }

        return DB::transaction(function () use ($licence): bool {
            $locked = $this->lock($licence);
            $now = now();
            $this->raiseOnce($locked, $this->doubt($locked, $now));

            if (! $this->mustAdvance($locked, $now)) {
                return false;
            }

            $this->advance($locked, $now);

            return true;
        }, 3);
    }

    private function mustAdvance(OrganizationSubscription $licence, Carbon $now): bool
    {
        $term = $this->ledger->termAt($licence, $now);

        if ($term->period === null || ($licence->grantsAccess() && ! $this->ledger->differsFromColumns($licence, $term))) {
            return false;
        }

        return $this->begins($licence, $term) || $this->doubt($licence, $now) === null;
    }

    private function begins(OrganizationSubscription $licence, LicenceTerm $term): bool
    {
        return $licence->current_period_starts_at === null
            || $term->period?->starts_at?->greaterThan($licence->current_period_starts_at) === true;
    }

    /**
     * What a release without rows left behind after a rollback: it refunds and sells in the
     * columns alone. Until our staff look, the columns stand and only a new period begins.
     *
     * @return array{0: string, 1: Payment}|null
     */
    private function doubt(OrganizationSubscription $licence, Carbon $now): ?array
    {
        $refunded = $this->ledger->rowLeftByRefund($licence)?->payment;

        if ($refunded instanceof Payment) {
            return [self::REVIEW_ROW_LEFT_BY_REFUND, $refunded];
        }

        $term = $this->ledger->termAt($licence, $now);

        if ($term->period === null
            || ! $licence->grantsAccess()
            || $term->seats >= (int) $licence->seats_paid
            || $this->begins($licence, $term)) {
            return null;
        }

        $sold = Payment::query()
            ->where('organization_subscription_id', $licence->getKey())
            ->paidAfterFirstRow()
            ->latest('id')
            ->first();

        return $sold instanceof Payment ? [self::REVIEW_PAYMENT_WITHOUT_ROW, $sold] : null;
    }

    /**
     * @param  array{0: string, 1: Payment}|null  $doubt
     */
    private function raiseOnce(OrganizationSubscription $locked, ?array $doubt): void
    {
        if ($doubt === null) {
            return;
        }

        [$reason, $payment] = $doubt;
        $action = $reason === self::REVIEW_PAYMENT_WITHOUT_ROW ? 'licence.payment_held' : self::ACTION_REFUND_REVIEW;
        $raised = OrganizationAuditLog::query()
            ->where('organization_id', $locked->organization_id)
            ->where('action', $action)
            ->where('context->payment_id', (int) $payment->getKey())
            ->where('context->reason', $reason)
            ->exists();

        if (! $raised) {
            $this->requestReview($locked, $payment, $reason, $action);
        }
    }

    private function advance(OrganizationSubscription $locked, Carbon $now): void
    {
        $opens = ! $locked->grantsAccess();
        $periodBefore = $locked->current_period_starts_at;

        $this->ledger->adopt($locked);
        $this->lockPeople($locked);

        if ($opens) {
            $locked->forceFill([
                'status' => OrganizationSubscriptionStatus::Active->value,
                'active_organization_id' => $locked->organization_id,
                'usage_period_starts_at' => $now->copy()->startOfSecond(),
                'cancel_at_period_end' => false,
                'cancelled_at' => null,
                'cancellation_reason' => null,
            ]);
        }

        $this->ledger->writeColumns($locked, $now);
        $opens ? $this->seatPeople($locked) : $this->capacity->withdrawBeyondCapacity($locked);
        $this->syncMirrors($locked, $opens, $now);

        if (! $opens && $periodBefore !== null && $locked->current_period_starts_at?->equalTo($periodBefore) === true) {
            return;
        }

        $this->audit->record($locked->organization_id, 'licence.period_started', null, null, [
            'licence_id' => (int) $locked->getKey(),
            'seats_paid' => (int) $locked->seats_paid,
        ]);

        Log::info('organization.licence.period_started', [
            'organization_id' => (int) $locked->organization_id,
            'licence_id' => (int) $locked->getKey(),
            'seats_paid' => (int) $locked->seats_paid,
        ]);
    }

    /**
     * True until our staff have decided: neither a later grant nor a later payment hides a
     * payment that is still held. A payment whose held row could not be written counts too.
     */
    public function awaitsReview(OrganizationSubscription $licence, ?string $kind = null): bool
    {
        return $licence->entries()
            ->where('status', OrganizationLicenceEntry::STATUS_DEFERRED)
            ->when($kind !== null, fn ($entries) => $entries->where('kind', $kind))
            ->exists()
            || Payment::query()
                ->where('organization_subscription_id', $licence->getKey())
                ->heldWithoutRow()
                ->exists();
    }

    public function renewalAwaitsReview(OrganizationSubscription $licence): bool
    {
        return $this->awaitsReview($licence);
    }

    public function setSeatsNext(OrganizationSubscription $licence, ?int $seatsNext): OrganizationSubscription
    {
        return DB::transaction(function () use ($licence, $seatsNext): OrganizationSubscription {
            $locked = $this->lock($licence);
            $plan = $locked->plan;

            if ($seatsNext !== null && $plan instanceof Plan) {
                // Clamped against the seats actually in use as well as the plan band, so the
                // number that fills in the form is one that can be bought.
                $min = max(1, (int) $plan->seat_min, $this->usedSeats($locked));
                $max = max($min, $this->quotes->maxOnlineSeats($plan));
                $seatsNext = max($min, min($max, $seatsNext));
            }

            $locked->forceFill(['seats_next' => $seatsNext])->save();

            $this->audit->record($locked->organization_id, 'licence.seats_next_set', null, null, [
                'seats_next' => $seatsNext,
            ]);

            return $locked->refresh();
        }, 3);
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
            ->where('current_period_ends_at', '<=', $reference)
            ->lazyById(100);
    }

    private function activateOwnerSeat(OrganizationSubscription $licence): void
    {
        $organization = $this->schoolOf($licence);

        if (! $organization instanceof Organization) {
            return;
        }

        $owner = OrganizationMember::query()
            ->where('organization_id', $licence->organization_id)
            ->where('user_id', $organization->owner_user_id)
            ->lockForUpdate()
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
