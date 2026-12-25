<?php

namespace App\Services\Billing;

use App\Enums\PaymentStatus;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Billing\Refunds\RefundEligibility;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Support\SupportTicketService;
use App\Support\Localization;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class SupportRefundRequestService
{
    private const TIMEZONE = 'Asia/Tashkent';

    private const WINDOW_DAYS = 7;

    /**
     * Keyed by account and payment: the verdict excludes the payment it is read for,
     * which may hold an open refund claim of its own, and a renewal is read under its
     * own cap, so one verdict per account would answer a listing with the wrong rule.
     *
     * @var array<string, bool>
     */
    private array $allowanceSpentCache = [];

    /**
     * @var array<int, bool>
     */
    private array $openRequestCache = [];

    /**
     * @var array<int, bool>
     */
    private array $carriedCache = [];

    public function __construct(
        private readonly RefundService $refunds,
        private readonly SupportTicketService $tickets,
        private readonly AdminAuditLogService $audit,
    ) {}

    /**
     * Read-only intake verdict for one payment. It never writes and never throws, so
     * the user-facing history page and the admin panel read the same rules the intake
     * guard enforces instead of re-deriving them.
     *
     * Callers listing payments must eager-load `provider`, `intent` and `refundRequest`; the
     * open-request fact is resolved once per user and the allowance once per payment.
     */
    public function eligibility(User $user, Payment $payment): RefundEligibility
    {
        return $this->evaluate(
            (int) $user->getKey(),
            $payment,
            $this->loadedRefundRequest($payment),
            fn (): bool => $this->allowanceSpentCache[$this->allowanceCacheKey($user, $payment)] ??= RefundRules::allowanceIsSpent($payment),
            fn (): bool => $this->openRequestCache[(int) $user->getKey()] ??= $this->hasOpenRequest($user, locked: false),
            fn (): bool => $this->carriedCache[(int) $payment->getKey()] ??= RefundRules::carriedIntoUpgrade($payment),
        );
    }

    public function submit(User $user, string $paymentPublicId, string $reason): RefundRequest
    {
        $reason = $this->normalizeReason($reason);

        [$request, $reference] = DB::transaction(function () use ($user, $paymentPublicId, $reason): array {
            $payment = Payment::query()
                ->with('provider')
                ->where('public_id', $paymentPublicId)
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            if (! $payment instanceof Payment) {
                $this->refuse(RefundEligibility::CODE_NOT_PAID);
            }

            // Neither read takes a row lock. The payment row above already serializes two
            // submissions on the same payment, and `open_user_id` is what separates two
            // payments of one account — an empty-range `FOR UPDATE` here would only add a
            // gap lock two different users can deadlock on, turning a refusal into a 500.
            $existing = RefundRequest::query()->where('payment_id', $payment->getKey())->first();

            $eligibility = $this->evaluate(
                (int) $user->getKey(),
                $payment,
                $existing,
                fn (): bool => RefundRules::allowanceIsSpent($payment),
                fn (): bool => $this->hasOpenRequest($user, locked: false),
                fn (): bool => RefundRules::carriedIntoUpgrade($payment),
            );

            if (! $eligibility->allowed) {
                $this->refuse((string) $eligibility->code);
            }

            try {
                $request = RefundRequest::query()->create([
                    'payment_id' => $payment->getKey(),
                    'user_id' => $user->getKey(),
                    'status' => RefundRequest::STATUS_PENDING,
                    'reason' => $reason,
                    'requested_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Two submissions on two different payments serialize on different payment
                // rows, so only `refund_requests.open_user_id` can separate them. The loser
                // reads as the refusal the check above would have given it.
                $this->refuse(RefundEligibility::CODE_ALREADY_REQUESTED);
            }

            return [$request, $payment->displayReference()];
        });

        return $this->openSupportTicket($user, $request, $reference, $reason);
    }

    /**
     * Ticket creation fans out to every staff member and dispatches an event, so it runs
     * once the payment row lock is released. A request that never obtained its ticket
     * holds the account's only open slot with nowhere to answer it, so the intake is
     * withdrawn rather than left in that state.
     */
    private function openSupportTicket(
        User $user,
        RefundRequest $request,
        string $reference,
        string $reason,
    ): RefundRequest {
        try {
            $ticket = $this->tickets->createTicket($user, [
                'category' => SupportTicket::CATEGORY_REFUND,
                'subject' => __('support.refund.ticket_subject', [
                    'payment' => $reference,
                ], $user->preferredLocale()),
                'message' => $reason,
            ], allowSystemCategory: true);
        } catch (Throwable $exception) {
            $request->delete();

            Log::error('billing.refund_request.ticket_creation_failed', [
                'refund_request_id' => $request->getKey(),
                'user_id' => $user->getKey(),
                'exception' => $exception::class,
            ]);

            throw $exception;
        }

        $request->forceFill(['support_ticket_id' => $ticket->getKey()])->save();

        return $request->fresh(['payment.provider', 'supportTicket']) ?? $request;
    }

    public function approve(User $reviewer, RefundRequest $request, string $reviewReason): RefundRequest
    {
        // The approval reason is carried onto the refund transaction, where RefundService
        // caps it. Refusing here keeps a longer one from committing `approved` and then
        // throwing in processApproved(), which leaves a request no action can reach.
        $reviewReason = $this->normalizeReviewReason($reviewReason, RefundService::REASON_MAX_LENGTH);

        $approved = DB::transaction(function () use ($reviewer, $request, $reviewReason): RefundRequest {
            User::query()->whereKey($request->user_id)->lockForUpdate()->first();

            $locked = RefundRequest::query()
                ->with(['payment.provider'])
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $payment = $locked->payment;
            if (! $payment instanceof Payment) {
                $this->refuse(RefundEligibility::CODE_NOT_PAID);
            }

            Gate::forUser($reviewer)->authorize('refund', $payment);
            $this->assertCanAnswerInTicket($reviewer);
            $this->assertEligibleForApproval($payment, $locked->status === RefundRequest::STATUS_APPROVED ? $locked : null);

            // A second request can be opened between intake and this review, and a Paynet
            // payment stays `Paid` until the hand transfer, so the lifetime marker alone
            // would not see it. Both account rules are re-read inside this lock.
            if (RefundRules::hasOpenRequest((int) $locked->user_id, (int) $locked->getKey(), locked: true)) {
                $this->refuse(RefundEligibility::CODE_ALREADY_REQUESTED);
            }

            if ($locked->status === RefundRequest::STATUS_APPROVED) {
                return $locked->fresh(['payment.provider']) ?? $locked;
            }

            if ($locked->status !== RefundRequest::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'refund_request' => __('admin.payments.errors.refund_request_not_pending'),
                ]);
            }

            $now = now();
            $locked->forceFill([
                'status' => RefundRequest::STATUS_APPROVED,
                'review_reason' => $reviewReason,
                'reviewed_by_id' => $reviewer->getKey(),
                'reviewed_at' => $now,
                'approved_at' => $now,
            ])->save();

            $this->recordDecisionAudit(
                $reviewer,
                $locked,
                $payment,
                RefundRequest::STATUS_APPROVED,
                RefundRequest::STATUS_PENDING,
            );

            return $locked->fresh(['payment.provider']) ?? $locked;
        });

        return $this->processApproved($reviewer, $approved);
    }

    public function reject(User $reviewer, RefundRequest $request, string $reviewReason): RefundRequest
    {
        $reviewReason = $this->normalizeReviewReason($reviewReason);

        [$rejected, $transitioned] = DB::transaction(function () use ($reviewer, $request, $reviewReason): array {
            $locked = RefundRequest::query()
                ->with(['payment.provider'])
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $payment = $locked->payment;
            if (! $payment instanceof Payment) {
                $this->refuse(RefundEligibility::CODE_NOT_PAID);
            }

            Gate::forUser($reviewer)->authorize('refund', $payment);
            $this->assertCanAnswerInTicket($reviewer);

            if ($locked->status === RefundRequest::STATUS_REJECTED) {
                return [$locked, false];
            }

            if (! $locked->isRejectable()) {
                throw ValidationException::withMessages([
                    'refund_request' => __('admin.payments.errors.refund_request_not_pending'),
                ]);
            }

            $previousStatus = (string) $locked->status;
            $now = now();
            $locked->forceFill([
                'status' => RefundRequest::STATUS_REJECTED,
                'review_reason' => $reviewReason,
                'reviewed_by_id' => $reviewer->getKey(),
                'reviewed_at' => $now,
                'rejected_at' => $now,
            ])->save();

            $this->recordDecisionAudit($reviewer, $locked, $payment, RefundRequest::STATUS_REJECTED, $previousStatus);

            return [$locked->fresh(['payment.provider']) ?? $locked, true];
        });

        if ($transitioned) {
            $this->announceDecision($rejected, RefundRequest::STATUS_REJECTED, $reviewer);
        }

        return $rejected;
    }

    public function processApproved(User $reviewer, RefundRequest $request): RefundRequest
    {
        $request->loadMissing(['payment.provider', 'refundTransaction']);
        $payment = $request->payment;

        if (! $payment instanceof Payment || $request->status !== RefundRequest::STATUS_APPROVED) {
            $this->refuse(RefundEligibility::CODE_NOT_PAID);
        }

        Gate::forUser($reviewer)->authorize('refund', $payment);
        $this->assertCanAnswerInTicket($reviewer);
        $this->assertEligibleForApproval($payment, $request);

        if (! $request->refundTransaction instanceof PaymentTransaction) {
            $request = $this->bindRefund($request, $payment);

            // Announced once the refund exists, on whichever path binds it first: telling the
            // payer before bindRefund() can still refuse promises a settlement no action reaches.
            $this->announceDecision($request, RefundRequest::STATUS_APPROVED, $reviewer);
        }

        $refund = $request->refundTransaction;

        if ($refund instanceof PaymentTransaction && $refund->status === RefundGatewayResult::PENDING_MANUAL_REVIEW) {
            $this->assertFullAmount($payment, $refund);
            $this->sendHeldRefund($refund);
        }

        return $request->fresh(['payment.provider', 'refundTransaction']) ?? $request;
    }

    private function sendHeldRefund(PaymentTransaction $refund): void
    {
        $refund->refresh();
        $answered = data_get($refund->payload, 'gateway') !== null
            && data_get($refund->payload, 'stale_processing') === null;

        if ($answered && ! RefundService::isAbandonable($refund)) {
            return;
        }

        $this->refunds->retryPending($refund);
    }

    public function abandonHeldRefund(User $actor, PaymentTransaction $refund, string $reason): PaymentTransaction
    {
        if (RefundRequest::query()
            ->where('refund_transaction_id', $refund->getKey())
            ->whereIn('status', [RefundRequest::STATUS_PENDING, RefundRequest::STATUS_APPROVED])
            ->exists()) {
            $refund->loadMissing('payment');

            if ($refund->payment instanceof Payment) {
                Gate::forUser($actor)->authorize('refund', $refund->payment);
            }

            $this->assertCanAnswerInTicket($actor);
        }

        ['refund' => $abandoned, 'request' => $declined] = $this->refunds->abandonHeld($actor, $refund, $reason);

        if ($declined instanceof RefundRequest) {
            $this->announceDecision($declined, RefundRequest::STATUS_REJECTED, $actor);
        }

        return $abandoned;
    }

    /**
     * A rejection can commit between approve() and this call. The row is locked and
     * re-read here, so a refund can never
     * be bound to a request that is no longer approved: such a binding reserves the whole
     * amount behind a settlement no action can reach, leaving the payment unrefundable.
     */
    private function bindRefund(RefundRequest $request, Payment $payment): RefundRequest
    {
        return DB::transaction(function () use ($request, $payment): RefundRequest {
            // RefundService takes the account row first; the request row may not precede it.
            User::query()->whereKey($payment->user_id)->lockForUpdate()->first();

            $locked = RefundRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== RefundRequest::STATUS_APPROVED || $locked->refund_transaction_id !== null) {
                throw ValidationException::withMessages([
                    'refund_request' => __('admin.payments.errors.refund_request_not_pending'),
                ]);
            }

            $refund = $this->adoptOrphanedRefund($locked, $payment);

            if (! $refund instanceof PaymentTransaction) {
                $refund = $this->reserveRefund($locked, $payment);
            } elseif (data_get($refund->payload, 'stale_processing') !== null) {
                throw ValidationException::withMessages([
                    'refund' => __('admin.payments.errors.refund_not_pending_review'),
                ]);
            }

            $locked->forceFill(['refund_transaction_id' => $refund->getKey()])->save();

            return $locked->fresh(['payment.provider', 'refundTransaction']) ?? $locked;
        });
    }

    private function reserveRefund(RefundRequest $request, Payment $payment): PaymentTransaction
    {
        $lockedPayment = Payment::query()
            ->with(['provider', 'intent'])
            ->whereKey($payment->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        $this->assertEligibleForApproval($lockedPayment, $request, locked: true);

        $reservedMinor = (int) PaymentTransaction::query()
            ->where('payment_id', $lockedPayment->getKey())
            ->where('type', 'refund')
            ->whereIn('status', [RefundGatewayResult::PROCESSING, RefundGatewayResult::PENDING_MANUAL_REVIEW, RefundGatewayResult::REFUNDED])
            ->lockForUpdate()
            ->get(['id', 'amount_minor'])
            ->sum('amount_minor');
        $remainingMinor = (int) $lockedPayment->amount_minor - $reservedMinor;

        if ($remainingMinor <= 0) {
            throw ValidationException::withMessages([
                'refund' => __('admin.payments.errors.already_refunded'),
            ]);
        }

        $reference = $this->refundReference($request);

        // Owner rule: a support refund always returns the whole payment, so the reserved
        // amount is the full remainder. The reason travels into the audit log, so it carries
        // this reference and never the encrypted review reason itself.
        return PaymentTransaction::query()->create([
            'payment_id' => $lockedPayment->getKey(),
            'provider_id' => $lockedPayment->provider_id,
            'external_id' => null,
            'type' => 'refund',
            'idempotency_key' => $reference,
            'status' => RefundGatewayResult::PENDING_MANUAL_REVIEW,
            'amount_minor' => $remainingMinor,
            'payload' => ['reason' => $reference],
        ]);
    }

    /**
     * The single implementation of the intake rules. `submit()` supplies locked reads
     * and `eligibility()` supplies eager-loaded ones, so neither can drift.
     *
     * @param  Closure(): bool  $allowanceIsSpent
     * @param  Closure(): bool  $hasOpenRequest
     * @param  Closure(): bool  $carriedIntoUpgrade
     */
    private function evaluate(
        int $userId,
        Payment $payment,
        ?RefundRequest $existingRequest,
        Closure $allowanceIsSpent,
        Closure $hasOpenRequest,
        Closure $carriedIntoUpgrade,
    ): RefundEligibility {
        $paidAt = $payment->paid_at;
        // The published policy counts calendar days and includes the seventh, so the window
        // closes at the end of that day in Tashkent. Same-clock-time arithmetic would cut a
        // morning payer's last day short of what the refund policy promises.
        $deadline = $paidAt instanceof Carbon
            ? CarbonImmutable::instance($paidAt)->setTimezone(self::TIMEZONE)->addDays(self::WINDOW_DAYS)->endOfDay()
            : null;

        if ((int) $payment->user_id !== $userId) {
            return RefundEligibility::refuse(RefundEligibility::CODE_NOT_OWNER);
        }

        $paymentRefusal = $this->paymentRefusalCode($payment);
        if ($paymentRefusal !== null) {
            return RefundEligibility::refuse($paymentRefusal, $deadline);
        }

        if (! $paidAt instanceof Carbon || $paidAt->isFuture() || $deadline === null) {
            return RefundEligibility::refuse(RefundEligibility::CODE_PAID_AT_MISSING);
        }

        if (CarbonImmutable::now(self::TIMEZONE)->greaterThan($deadline)) {
            return RefundEligibility::refuse(RefundEligibility::CODE_WINDOW_EXPIRED, $deadline);
        }

        if ($existingRequest instanceof RefundRequest) {
            return RefundEligibility::refuse(RefundEligibility::CODE_ALREADY_REQUESTED, $deadline);
        }

        // Reached only after the status check above, so this payment is Paid and can
        // never be the refunded row the lifetime allowance is counted against.
        if ($allowanceIsSpent()) {
            return RefundEligibility::refuse($this->allowanceRefusalCode($payment), $deadline);
        }

        if ($carriedIntoUpgrade()) {
            return RefundEligibility::refuse(RefundEligibility::CODE_CARRIED_INTO_UPGRADE, $deadline);
        }

        if ($hasOpenRequest()) {
            return RefundEligibility::refuse(RefundEligibility::CODE_ALREADY_REQUESTED, $deadline);
        }

        return RefundEligibility::allow($deadline);
    }

    private function allowanceCacheKey(User $user, Payment $payment): string
    {
        return $user->getKey().':'.$payment->getKey();
    }

    private function refundReference(RefundRequest $request): string
    {
        return 'support-refund-'.$request->public_id;
    }

    private function paymentRefusalCode(Payment $payment): ?string
    {
        if ($payment->status !== PaymentStatus::Paid) {
            return RefundEligibility::CODE_NOT_PAID;
        }

        if ($payment->organization_subscription_id !== null) {
            return RefundEligibility::CODE_ORGANIZATION;
        }

        // The published policy makes eligibility method-agnostic across the personal
        // checkout rails, so the set is read from the one place those rails are named
        // rather than restated here. An absent provider row resolves to '' and is outside
        // the set, so a payment with no rail is refused rather than admitted.
        if (! array_key_exists(strtolower(trim((string) $payment->provider?->code)), CheckoutService::PROVIDERS)) {
            return RefundEligibility::CODE_UNSUPPORTED_METHOD;
        }

        // A fully discounted checkout is confirmed paid at zero. Offering it as refundable
        // would let an approval commit and then fail in RefundService, burning the payer's
        // one lifetime refund on a request no transfer can ever settle.
        if ((int) $payment->amount_minor <= 0) {
            return RefundEligibility::CODE_ZERO_AMOUNT;
        }

        return null;
    }

    private function assertEligibleForApproval(Payment $payment, ?RefundRequest $claim = null, bool $locked = false): void
    {
        $code = $this->paymentRefusalCode($payment);

        if ($code !== null) {
            $this->refuse($code);
        }

        if (RefundRules::carriedIntoUpgrade($payment, $locked)) {
            $this->refuse(RefundEligibility::CODE_CARRIED_INTO_UPGRADE);
        }

        // The allowance can be spent between intake and review. Refusing here keeps the
        // request pending and reviewable; letting it through would commit `approved` and
        // then fail inside RefundService, stranding a request no action can reach.
        if (RefundRules::allowanceIsSpent($payment, $claim)) {
            $this->refuse($this->allowanceRefusalCode($payment));
        }
    }

    /**
     * The two allowances are separate rules with separate limits, so they are refused in
     * separate words: an automatic renewal is capped per rolling year, while a payment
     * the buyer initiated spends the one-per-lifetime allowance. A payment with no
     * renewal marker is buyer-initiated, which is the stricter of the two.
     */
    private function allowanceRefusalCode(Payment $payment): string
    {
        return RefundRules::isAutomaticRenewal($payment)
            ? RefundEligibility::CODE_RENEWAL_ALLOWANCE_SPENT
            : RefundEligibility::CODE_ALLOWANCE_SPENT;
    }

    /**
     * A Paynet refund started before the support path existed sits at
     * pending_manual_review with no request behind it. The retry guard refuses it and
     * a fresh refund cannot be raised either, because the orphan already reserves the
     * whole amount. Binding it to the approved request is the only way those payments
     * ever reach a settlement.
     */
    private function adoptOrphanedRefund(RefundRequest $request, Payment $payment): ?PaymentTransaction
    {
        return DB::transaction(function () use ($request, $payment): ?PaymentTransaction {
            $orphanQuery = PaymentTransaction::query()
                ->where('payment_id', $payment->getKey())
                ->where('type', 'refund')
                ->where('status', RefundGatewayResult::PENDING_MANUAL_REVIEW)
                ->whereNotIn(
                    'id',
                    RefundRequest::query()
                        ->whereNotNull('refund_transaction_id')
                        ->select('refund_transaction_id'),
                )
                ->orderBy('id');
            $orphanQuery->getQuery()->lockForUpdate();
            $orphans = $orphanQuery->get();

            if ($orphans->isEmpty()) {
                return null;
            }

            if ($orphans->count() > 1) {
                throw ValidationException::withMessages([
                    'refund' => __('admin.payments.errors.refund_orphan_ambiguous'),
                ]);
            }

            $orphan = $orphans->first();
            $this->assertFullAmount($payment, $orphan);

            $request->forceFill(['refund_transaction_id' => $orphan->getKey()])->save();

            return $orphan->fresh(['payment.provider']) ?? $orphan;
        });
    }

    private function assertFullAmount(Payment $payment, PaymentTransaction $refund): void
    {
        // A support refund returns everything the platform still holds: the charge less what the
        // provider already refunded on it (SEC-03), never more and never a further fraction.
        $alreadyRefundedMinor = (int) $payment->transactions()
            ->where('type', 'refund')
            ->where('status', RefundGatewayResult::REFUNDED)
            ->whereKeyNot($refund->getKey())
            ->sum('amount_minor');

        if ((int) $refund->amount_minor !== (int) $payment->amount_minor - $alreadyRefundedMinor) {
            throw ValidationException::withMessages([
                'refund' => __('admin.payments.errors.partial_refunds_not_supported'),
            ]);
        }
    }

    private function loadedRefundRequest(Payment $payment): ?RefundRequest
    {
        $relation = $payment->relationLoaded('refundRequest')
            ? $payment->getRelation('refundRequest')
            : $payment->refundRequest()->first();

        return $relation instanceof RefundRequest ? $relation : null;
    }

    private function hasOpenRequest(User $user, bool $locked): bool
    {
        return RefundRules::hasOpenRequest((int) $user->getKey(), locked: $locked);
    }

    private function recordDecisionAudit(
        User $reviewer,
        RefundRequest $request,
        Payment $payment,
        string $decision,
        string $previousStatus,
    ): void {
        $this->audit->record(
            $reviewer,
            $payment->user,
            $decision === RefundRequest::STATUS_APPROVED
                ? 'payment.refund_request_approved'
                : 'payment.refund_request_rejected',
            __($decision === RefundRequest::STATUS_APPROVED
                ? 'admin.audit.summaries.refund_request_approved'
                : 'admin.audit.summaries.refund_request_rejected'),
            before: ['refund_request_status' => $previousStatus],
            after: [
                'refund_request_status' => $decision,
                'refund_request_id' => $request->public_id,
                'payment_id' => $payment->displayReference(),
            ],
            context: [
                'support_ticket_id' => $request->support_ticket_id,
                'provider' => $payment->provider?->code,
            ],
        );
    }

    private function announceDecision(RefundRequest $request, string $decision, User $reviewer): void
    {
        $request->loadMissing(['user', 'payment.provider', 'supportTicket']);
        $owner = $request->user;

        if (! $owner instanceof User) {
            return;
        }

        $locale = $owner->preferredLocale();
        $reference = $request->payment?->displayReference() ?? '';
        $reviewReason = trim((string) $request->review_reason);
        $ticketPublicId = $request->supportTicket?->public_id;

        // The published refund policy answers an approval per rail: the international
        // card rail is returned to the card and asks for no bank details, so the
        // transfer-details message there would collect data that refund never needs.
        $payment = $request->payment;
        $approvedKey = $payment instanceof Payment && RefundRules::returnsToOriginalCard($payment)
            ? 'billing.refund_request.notifications.approved_message_card'
            : 'billing.refund_request.notifications.approved_message';

        $body = $decision === RefundRequest::STATUS_APPROVED
            ? __($approvedKey, ['payment' => $reference], $locale)
            : __('billing.refund_request.notifications.rejected_message', [
                'payment' => $reference,
                'reason' => $reviewReason,
            ], $locale);

        $notification = Notification::query()->create([
            'sender_type' => Notification::SENDER_TYPE_SYSTEM,
            'type' => $decision === RefundRequest::STATUS_APPROVED ? 'success' : 'warning',
            'title' => __($decision === RefundRequest::STATUS_APPROVED
                ? 'billing.refund_request.notifications.approved_title'
                : 'billing.refund_request.notifications.rejected_title', [], $locale),
            'message' => (string) $body,
            'params' => [
                'payment_id' => $reference,
                'refund_request_id' => $request->public_id,
            ],
            'link' => Localization::appAbsoluteUrl(Localization::path(
                $ticketPublicId === null ? '/support' : '/support/'.$ticketPublicId,
                $locale,
            )),
            'created_at' => now(),
        ]);

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $owner->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postDecisionToTicket($request, $reviewer, (string) $body);
    }

    /**
     * The published refund policy promises the decision is answered inside the linked
     * ticket, so a reviewer who cannot post there is refused before the decision commits
     * rather than after, when the reply would be silently skipped.
     */
    private function assertCanAnswerInTicket(User $reviewer): void
    {
        if (! $reviewer->hasAdminPermission((string) config('admin.permissions.support_reply'))) {
            throw ValidationException::withMessages([
                'refund_request' => __('admin.refund_requests.errors.support_reply_required'),
            ]);
        }
    }

    private function postDecisionToTicket(RefundRequest $request, User $reviewer, string $body): void
    {
        $ticket = $request->supportTicket;

        if (! $ticket instanceof SupportTicket) {
            Log::warning('billing.refund_request.ticket_notice_skipped', [
                'refund_request_id' => $request->getKey(),
                'reviewer_id' => $reviewer->getKey(),
            ]);

            return;
        }

        // The decision has already committed and the payer already holds the in-app
        // notice carrying the same text, so a ticket failure is recorded rather than
        // raised over a decision the operator cannot repeat.
        try {
            $this->tickets->reply($reviewer, $ticket, ['message' => $body], asStaff: true);
        } catch (Throwable $exception) {
            Log::error('billing.refund_request.ticket_notice_failed', [
                'refund_request_id' => $request->getKey(),
                'support_ticket_id' => $ticket->getKey(),
                'reviewer_id' => $reviewer->getKey(),
                'exception' => $exception::class,
            ]);
        }
    }

    private function normalizeReason(string $reason): string
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages([
                'reason' => __('validation.between.string', [
                    'attribute' => 'reason',
                    'min' => 3,
                    'max' => 2000,
                ]),
            ]);
        }

        return $reason;
    }

    private function normalizeReviewReason(string $reason, int $max = 2000): string
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > $max) {
            throw ValidationException::withMessages([
                'review_reason' => __('validation.between.string', [
                    'attribute' => 'review reason',
                    'min' => 3,
                    'max' => $max,
                ]),
            ]);
        }

        return $reason;
    }

    private function refuse(string $code): never
    {
        throw ValidationException::withMessages([
            'refund' => __('billing.refund_request.errors.'.$code),
        ]);
    }
}
