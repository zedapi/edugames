<?php

namespace App\Services\Billing;

use App\Enums\PaymentStatus;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Billing\Providers\LemonSqueezyClient;
use App\Services\Billing\Providers\LemonSqueezyPaymentProvider;
use App\Services\Billing\Refunds\ClickRefundGateway;
use App\Services\Billing\Refunds\LemonSqueezyRefundGateway;
use App\Services\Billing\Refunds\PaynetRefundGateway;
use App\Services\Billing\Refunds\RefundGatewayContract;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Organizations\OrganizationLicenceService;
use App\Support\AdminSupport;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Normalizer;
use Throwable;

class RefundService
{
    public const REASON_MAX_LENGTH = 500;

    public const ABANDON_REASON_MIN_LENGTH = 3;

    /**
     * Marks a refund row this platform only observed. A row without it was recorded on
     * some other channel, so provider reconciliation may not read it as already settled.
     */
    public const REFUND_ORIGIN_PROVIDER_WEBHOOK = 'provider_webhook';

    private const CARD_GROUP_MAX_DIGITS = 6;

    private const HOLD_REASONS_BEFORE_PROVIDER_CALL = [
        'provider_contract_uncertified',
        'provider_config_missing',
        'provider_not_supported',
        'provider_order_id_unresolved',
        'refund_amount_invalid',
        'payment_missing',
    ];

    public function __construct(
        private readonly AdminAuditLogService $audit,
        private readonly ClickRefundGateway $click,
        private readonly PaynetRefundGateway $paynet,
        private readonly LemonSqueezyRefundGateway $lemonSqueezy,
        private readonly LemonSqueezyClient $lemonSqueezyClient,
        private readonly OrganizationLicenceService $licences,
        private readonly PaymentEventRecorder $events,
        private readonly FreeSubscriptionService $freeSubscriptions,
    ) {}

    public function refund(
        Payment $payment,
        string $reason,
        int|float|string|null $amount = null,
        ?string $idempotencyKey = null,
        ?RefundRequest $supportRequest = null,
    ): PaymentTransaction {
        Gate::authorize('refund', $payment);
        $this->assertPaynetSupportApproval($payment, $supportRequest);
        $reason = $this->normalizeReason($reason);

        [$refund, $created] = $this->prepareRefund($payment, $reason, $amount, $idempotencyKey, $supportRequest);

        if (! $created) {
            return $refund;
        }

        return $this->process($refund);
    }

    /**
     * A refund stuck in `processing` means the process died between the (possibly
     * successful) provider call and the local finalize — an irreversible external
     * effect without a committed local outcome. Surface each such record as an
     * observable alert and move it to pending_manual_review. Automatic economic
     * retry stays blocked until provider-side status verification exists.
     */
    public function reconcileStaleProcessing(int $olderThanMinutes = 30): int
    {
        $threshold = now()->subMinutes(max(1, $olderThanMinutes));
        $reconciled = 0;

        $staleIds = PaymentTransaction::query()
            ->where('type', 'refund')
            ->where('status', RefundGatewayResult::PROCESSING)
            ->where('updated_at', '<', $threshold)
            ->orderBy('id')
            ->pluck('id');

        foreach ($staleIds as $id) {
            $moved = DB::transaction(function () use ($id, $threshold): ?PaymentTransaction {
                $refundQuery = PaymentTransaction::query()
                    ->with(['payment.user', 'payment.provider'])
                    ->whereKey($id)
                    ->where('type', 'refund');
                $refundQuery->getQuery()->lockForUpdate();
                $locked = $refundQuery->first();

                if (! $locked || $locked->status !== RefundGatewayResult::PROCESSING || $locked->updated_at >= $threshold) {
                    return null;
                }

                $locked->forceFill([
                    'status' => RefundGatewayResult::PENDING_MANUAL_REVIEW,
                    'payload' => array_merge($locked->payload ?: [], [
                        'stale_processing' => [
                            'detected_at' => now()->toIso8601String(),
                            'processing_since' => $locked->updated_at?->toIso8601String(),
                        ],
                    ]),
                ])->save();

                return $locked;
            });

            if (! $moved instanceof PaymentTransaction) {
                continue;
            }

            Log::error('billing.refund.stale_processing_detected', [
                'refund_transaction_id' => $moved->getKey(),
                'payment_id' => $moved->payment_id,
                'amount_minor' => (int) $moved->amount_minor,
                'idempotency_key_hash' => hash('sha256', (string) $moved->idempotency_key),
                'stale_minutes' => $olderThanMinutes,
            ]);
            $this->events->record(
                PaymentEvent::REFUND_STALE_PROCESSING,
                PaymentEvent::SEVERITY_ERROR,
                payment: $moved->payment,
                amountMinor: (int) $moved->amount_minor,
                externalId: $moved->external_id,
                context: [
                    'refund_transaction_id' => $moved->getKey(),
                    'stale_minutes' => $olderThanMinutes,
                ],
            );
            $this->recordPendingAudit(null, $moved->payment, $moved, RefundGatewayResult::pending('stale_processing'));
            $this->notifyRefundReviewers($moved);
            $reconciled++;
        }

        return $reconciled;
    }

    public function retryPending(PaymentTransaction $refund): PaymentTransaction
    {
        $refund->loadMissing('payment');
        if (! $refund->payment instanceof Payment) {
            throw ValidationException::withMessages(['refund' => __('admin.payments.errors.not_refundable')]);
        }

        $payment = $refund->payment;
        Gate::authorize('refund', $payment);
        $this->assertPaynetRetryApproval($refund);

        $locked = DB::transaction(function () use ($refund, $payment): PaymentTransaction {
            $this->lockAccount($payment);

            $refundQuery = PaymentTransaction::query()
                ->whereKey($refund->getKey())
                ->where('type', 'refund');
            $refundQuery->getQuery()->lockForUpdate();
            $locked = $refundQuery->firstOrFail();

            if ($locked->status !== RefundGatewayResult::PENDING_MANUAL_REVIEW) {
                throw ValidationException::withMessages([
                    'refund' => __('admin.payments.errors.refund_not_pending_review'),
                ]);
            }

            // Outcome is unknown after a processing crash. Retrying an economic
            // operation is unsafe until the provider status has been verified.
            if (data_get($locked->payload, 'stale_processing') !== null) {
                throw ValidationException::withMessages([
                    'refund' => __('admin.payments.errors.refund_not_pending_review'),
                ]);
            }

            $this->assertAccountAllowsSettlement($payment, $locked);

            $locked->forceFill(['status' => RefundGatewayResult::PROCESSING])->save();

            return $locked;
        });

        return $this->process($locked);
    }

    public function confirmStaleSettlement(User $actor, PaymentTransaction $refund, string $providerRefundId): PaymentTransaction
    {
        $refund->loadMissing(['payment.provider']);
        $payment = $refund->payment;

        if (! $payment instanceof Payment || $refund->type !== 'refund') {
            throw ValidationException::withMessages(['refund' => __('admin.payments.errors.not_refundable')]);
        }

        Gate::forUser($actor)->authorize('refund', $payment);

        $providerRefundId = $this->normalizeManualReference($providerRefundId, 'provider_refund_id');

        $this->assertPaynetRetryApproval($refund);

        $claimed = DB::transaction(function () use ($actor, $refund, $payment): PaymentTransaction {
            $this->lockAccount($payment);

            $refundQuery = PaymentTransaction::query()
                ->whereKey($refund->getKey())
                ->where('type', 'refund');
            $refundQuery->getQuery()->lockForUpdate();
            $locked = $refundQuery->firstOrFail();

            if (! self::awaitsProviderConfirmation($locked)) {
                throw ValidationException::withMessages([
                    'refund' => __('admin.payments.errors.refund_not_pending_review'),
                ]);
            }

            $locked->forceFill([
                'status' => RefundGatewayResult::PROCESSING,
                'payload' => array_merge($locked->payload ?: [], [
                    'provider_confirmation' => [
                        'claimed_at' => now()->toIso8601String(),
                        'claimed_by' => $actor->getKey(),
                    ],
                ]),
            ])->save();

            return $locked;
        });

        $settled = $this->finalize(
            $claimed,
            RefundGatewayResult::refunded($providerRefundId, [
                'provider_confirmed' => true,
                'confirmed_by' => $actor->getKey(),
            ]),
            $actor,
        );

        if ($settled->status !== RefundGatewayResult::REFUNDED) {
            throw ValidationException::withMessages([
                'refund' => __('admin.payments.errors.refund_manual_settlement_failed'),
            ]);
        }

        $this->audit->record(
            $actor,
            $payment->user,
            'payment.refund_stale_confirmed',
            __('admin.audit.summaries.payment_refund_stale_confirmed'),
            before: ['refund_status' => RefundGatewayResult::PENDING_MANUAL_REVIEW],
            after: [
                'refund_status' => $settled->status,
                'payment_id' => $payment->displayReference(),
                'refund_amount_minor' => $settled->amount_minor,
            ],
            context: [
                'provider_refund_id_sha256' => hash('sha256', $providerRefundId),
                'refund_transaction_id' => $settled->getKey(),
                'provider' => $payment->provider?->code,
            ],
        );

        return $settled;
    }

    /**
     * @return array{refund: PaymentTransaction, request: RefundRequest|null}
     */
    public function abandonHeld(User $actor, PaymentTransaction $refund, string $reason): array
    {
        $refund->loadMissing(['payment.provider']);
        $payment = $refund->payment;

        if (! $payment instanceof Payment || $refund->type !== 'refund') {
            throw ValidationException::withMessages(['refund' => __('admin.payments.errors.not_refundable')]);
        }

        Gate::forUser($actor)->authorize('refund', $payment);
        $reason = $this->normalizeReason($reason);

        if (mb_strlen($reason) < self::ABANDON_REASON_MIN_LENGTH) {
            throw ValidationException::withMessages([
                'reason' => __('validation.min.string', [
                    'attribute' => __('admin.payments.abandon_refund_reason'),
                    'min' => self::ABANDON_REASON_MIN_LENGTH,
                ]),
            ]);
        }

        return DB::transaction(function () use ($actor, $refund, $payment, $reason): array {
            $this->lockAccount($payment);

            $refundQuery = PaymentTransaction::query()
                ->whereKey($refund->getKey())
                ->where('type', 'refund');
            $refundQuery->getQuery()->lockForUpdate();
            $locked = $refundQuery->firstOrFail();

            if (! self::isAbandonable($locked)) {
                throw ValidationException::withMessages([
                    'refund' => __('admin.payments.errors.refund_not_abandonable'),
                ]);
            }

            $now = now();
            $locked->forceFill([
                'status' => RefundGatewayResult::ABANDONED,
                'payload' => array_merge($locked->payload ?: [], [
                    'abandoned' => [
                        'abandoned_at' => $now->toIso8601String(),
                        'abandoned_by' => $actor->getKey(),
                    ],
                ]),
            ])->save();

            $requestQuery = RefundRequest::query()
                ->where('refund_transaction_id', $locked->getKey())
                ->whereIn('status', [RefundRequest::STATUS_PENDING, RefundRequest::STATUS_APPROVED]);
            $requestQuery->getQuery()->lockForUpdate();
            $request = $requestQuery->first();
            $requestBefore = $request?->status;

            if ($request instanceof RefundRequest) {
                $request->forceFill([
                    'status' => RefundRequest::STATUS_REJECTED,
                    'review_reason' => $reason,
                    'reviewed_by_id' => $actor->getKey(),
                    'reviewed_at' => $now,
                    'rejected_at' => $now,
                ])->save();
            }

            $this->audit->record(
                $actor,
                $payment->user,
                'payment.refund_abandoned',
                __('admin.audit.summaries.payment_refund_abandoned'),
                before: [
                    'refund_status' => RefundGatewayResult::PENDING_MANUAL_REVIEW,
                    'refund_request_status' => $requestBefore,
                ],
                after: [
                    'refund_status' => RefundGatewayResult::ABANDONED,
                    'refund_request_status' => $request?->status,
                    'payment_id' => $payment->displayReference(),
                    'refund_amount_minor' => $locked->amount_minor,
                ],
                context: [
                    'reason' => $reason,
                    'refund_transaction_id' => $locked->getKey(),
                    'refund_request_id' => $request?->public_id,
                    'provider' => $payment->provider?->code,
                ],
            );

            return [
                'refund' => $locked->fresh(['payment', 'provider']) ?? $locked,
                'request' => $request?->fresh(['payment.provider', 'supportTicket', 'user']),
            ];
        });
    }

    // Only a hold whose gateway refused before any provider call may close unpaid; a stale or unconfirmed one may have paid.
    public static function isAbandonable(PaymentTransaction $refund): bool
    {
        return $refund->type === 'refund'
            && $refund->status === RefundGatewayResult::PENDING_MANUAL_REVIEW
            && data_get($refund->payload, 'stale_processing') === null
            && data_get($refund->payload, 'manual_claim') === null
            && data_get($refund->payload, 'provider_confirmation') === null
            && data_get($refund->payload, 'provider_reached_at') === null
            && in_array(data_get($refund->payload, 'gateway.review_reason'), self::HOLD_REASONS_BEFORE_PROVIDER_CALL, true);
    }

    // A crashed hand settlement (`manual_claim`) never called a provider and stays with settleManually().
    public static function awaitsProviderConfirmation(PaymentTransaction $refund): bool
    {
        return $refund->type === 'refund'
            && $refund->status === RefundGatewayResult::PENDING_MANUAL_REVIEW
            && data_get($refund->payload, 'stale_processing') !== null
            && data_get($refund->payload, 'manual_claim') === null;
    }

    /**
     * Paynet has no refund API, so an approved support refund is transferred by hand
     * and recorded here. `$reference` is the operator's proof of that transfer.
     */
    public function settleManually(PaymentTransaction $refund, string $reference, ?string $note = null): PaymentTransaction
    {
        $refund->loadMissing(['payment.provider']);
        $payment = $refund->payment;

        if (! $payment instanceof Payment || $refund->type !== 'refund') {
            throw ValidationException::withMessages(['refund' => __('admin.payments.errors.not_refundable')]);
        }

        Gate::authorize('refund', $payment);

        if ($refund->status === RefundGatewayResult::REFUNDED) {
            return $refund;
        }

        $reference = $this->normalizeManualReference($reference, 'reference');
        $note = $note === null ? null : ($this->normalizeManualReference($note, 'note', allowEmpty: true) ?: null);

        $this->assertPaynetRetryApproval($refund);

        $actor = Auth::user();

        $claimed = DB::transaction(function () use ($refund, $payment): ?PaymentTransaction {
            $this->lockAccount($payment);

            $refundQuery = PaymentTransaction::query()
                ->whereKey($refund->getKey())
                ->where('type', 'refund');
            $refundQuery->getQuery()->lockForUpdate();
            $locked = $refundQuery->firstOrFail();

            if ($locked->status === RefundGatewayResult::REFUNDED) {
                return null;
            }

            if ($locked->status !== RefundGatewayResult::PENDING_MANUAL_REVIEW) {
                throw ValidationException::withMessages([
                    'refund' => __('admin.payments.errors.refund_not_pending_review'),
                ]);
            }

            // A row the reconciler moved back carries an unknown provider outcome unless the
            // crash was in this same manual path, which never calls a provider. Recording a
            // hand transfer over a possible provider refund pays the payer twice.
            $payload = $locked->payload ?: [];

            if (data_get($payload, 'stale_processing') !== null && data_get($payload, 'manual_claim') === null) {
                throw ValidationException::withMessages([
                    'refund' => __('admin.payments.errors.refund_not_pending_review'),
                ]);
            }

            $this->assertAccountAllowsSettlement($payment, $locked);

            // The claim is written under the lock the checks were made with, so a second
            // operator finds `processing` and is refused instead of recording the same hand
            // transfer twice over the first operator's proof. The marker tells a later
            // reconciliation that no external call stood behind this claim.
            $locked->forceFill([
                'status' => RefundGatewayResult::PROCESSING,
                'payload' => array_merge($payload, [
                    'manual_claim' => [
                        'claimed_at' => now()->toIso8601String(),
                        'claimed_by' => Auth::id(),
                    ],
                ]),
            ])->save();

            return $locked;
        });

        if (! $claimed instanceof PaymentTransaction) {
            return $refund->fresh(['payment', 'provider']) ?? $refund;
        }

        $settled = $this->finalize(
            $claimed,
            RefundGatewayResult::refunded(
                mb_substr('manual-'.$claimed->getKey().'-'.$reference, 0, 255),
                array_filter([
                    'manual' => true,
                    'reference' => $reference,
                    'settled_by' => $actor?->getKey(),
                    'note' => $note,
                ], fn ($value): bool => $value !== null),
            ),
        );

        if ($settled->status !== RefundGatewayResult::REFUNDED) {
            throw ValidationException::withMessages([
                'refund' => __('admin.payments.errors.refund_manual_settlement_failed'),
            ]);
        }

        $this->audit->record(
            $actor instanceof User ? $actor : null,
            $payment->user,
            'payment.refund_settled_manually',
            __('admin.audit.summaries.payment_refund_settled_manually'),
            before: ['refund_status' => RefundGatewayResult::PENDING_MANUAL_REVIEW],
            after: [
                'refund_status' => $settled->status,
                'payment_id' => $payment->displayReference(),
                'refund_amount_minor' => $settled->amount_minor,
            ],
            context: [
                'reference_sha256' => hash('sha256', $reference),
                'refund_transaction_id' => $settled->getKey(),
                'note' => $note,
                'provider' => $payment->provider?->code,
            ],
        );

        return $settled;
    }

    /**
     * A refund the provider performed on its own side, observed through its webhook.
     * The money is already back with the payer, so this records the movement and never
     * decides it: no allowance is consulted and no gateway is called.
     *
     * A refund this platform had already opened — a row `processing` at the gateway or
     * held at `pending_manual_review` for the operator to issue in the provider dashboard —
     * comes back as this same event. When the echo carries that row's amount the row is
     * settled in place with the side effects its own settlement would have had, so the
     * money is recorded once and the later gateway answer or hand settlement finds it
     * terminal. A refund with no such row is inserted as the provider's own act and takes
     * the same terminal writer once it covers the charge: the owner ruled that a dashboard
     * refund of the whole charge ends the access it bought (O-62), while a partial one
     * moves money only. Which charges forfeit their subscription is still
     * `RefundRules::refundEndsSubscription()`, so one refunded renewal cycle leaves the
     * subscription running exactly as the published refund policy says (ARCH-39).
     *
     * Idempotent on `$idempotencyKey`: the provider retries the same event.
     *
     * `$reportedCumulativeMinor` is the provider's running refund total for this payment,
     * never one event's movement: the delta is derived below from the locked snapshot, so
     * two deliveries cannot both measure against a total neither has written yet.
     */
    public function recordProviderInitiatedRefund(
        Payment $payment,
        int $reportedCumulativeMinor,
        string $externalId,
        string $reason,
        string $idempotencyKey,
    ): ?PaymentTransaction {
        $reason = mb_substr(trim($reason) !== '' ? trim($reason) : 'Provider-initiated refund', 0, self::REASON_MAX_LENGTH);
        $key = mb_substr(trim($idempotencyKey), 0, 191);

        if ($reportedCumulativeMinor <= 0 || $key === '') {
            Log::warning('billing.refund.provider_event_unusable', [
                'payment_id' => $payment->getKey(),
                'amount_minor' => $reportedCumulativeMinor,
            ]);

            return null;
        }

        $cancelAtProvider = null;

        $recorded = DB::transaction(function () use ($payment, $reportedCumulativeMinor, $externalId, $reason, $key, &$cancelAtProvider): ?PaymentTransaction {
            $this->lockAccount($payment);
            $paymentQuery = Payment::query()
                ->with(['provider', 'user', 'plan', 'intent'])
                ->whereKey($payment->getKey());
            $paymentQuery->getQuery()->lockForUpdate();
            $lockedPayment = $paymentQuery->first();

            if (! $lockedPayment instanceof Payment) {
                return null;
            }

            $refundQuery = PaymentTransaction::query()
                ->where('payment_id', $lockedPayment->getKey())
                ->where('type', 'refund');
            $refundQuery->getQuery()->lockForUpdate();
            $refundRows = $refundQuery->get();
            $existing = $refundRows->first(fn (PaymentTransaction $row): bool => $row->idempotency_key === $key
                || data_get($row->payload, 'provider_settlement.idempotency_key') === $key);

            if ($existing instanceof PaymentTransaction) {
                return null;
            }

            $refunded = $refundRows->where('status', RefundGatewayResult::REFUNDED);
            $settledMinor = (int) $refunded->sum(fn (PaymentTransaction $row): int => (int) $row->amount_minor);

            // The provider's running total holds only what the provider refunded itself, so
            // a settlement recorded on another channel must not cancel out a real event.
            $providerSettledMinor = (int) $refunded
                ->filter(fn (PaymentTransaction $row): bool => data_get($row->payload, 'origin') === self::REFUND_ORIGIN_PROVIDER_WEBHOOK)
                ->sum(fn (PaymentTransaction $row): int => (int) $row->amount_minor);

            $requestedMinor = $reportedCumulativeMinor - $providerSettledMinor;
            $remainingMinor = max(0, (int) $lockedPayment->amount_minor - $settledMinor);

            // Both sums count only `refunded` rows: a local refund still `processing` or held
            // at `pending_manual_review` is settled in place below when this event carries
            // its amount, and claims nothing here otherwise.
            if ($requestedMinor <= 0 || $remainingMinor <= 0) {
                Log::info('billing.refund.provider_event_already_settled', [
                    'payment_id' => $lockedPayment->getKey(),
                    'provider' => $lockedPayment->provider?->code,
                    'reported_cumulative_minor' => $reportedCumulativeMinor,
                    'provider_settled_minor' => $providerSettledMinor,
                ]);

                return null;
            }

            $recordedMinor = min($requestedMinor, $remainingMinor);

            // Last line of defence: the clamp records less than the provider reported, so
            // the difference is money the provider claims to have moved and this ledger
            // cannot account for.
            if ($recordedMinor < $requestedMinor) {
                Log::error('billing.refund.provider_amount_truncated', [
                    'payment_id' => $lockedPayment->getKey(),
                    'provider' => $lockedPayment->provider?->code,
                    'requested_minor' => $requestedMinor,
                    'recorded_minor' => $recordedMinor,
                ]);
                $this->events->record(
                    PaymentEvent::REFUND_PROVIDER_AMOUNT_TRUNCATED,
                    PaymentEvent::SEVERITY_ERROR,
                    payment: $lockedPayment,
                    amountMinor: $requestedMinor,
                    externalId: $externalId,
                    context: ['recorded_minor' => $recordedMinor],
                );
            }

            // The row this platform opened for the same movement, if any: settling it is what
            // keeps the later gateway answer or hand settlement from recording the money twice.
            // A partial event against a full local row is never matched — recording the row
            // would claim more than the provider moved — so it is inserted as today and reported.
            $open = $refundRows
                ->whereIn('status', [RefundGatewayResult::PROCESSING, RefundGatewayResult::PENDING_MANUAL_REVIEW])
                ->sortBy('id');
            $settling = $open->first(fn (PaymentTransaction $row): bool => (int) $row->amount_minor === $recordedMinor);

            if ($settling instanceof PaymentTransaction) {
                return $this->settleLockedRefund(
                    null,
                    $settling,
                    $lockedPayment,
                    $externalId !== '' ? $externalId : $settling->external_id,
                    array_merge($settling->payload ?: [], [
                        'origin' => self::REFUND_ORIGIN_PROVIDER_WEBHOOK,
                        'provider_settlement' => [
                            'external_id' => $externalId,
                            'idempotency_key' => $key,
                            'reason' => $reason,
                            'settled_at' => now()->toIso8601String(),
                        ],
                    ]),
                    ['origin' => self::REFUND_ORIGIN_PROVIDER_WEBHOOK, 'provider_idempotency_key' => $key],
                    $cancelAtProvider,
                );
            }

            if ($open->isNotEmpty()) {
                Log::error('billing.refund.settlement_window_mismatch', [
                    'payment_id' => $lockedPayment->getKey(),
                    'provider' => $lockedPayment->provider?->code,
                    'recorded_minor' => $recordedMinor,
                    'open_refund_transaction_ids' => $open->pluck('id')->all(),
                    'open_minor' => (int) $open->sum(fn (PaymentTransaction $row): int => (int) $row->amount_minor),
                ]);
            }

            $refund = PaymentTransaction::query()->create([
                'payment_id' => $lockedPayment->getKey(),
                'provider_id' => $lockedPayment->provider_id,
                'external_id' => $externalId !== '' ? $externalId : null,
                'type' => 'refund',
                'idempotency_key' => $key,
                'status' => RefundGatewayResult::REFUNDED,
                'amount_minor' => $recordedMinor,
                'payload' => ['reason' => $reason, 'origin' => self::REFUND_ORIGIN_PROVIDER_WEBHOOK],
            ]);

            $beforePaymentStatus = $lockedPayment->status->value;
            $covered = ($settledMinor + $recordedMinor) >= (int) $lockedPayment->amount_minor;

            if ($covered && $lockedPayment->status !== PaymentStatus::Refunded) {
                return $this->settleLockedRefund(
                    null,
                    $refund,
                    $lockedPayment,
                    $refund->external_id,
                    $refund->payload ?: [],
                    ['origin' => self::REFUND_ORIGIN_PROVIDER_WEBHOOK],
                    $cancelAtProvider,
                );
            }

            if (! $covered) {
                // A part-refunded charge stays `Paid`: claiming the whole payment back would
                // overstate what the provider returned and free seats nobody paid back for.
                Log::warning('billing.refund.provider_partial_recorded', [
                    'payment_id' => $lockedPayment->getKey(),
                    'provider' => $lockedPayment->provider?->code,
                    'settled_minor' => $settledMinor,
                ]);
            }

            $this->audit->record(
                null,
                $lockedPayment->user,
                'payment.refunded',
                __('admin.audit.summaries.payment_refunded'),
                before: [
                    'payment_id' => $lockedPayment->displayReference(),
                    'payment_status' => $beforePaymentStatus,
                ],
                after: [
                    'payment_id' => $lockedPayment->displayReference(),
                    'payment_status' => $lockedPayment->status->value,
                    'refund_amount_minor' => $recordedMinor,
                    'refund_type' => $covered ? 'full' : 'partial',
                    'refund_transaction_id' => $refund->external_id,
                ],
                context: [
                    'reason' => $reason,
                    'idempotency_key' => $key,
                    'origin' => self::REFUND_ORIGIN_PROVIDER_WEBHOOK,
                    'provider' => $lockedPayment->provider?->code,
                ],
            );

            $this->syncCommittedWithdrawalReviewFlags();

            return $refund;
        });

        $this->cancelProviderSubscription($cancelAtProvider);
        $this->restoreFreeGrant($payment->user);

        return $recorded;
    }

    /**
     * The account-wide rules are read again where the money actually moves: a Paynet
     * payment stays `Paid` until the hand transfer, so the verdict taken at intake and
     * at approval can be stale by the time an operator records the settlement.
     *
     * On the Paynet path the open-request check below is defence in depth —
     * `refund_requests.open_user_id` already refuses a second open request per account.
     * It is not dead on the other providers, whose settlements carry no linked request.
     */
    private function assertAccountAllowsSettlement(Payment $payment, PaymentTransaction $refund): void
    {
        if (RefundRules::allowanceIsSpent($payment, $refund)) {
            throw ValidationException::withMessages([
                'refund' => __('admin.payments.errors.refund_allowance_spent'),
            ]);
        }

        $reviewedRequestId = RefundRequest::query()
            ->where('refund_transaction_id', $refund->getKey())
            ->value('id');

        if (RefundRules::hasEarlierOpenRequest(
            $payment,
            $reviewedRequestId === null ? null : (int) $reviewedRequestId,
        )) {
            throw ValidationException::withMessages([
                'refund' => __('billing.refund_request.errors.already_requested'),
            ]);
        }
    }

    private function normalizeManualReference(string $value, string $field, bool $allowEmpty = false): string
    {
        $normalized = trim($value);
        $messages = $field === 'provider_refund_id' ? 'provider_refund_id' : 'refund_manual_reference';

        if ($normalized === '') {
            if ($allowEmpty) {
                return '';
            }

            throw ValidationException::withMessages([
                $field => __('admin.payments.errors.'.$messages.'_required'),
            ]);
        }

        if ($this->rejectsManualReference($normalized)) {
            throw ValidationException::withMessages([
                $field => __('admin.payments.errors.'.$messages.'_invalid'),
            ]);
        }

        return $normalized;
    }

    public function rejectsManualReference(string $value): bool
    {
        $normalized = trim($value);

        return mb_strlen($normalized) > 191 || $this->looksLikeCardNumber($normalized);
    }

    /**
     * Only runs of whole digit groups are weighed: a window inside one group would refuse
     * most genuine long bank references, which operators then mangle to get past the field.
     * A group longer than six digits is weighed alone, since card grouping never exceeds six.
     */
    private function looksLikeCardNumber(string $value): bool
    {
        $folded = class_exists(Normalizer::class)
            ? Normalizer::normalize($value, Normalizer::FORM_KC)
            : mb_convert_kana($value, 'n');
        $segments = is_string($folded) ? preg_split('/\p{L}+/u', $folded) : false;

        if ($segments === false) {
            return true;
        }

        foreach ($segments as $segment) {
            preg_match_all('/[0-9]+/', $segment, $matches);
            $groups = $matches[0];

            foreach (array_keys($groups) as $start) {
                $digits = '';

                foreach (array_slice($groups, $start) as $group) {
                    $joinable = strlen($group) <= self::CARD_GROUP_MAX_DIGITS;

                    if (! $joinable && $digits !== '') {
                        break;
                    }

                    $digits .= $group;
                    $length = strlen($digits);

                    if ($length > 19) {
                        break;
                    }

                    if ($length >= 13 && $this->passesLuhn($digits)) {
                        return true;
                    }

                    if (! $joinable) {
                        break;
                    }
                }
            }
        }

        return false;
    }

    private function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $double = false;

        for ($index = strlen($digits) - 1; $index >= 0; $index--) {
            $digit = (int) $digits[$index];

            if ($double) {
                $digit *= 2;

                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }

    private function assertPaynetSupportApproval(Payment $payment, ?RefundRequest $request): void
    {
        if (strtolower(trim((string) $payment->provider?->code)) !== 'paynet') {
            return;
        }

        if (
            ! $request instanceof RefundRequest
            || (int) $request->payment_id !== (int) $payment->getKey()
            || $request->status !== RefundRequest::STATUS_APPROVED
            || ! RefundRequest::query()
                ->whereKey($request->getKey())
                ->where('payment_id', $payment->getKey())
                ->where('status', RefundRequest::STATUS_APPROVED)
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'refund' => __('admin.payments.errors.not_refundable'),
            ]);
        }
    }

    private function assertPaynetRetryApproval(PaymentTransaction $refund): void
    {
        $providerCode = strtolower(trim((string) $refund->payment?->provider?->code));

        if ($providerCode !== 'paynet') {
            return;
        }

        $approved = RefundRequest::query()
            ->where('payment_id', $refund->payment_id)
            ->where('refund_transaction_id', $refund->getKey())
            ->whereIn('status', [RefundRequest::STATUS_APPROVED, RefundRequest::STATUS_REFUNDED])
            ->exists();

        if (! $approved) {
            throw ValidationException::withMessages([
                'refund' => __('admin.payments.errors.not_refundable'),
            ]);
        }
    }

    private function notifyRefundReviewers(PaymentTransaction $refund): void
    {
        if (! AdminSupport::isReady()) {
            return;
        }

        $permission = (string) config('admin.permissions.payments_manage');
        $superadmin = (string) config('admin.roles.superadmin');
        $reviewers = User::query()
            ->where(function ($query) use ($permission, $superadmin): void {
                $query->whereHas('roles', fn ($roles) => $roles->where('name', $superadmin))
                    ->orWhereHas('permissions', fn ($permissions) => $permissions->where('name', $permission))
                    ->orWhereHas('roles.permissions', fn ($permissions) => $permissions->where('name', $permission));
            })
            ->get(['id', 'locale']);

        foreach ($reviewers->groupBy(fn (User $user): string => $user->locale ?: app()->getLocale()) as $locale => $users) {
            $notification = Notification::query()->create([
                'sender_type' => Notification::SENDER_TYPE_SYSTEM,
                'type' => 'danger',
                'title' => __('admin.payments.refund_review_provider_verification', [], $locale),
                'message' => __('admin.audit.summaries.payment_refund_pending_review', [], $locale),
                'link' => AdminSupport::panelUrl('payments'),
                'params' => [
                    'payment_id' => $refund->payment_id,
                    'refund_transaction_id' => $refund->getKey(),
                ],
                'created_at' => now(),
            ]);

            foreach ($users as $user) {
                NotificationRecipient::query()->create([
                    'notification_id' => $notification->getKey(),
                    'user_id' => $user->getKey(),
                    'created_at' => now(),
                ]);
            }
        }
    }

    private function prepareRefund(
        Payment $payment,
        string $reason,
        int|float|string|null $amount,
        ?string $idempotencyKey,
        ?RefundRequest $supportRequest = null,
    ): array {
        return DB::transaction(function () use ($payment, $reason, $amount, $idempotencyKey, $supportRequest): array {
            $this->lockAccount($payment);

            $paymentQuery = Payment::query()
                ->with(['provider', 'user', 'plan', 'intent'])
                ->whereKey($payment->getKey());
            $paymentQuery->getQuery()->lockForUpdate();
            $lockedPayment = $paymentQuery->firstOrFail();

            Gate::authorize('refund', $lockedPayment);

            if (! in_array($lockedPayment->status, [PaymentStatus::Paid, PaymentStatus::Refunded], true)) {
                throw ValidationException::withMessages(['refund' => __('admin.payments.errors.not_refundable')]);
            }

            $refundQuery = PaymentTransaction::query()
                ->where('payment_id', $lockedPayment->getKey())
                ->where('type', 'refund');
            $refundQuery->getQuery()->lockForUpdate();
            $refundRows = $refundQuery->get();
            $explicitKey = mb_substr(trim((string) $idempotencyKey), 0, 191);

            if ($explicitKey !== '') {
                $existing = $refundRows->firstWhere('idempotency_key', $explicitKey);
                if ($existing instanceof PaymentTransaction) {
                    return [$existing->fresh(['payment', 'provider']) ?? $existing, false];
                }
            }

            if (RefundRules::allowanceIsSpent($lockedPayment, $supportRequest)) {
                Log::warning('billing.refund.refused', [
                    'payment_id' => $lockedPayment->getKey(),
                    'provider' => $lockedPayment->provider?->code,
                    'reason' => 'refund_allowance_spent',
                ]);

                throw ValidationException::withMessages([
                    'refund' => __('admin.payments.errors.refund_allowance_spent'),
                ]);
            }

            if (RefundRules::carriedIntoUpgrade($lockedPayment, locked: true)) {
                Log::warning('billing.refund.refused', [
                    'payment_id' => $lockedPayment->getKey(),
                    'provider' => $lockedPayment->provider?->code,
                    'reason' => 'refund_carried_into_upgrade',
                ]);

                throw ValidationException::withMessages([
                    'refund' => __('admin.payments.errors.refund_carried_into_upgrade'),
                ]);
            }

            $reservedMinor = $refundRows
                ->whereIn('status', [RefundGatewayResult::PROCESSING, RefundGatewayResult::PENDING_MANUAL_REVIEW, RefundGatewayResult::REFUNDED])
                ->sum(fn (PaymentTransaction $row): int => (int) $row->amount_minor);
            $remainingMinor = max(0, (int) $lockedPayment->amount_minor - $reservedMinor);
            $requestedMinor = filled($amount) ? Money::toMinor($amount) : $remainingMinor;

            if ($requestedMinor <= 0) {
                throw ValidationException::withMessages(['refund' => __('admin.payments.errors.already_refunded')]);
            }

            if ($requestedMinor > $remainingMinor) {
                throw ValidationException::withMessages(['refund' => __('admin.payments.errors.refund_exceeds_payment')]);
            }

            if ($requestedMinor < $remainingMinor) {
                throw ValidationException::withMessages(['refund' => __('admin.payments.errors.partial_refunds_not_supported')]);
            }

            $resolvedKey = $this->resolveIdempotencyKey($lockedPayment, $requestedMinor, $reason, $idempotencyKey);
            $existing = $refundRows->firstWhere('idempotency_key', $resolvedKey);
            if ($existing instanceof PaymentTransaction) {
                return [$existing->fresh(['payment', 'provider']) ?? $existing, false];
            }

            $refund = PaymentTransaction::query()->create([
                'payment_id' => $lockedPayment->getKey(),
                'provider_id' => $lockedPayment->provider_id,
                'external_id' => null,
                'type' => 'refund',
                'idempotency_key' => $resolvedKey,
                'status' => RefundGatewayResult::PROCESSING,
                'amount_minor' => $requestedMinor,
                'payload' => ['reason' => $reason],
            ]);

            return [$refund->fresh(['payment', 'provider']) ?? $refund, true];
        });
    }

    private function process(PaymentTransaction $refund): PaymentTransaction
    {
        $refund->loadMissing(['payment.provider', 'provider']);
        $payment = $refund->payment;

        if (! $payment instanceof Payment) {
            return $this->finalize($refund, RefundGatewayResult::pending('payment_missing'));
        }

        $charge = PaymentTransaction::query()
            ->where('payment_id', $payment->getKey())
            ->where('type', 'charge')
            ->latest('id')
            ->first();
        $reason = trim((string) data_get($refund->payload, 'reason', 'Manual refund review'));

        try {
            $result = $this->gatewayResult(
                $payment,
                (int) $refund->amount_minor,
                $reason,
                (string) $refund->idempotency_key,
                $charge,
            );
        } catch (Throwable) {
            $result = RefundGatewayResult::pending('gateway_exception');
        }

        return $this->finalize($refund, $result);
    }

    private function gatewayResult(
        Payment $payment,
        int $amountMinor,
        string $reason,
        string $idempotencyKey,
        ?PaymentTransaction $charge,
    ): RefundGatewayResult {
        $providerCode = strtolower(trim((string) ($payment->provider->code ?? '')));

        if (in_array($providerCode, ['manual_test', 'paynet_test', 'admin_grant'], true)) {
            return RefundGatewayResult::refunded('refund-'.$idempotencyKey, [
                'simulated' => true,
                'provider' => $providerCode,
            ]);
        }

        $gateway = match ($providerCode) {
            'click', 'click_card' => $this->click,
            'paynet' => $this->paynet,
            'lemon_squeezy' => $this->lemonSqueezy,
            default => null,
        };

        if (! $gateway instanceof RefundGatewayContract) {
            return RefundGatewayResult::pending('provider_not_supported', ['provider' => $providerCode]);
        }

        return $gateway->refund($payment, $amountMinor, $reason, $idempotencyKey, $charge);
    }

    private function finalize(PaymentTransaction $refund, RefundGatewayResult $result, ?User $actor = null): PaymentTransaction
    {
        $actor ??= Auth::user();
        $cancelAtProvider = null;

        $settled = DB::transaction(function () use ($actor, $refund, $result, &$cancelAtProvider): PaymentTransaction {
            $this->lockAccount($refund->payment ?? Payment::query()->findOrFail($refund->payment_id));
            // `payments` before `payment_transactions` on every refund path: the provider
            // recorder takes them in that order, so the reverse here is a deadlock seam.
            $paymentQuery = Payment::query()
                ->with(['provider', 'user', 'plan', 'intent'])
                ->whereKey($refund->payment_id);
            $paymentQuery->getQuery()->lockForUpdate();
            $lockedPayment = $paymentQuery->first();

            $refundQuery = PaymentTransaction::query()
                ->with(['payment.provider', 'payment.user'])
                ->whereKey($refund->getKey());
            $refundQuery->getQuery()->lockForUpdate();
            $lockedRefund = $refundQuery->firstOrFail();

            // Terminal already: rewriting `external_id` and the gateway payload here would
            // destroy the first settlement's proof and reverse the licences a second time.
            if ($lockedRefund->status === RefundGatewayResult::REFUNDED) {
                return $lockedRefund->fresh(['payment', 'provider']) ?? $lockedRefund;
            }

            $payload = array_merge($lockedRefund->payload ?: [], ['gateway' => $result->payload]);

            if (! $result->succeeded()
                && ! isset($payload['provider_reached_at'])
                && ! in_array($result->payload['review_reason'] ?? null, self::HOLD_REASONS_BEFORE_PROVIDER_CALL, true)) {
                $payload['provider_reached_at'] = now()->toIso8601String();
            }

            if (! $result->succeeded() || ! $lockedPayment instanceof Payment) {
                $lockedRefund->forceFill([
                    'status' => RefundGatewayResult::PENDING_MANUAL_REVIEW,
                    'payload' => $payload,
                ])->save();
                $this->recordPendingAudit($actor, $lockedPayment, $lockedRefund, $result);

                return $lockedRefund->fresh(['payment', 'provider']) ?? $lockedRefund;
            }

            return $this->settleLockedRefund(
                $actor instanceof User ? $actor : null,
                $lockedRefund,
                $lockedPayment,
                $result->externalId,
                $payload,
                [],
                $cancelAtProvider,
            );
        });

        $this->cancelProviderSubscription($cancelAtProvider);
        $this->restoreFreeGrant($settled->loadMissing('payment.user')->payment?->user);

        return $settled;
    }

    /**
     * The one terminal write for a refund row, whichever channel proved the money moved:
     * the gateway's answer, the operator's hand transfer, or the provider's own event —
     * settling a row this platform had already opened, or one the event itself inserted
     * that covers the charge. Both rows are held under the caller's lock, taken
     * `payments` first.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $auditContext
     * @param  array{subscription_id: int|string|null, provider_subscription_id: string}|null  $cancelAtProvider
     */
    private function settleLockedRefund(
        ?User $actor,
        PaymentTransaction $lockedRefund,
        Payment $lockedPayment,
        ?string $externalId,
        array $payload,
        array $auditContext,
        ?array &$cancelAtProvider,
    ): PaymentTransaction {
        $lockedRefund->forceFill([
            'external_id' => $externalId,
            'status' => RefundGatewayResult::REFUNDED,
            'payload' => $payload,
        ])->save();

        $beforePaymentStatus = $lockedPayment->status->value;

        $lockedPayment->forceFill([
            'status' => 'refunded',
            'refunded_at' => now(),
        ])->save();

        $this->closeSettledRequest($lockedPayment);

        $subscription = $this->lockRefundableSubscription($lockedPayment);
        $subscriptionBefore = $subscription?->statusValue();
        $reason = trim((string) data_get($lockedRefund->payload, 'reason'));

        // G7: a refunded licence takes every seat with it, in this transaction; a
        // refunded mid-period top-up gives back only the seats it paid for.
        $this->licences->reverseForPayment($lockedPayment, $reason);

        $freePlan = RefundRules::freePlan();

        // A row O-111 already gave back to the free grant no longer carries the refunded period:
        // the money returns, the grant stays (SEC-04).
        $returnedToFree = $subscription instanceof Subscription
            && $freePlan instanceof Plan
            && (int) $subscription->plan_id === (int) $freePlan->getKey()
            && (int) $subscription->plan_id !== (int) $lockedPayment->plan_id;

        if ($subscription instanceof Subscription && RefundRules::carriedIntoUpgrade($lockedPayment, locked: true)) {
            $this->recordUnresolvedPeriod($subscription, $lockedPayment, 'spent_as_upgrade_credit');
        } elseif ($subscription instanceof Subscription && ! $returnedToFree && RefundRules::refundEndsSubscription($lockedPayment)) {

            if (! $freePlan instanceof Plan) {
                // The money is already back with the payer, so this cannot refuse the way
                // the reversal path does. The write below still closes the period; only
                // the move to the free plan is skipped, and that is what is logged.
                Log::warning('billing.refund.free_plan_missing', [
                    'payment_id' => $lockedPayment->getKey(),
                    'subscription_id' => $subscription->getKey(),
                ]);
            }

            // The row is about to become terminal on the free plan. A provider-managed
            // subscription left renewing at the provider would charge the card again
            // and reactivate that free plan, so the cancellation is paired with the
            // write here and performed once this transaction has committed.
            if ($subscription->isProviderManaged()
                && $lockedPayment->provider?->code === LemonSqueezyPaymentProvider::CODE) {
                $cancelAtProvider = [
                    'subscription_id' => (int) $subscription->getKey(),
                    'provider_subscription_id' => (string) $subscription->provider_subscription_id,
                    'store_key' => $subscription->store_key,
                ];
            }

            if ($subscription->isProviderManaged()) {
                RefundRules::returnSubscriptionToFree($subscription, $freePlan, $reason);
            } else {
                $this->removeRefundedTime($subscription, $lockedPayment, $freePlan, $reason);
            }
        }

        $this->audit->record(
            $actor,
            $lockedPayment->user,
            'payment.refunded',
            __('admin.audit.summaries.payment_refunded'),
            before: [
                'payment_id' => $lockedPayment->displayReference(),
                'payment_status' => $beforePaymentStatus,
                'subscription_status' => $subscriptionBefore,
            ],
            after: [
                'payment_id' => $lockedPayment->displayReference(),
                'payment_status' => $lockedPayment->status->value,
                'subscription_status' => $subscription?->fresh()?->statusValue(),
                'refund_amount_minor' => $lockedRefund->amount_minor,
                'refund_type' => 'full',
                'refund_transaction_id' => $lockedRefund->external_id,
            ],
            context: [
                'reason' => $reason,
                'idempotency_key' => $lockedRefund->idempotency_key,
                'provider' => $lockedPayment->provider?->code,
                ...$auditContext,
            ],
        );

        $this->syncCommittedWithdrawalReviewFlags();

        return $lockedRefund->fresh(['payment', 'provider']) ?? $lockedRefund;
    }

    private function removeRefundedTime(Subscription $subscription, Payment $payment, ?Plan $freePlan, string $reason): void
    {
        $start = $payment->period_starts_at;
        $end = $payment->period_ends_at;
        $others = function () use ($subscription, $payment) {
            $query = Payment::query()
                ->where('subscription_id', $subscription->getKey())
                ->whereKeyNot($payment->getKey());
            $query->getQuery()->lockForUpdate();

            return $query;
        };

        if ($start === null || $end === null) {
            if ($others()->where('status', PaymentStatus::Paid->value)->withdrawalBalanceEligible()->exists()) {
                $subscription->forceFill([
                    'auto_renew' => false,
                    'renewal_amount_minor' => null,
                    'payment_method_id' => null,
                ])->save();
                $this->recordUnresolvedPeriod($subscription, $payment, 'period_not_stored');

                return;
            }

            RefundRules::returnSubscriptionToFree($subscription, $freePlan, $reason);

            return;
        }

        $now = now();
        $currentEnd = $subscription->effectivePeriodEndsAt();
        $removed = max(0, $end->getTimestamp() - ($start->greaterThan($now) ? $start : $now)->getTimestamp());
        $newEnd = $currentEnd?->copy()->subSeconds($removed);

        $rowStart = $subscription->current_period_starts_at;
        $floor = $rowStart !== null && $rowStart->greaterThan($now) ? $rowStart : $now;

        if ($newEnd === null || ! $newEnd->greaterThan($floor)) {
            RefundRules::returnSubscriptionToFree($subscription, $freePlan, $reason);

            return;
        }

        if ($removed > 0) {
            $laterQuery = $others()->where('period_starts_at', '>=', $end);

            foreach ($laterQuery->get() as $later) {
                Payment::query()->whereKey($later->getKey())->update([
                    'period_starts_at' => $later->period_starts_at?->copy()->subSeconds($removed),
                    'period_ends_at' => $later->period_ends_at?->copy()->subSeconds($removed),
                ]);
            }

            $subscription->forceFill([
                'current_period_ends_at' => $newEnd,
                'ends_at' => $newEnd,
                'auto_renew' => false,
                'renewal_amount_minor' => null,
                'payment_method_id' => null,
            ]);
        }

        if ((int) $subscription->plan_id === (int) $payment->plan_id) {
            $running = $others()
                ->where('status', PaymentStatus::Paid->value)
                ->where('period_ends_at', '>', $now)
                ->orderByDesc('period_ends_at')
                ->orderByDesc('id')
                ->get();

            if (! $running->contains(fn (Payment $other): bool => (int) $other->plan_id === (int) $payment->plan_id)) {
                $fallbackPlanId = $running->first()?->plan_id;

                $planStands = $fallbackPlanId === null && $others()
                    ->where('status', PaymentStatus::Paid->value)
                    ->where('plan_id', $payment->plan_id)
                    ->whereNull('period_ends_at')
                    ->exists();
                $fallbackPlanId ??= $planStands ? null : $this->planHeldBefore($subscription, (int) $payment->plan_id);

                if ($freePlan !== null && (int) $fallbackPlanId === (int) $freePlan->getKey()) {
                    $subscription->refresh();
                    RefundRules::returnSubscriptionToFree($subscription, $freePlan, $reason);

                    return;
                }

                if ($fallbackPlanId !== null) {
                    $subscription->forceFill(['plan_id' => $fallbackPlanId]);
                } elseif (! $planStands) {
                    $this->recordUnresolvedPeriod($subscription, $payment, 'plan_not_resolved');
                }
            }
        }

        $subscription->save();

        if ($removed > 0) {
            SubscriptionQueue::reflow($subscription, $currentEnd, $newEnd);
        }
    }

    private function planHeldBefore(Subscription $subscription, int $refundedPlanId): ?int
    {
        $query = Payment::query()
            ->with('intent:id,metadata')
            ->where('subscription_id', $subscription->getKey())
            ->orderByDesc('paid_at')
            ->orderByDesc('id');
        $query->getQuery()->lockForUpdate();

        return $query->get()
            ->map(fn (Payment $payment): int => (int) data_get($payment->intent?->metadata, 'previous_plan_id'))
            ->first(fn (int $planId): bool => $planId > 0 && $planId !== $refundedPlanId);
    }

    private function recordUnresolvedPeriod(Subscription $subscription, Payment $payment, string $reason): void
    {
        Log::error('billing.refund.period_unresolved', [
            'payment_id' => $payment->getKey(),
            'subscription_id' => $subscription->getKey(),
            'reason' => $reason,
        ]);

        app(PaymentEventRecorder::class)->record(
            PaymentEvent::REFUND_PERIOD_UNRESOLVED,
            PaymentEvent::SEVERITY_ERROR,
            payment: $payment,
            subscription: $subscription,
            context: ['reason' => $reason],
        );
    }

    /**
     * Best effort by design: the money is already back with the payer and the local row is
     * already terminal, so a provider that refuses or cannot be reached leaves an
     * observable warning rather than reversing a settled refund.
     *
     * @param  array{subscription_id: int|string|null, provider_subscription_id: string}|null  $target
     */
    /**
     * A settled refund closes the paid period, so the account goes back to whatever is
     * left of its one free grant here rather than at its owner's next visit (O-77).
     * `FreeSubscriptionService::restore()` is the only writer and it is idempotent: a
     * part-refunded charge whose subscription still grants access is refused by it, a
     * grant the refund itself ended stays terminal, and an account that never received a
     * grant is not handed a first one here. Called after the transaction has committed —
     * it takes its own lock on the user row.
     *
     * The money is already back with the payer, so a failure here may not surface as a
     * refund failure; it is logged and the login-time restore remains the fallback.
     */
    private function restoreFreeGrant(?User $user): void
    {
        if (! $user instanceof User) {
            return;
        }

        try {
            $this->freeSubscriptions->restore($user);
        } catch (Throwable $exception) {
            Log::warning('billing.refund.free_grant_restore_failed', [
                'user_id' => $user->getKey(),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $target
     */
    private function cancelProviderSubscription(?array $target): void
    {
        if ($target === null || trim($target['provider_subscription_id']) === '') {
            return;
        }

        try {
            $response = $this->lemonSqueezyClient
                ->forStore($target['store_key'] ?? null)
                ->cancelSubscription($target['provider_subscription_id']);
        } catch (Throwable) {
            $response = ['ok' => false, 'status' => '', 'error' => 'provider_unavailable'];
        }

        if (! $response['ok']) {
            Log::warning('billing.refund.provider_subscription_cancel_failed', [
                'provider' => LemonSqueezyPaymentProvider::CODE,
                'subscription_id' => $target['subscription_id'],
                'provider_subscription_id' => $target['provider_subscription_id'],
                'error' => $response['error'],
            ]);
        }
    }

    private function recordPendingAudit(
        mixed $actor,
        ?Payment $payment,
        PaymentTransaction $refund,
        RefundGatewayResult $result,
    ): void {
        $this->audit->record(
            $actor instanceof User ? $actor : null,
            $payment?->user instanceof User ? $payment->user : null,
            'payment.refund_pending_manual_review',
            __('admin.audit.summaries.payment_refund_pending_review'),
            after: [
                'payment_id' => $payment?->displayReference(),
                'refund_status' => $refund->status,
                'refund_amount_minor' => $refund->amount_minor,
            ],
            context: [
                'idempotency_key' => $refund->idempotency_key,
                'provider' => $payment?->provider?->code,
                'review_reason' => data_get($result->payload, 'review_reason'),
            ],
        );
    }

    // Lock order on every refund path: `users`, then `payments`, then `payment_transactions`.
    private function lockAccount(Payment $payment): void
    {
        $userQuery = User::query()->whereKey($payment->user_id);
        $userQuery->getQuery()->lockForUpdate();
        $userQuery->first();
    }

    private function closeSettledRequest(Payment $payment): void
    {
        $requestQuery = RefundRequest::query()
            ->where('payment_id', $payment->getKey())
            ->whereIn('status', [RefundRequest::STATUS_PENDING, RefundRequest::STATUS_APPROVED]);
        $requestQuery->getQuery()->lockForUpdate();
        $request = $requestQuery->first();

        $request?->forceFill(['status' => RefundRequest::STATUS_REFUNDED])->save();
    }

    private function lockRefundableSubscription(Payment $payment): ?Subscription
    {
        if ($payment->subscription_id === null) {
            return null;
        }

        $subscriptionQuery = Subscription::query()->whereKey($payment->subscription_id);
        $subscriptionQuery->getQuery()->lockForUpdate();

        return $subscriptionQuery->first();
    }

    private function syncCommittedWithdrawalReviewFlags(): void
    {
        $netCapturedMinor = Payment::netCapturedBalanceMinor();

        Withdrawal::query()
            ->whereNotIn('status', Withdrawal::committedStatuses())
            ->where('requires_review', true)
            ->update(['requires_review' => false]);

        $runningBalanceMinor = $netCapturedMinor;
        $withdrawalQuery = Withdrawal::query()
            ->whereIn('status', Withdrawal::committedStatuses())
            ->orderByRaw('COALESCE(processed_at, created_at) asc')
            ->orderBy('id');
        $withdrawalQuery->getQuery()->lockForUpdate();

        foreach ($withdrawalQuery->get() as $withdrawal) {
            $runningBalanceMinor -= (int) $withdrawal->amount_minor;
            $requiresReview = $runningBalanceMinor < 0;

            if ((bool) $withdrawal->requires_review === $requiresReview) {
                continue;
            }

            $withdrawal->forceFill(['requires_review' => $requiresReview])->save();
        }
    }

    private function resolveIdempotencyKey(
        Payment $payment,
        int $amountMinor,
        string $reason,
        ?string $idempotencyKey = null,
    ): string {
        $candidate = trim((string) $idempotencyKey);

        return mb_substr($candidate !== ''
            ? $candidate
            : 'refund:'.$payment->getKey().':'.$amountMinor.':'.substr(hash('sha256', $reason), 0, 24), 0, 191);
    }

    private function normalizeReason(string $reason): string
    {
        $normalized = trim($reason);

        if ($normalized === '') {
            throw ValidationException::withMessages([
                'reason' => __('validation.required', ['attribute' => __('admin.payments.refund_reason')]),
            ]);
        }

        if (mb_strlen($normalized) > self::REASON_MAX_LENGTH) {
            throw ValidationException::withMessages([
                'reason' => __('validation.max.string', [
                    'attribute' => __('admin.payments.refund_reason'),
                    'max' => self::REASON_MAX_LENGTH,
                ]),
            ]);
        }

        return $normalized;
    }
}
