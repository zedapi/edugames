<?php

namespace App\Services\Billing\Webhooks;

use App\Enums\PaymentStatus;
use App\Exceptions\Billing\AccountClosedException;
use App\Exceptions\Billing\PromoLimitReachedException;
use App\Exceptions\Billing\UpgradeCreditChangedException;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\WebhookEvent;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentEventRecorder;
use App\Services\Billing\WebhookAuditService;
use App\Support\PayloadEncoding;
use Carbon\Carbon;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

class ClickWebhookService
{
    use DetectsConcurrencyErrors;

    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly LegacyAmountNormalizer $amounts,
        private readonly LegacyReferenceResolver $resolver,
        private readonly WebhookAuditService $audit,
        private readonly PaymentEventRecorder $events,
        private readonly WebhookSourceGate $source,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        if ($this->source->refuses('click', $request->ip())) {
            // Logged and not recorded: an audit row here would let unauthenticated
            // traffic grow the table, and the caller is not yet known to be Click.
            // The network is the payload: this line is the only detector of a wrong allowlist
            // (checklist step 20), and without the refused source an operator cannot correct it.
            Log::warning('click.webhook_rejected', [
                'reason' => 'ip_not_allowed',
                'ip_prefix' => $this->source->network($request->ip()),
            ]);

            return $this->error(-8, 'Error in request from click', $this->ids($request->all()));
        }

        $payload = $request->all();
        $action = (int) ($payload['action'] ?? -1);
        $auditId = sprintf(
            'click:%s:%s:%s',
            $action,
            trim((string) ($payload['click_trans_id'] ?? '')) ?: 'missing-click-id',
            trim($this->merchantReference($payload)) ?: 'missing-merchant-id',
        );
        $this->audit->record('click', $auditId, $payload, 'received');

        $ids = $this->ids($payload);
        if (! in_array($action, [0, 1], true)) {
            return $this->refused($auditId, $payload, 'action_unsupported', -3, 'Action not found', $ids);
        }

        if (! $this->hasRequiredPayload($payload, $action)) {
            return $this->refused($auditId, $payload, 'payload_incomplete', -8, 'Error in request from click', $ids);
        }

        $secret = trim((string) config('edugames.payments.click.secret_key'));
        $serviceId = trim((string) config('edugames.payments.click.service_id'));
        if ($secret === '' || $serviceId === '' || (string) $payload['service_id'] !== $serviceId) {
            return $this->refused($auditId, $payload, 'service_mismatch', -8, 'Error in request from click', $ids);
        }

        if (! $this->validSignature($payload, $secret, $action === 1)) {
            return $this->refused($auditId, $payload, 'signature_invalid', -1, 'SIGN CHECK FAILED!', $ids);
        }

        $this->observeSignTime($payload, $action, $auditId);

        $amountMinor = $this->amounts->parseClickMajorToMinor($payload['amount'] ?? null);
        if ($amountMinor === null) {
            return $this->refused($auditId, $payload, 'amount_unreadable', -2, 'Incorrect parameter amount', $ids);
        }

        return $action === 0
            ? $this->prepare($payload, $ids, $amountMinor, $request->ip(), $auditId)
            : $this->complete($payload, $ids, $amountMinor, $auditId);
    }

    private function prepare(array $payload, array $ids, int $amountMinor, ?string $ipAddress, string $auditId): JsonResponse
    {
        // The delivery's audit row is the claim: unclaimed, a parallel Prepare left an orphan intent/payment pair.
        $providerId = $this->checkout->resolveProviderRow('click')->getKey();

        try {
            return DB::transaction(function () use ($payload, $ids, $amountMinor, $ipAddress, $auditId, $providerId): JsonResponse {
                $claimed = WebhookEvent::query()
                    ->where('provider_id', $providerId)
                    ->where('external_event_id', $this->audit->eventKey('click', $auditId))
                    ->lockForUpdate()
                    ->value('id');

                if ($claimed === null) {
                    return $this->error(-7, 'Failed to update user', $ids);
                }

                return $this->prepareClaimed($payload, $ids, $amountMinor, $ipAddress, $auditId);
            }, 3);
        } catch (PDOException $exception) {
            if (! $this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            Log::warning('click.prepare.concurrency_conflict', ['click_trans_id' => (string) $payload['click_trans_id']]);

            return $this->error(-7, 'Failed to update user', $ids);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $ids
     */
    private function prepareClaimed(array $payload, array $ids, int $amountMinor, ?string $ipAddress, string $auditId): JsonResponse
    {
        $existing = $this->findTransaction((string) $payload['click_trans_id'], lock: true);
        if ($existing instanceof PaymentTransaction) {
            return $this->prepareResponseForExisting($existing, $auditId, $payload, $ids);
        }

        // The lookup reads the bytes that arrived: the scrub collapses two references into
        // one, and neither may resolve to the account that one of them happens to spell.
        $intent = $this->resolver->resolveClickIntent(
            (string) $payload['merchant_trans_id'],
            $amountMinor,
            $ipAddress,
        );

        // merchant_trans_id is the account identifier the payer types into Click's own app
        // and Prepare is where this rail looks it up, so a reference naming nobody is the
        // payer's own error and settles; one naming a real account that still matches no
        // intent and no plan price is a disagreement an operator has to see.
        if (! $intent instanceof PaymentIntent || ! $intent->payment) {
            return $this->resolver->namesClickAccount((string) $payload['merchant_trans_id'])
                ? $this->refused($auditId, $payload, 'intent_unresolved', -5, 'User does not exist', $ids)
                : $this->ignored($auditId, $payload, -5, 'User does not exist', $ids);
        }

        $providerCode = (string) optional($intent->provider)->code;
        if ($providerCode === '' || ! $this->checkout->intentMatchesProviderBinding(
            $intent,
            $providerCode,
            ['merchant_trans_id' => $this->merchantReference($payload)],
            $payload['amount'],
        )) {
            return $this->refused($auditId, $payload, 'binding_mismatch', -5, 'User does not exist', $ids);
        }

        // A new click_trans_id against a settled order would open a second chargeable
        // transaction on one entitlement. Retries of the paid transaction itself are
        // already answered above by findTransaction().
        if ($intent->status === 'paid' || $intent->payment?->status === PaymentStatus::Paid) {
            return $this->ignored($auditId, $payload, -4, 'Already paid', $ids);
        }

        if ($this->checkout->refusesUpgradeCredit($intent)
            || $this->checkout->refusesBesideProviderRenewal($intent)
            || $this->checkout->refusesLicenceOrder($intent)) {
            return $this->ignored($auditId, $payload, -9, 'Transaction cancelled', $ids);
        }

        $transaction = DB::transaction(function () use ($intent, $payload): PaymentTransaction {
            // Same lock order as complete(): transaction, payment, intent.
            $existing = PaymentTransaction::query()
                ->where('provider_id', $intent->provider_id)
                ->where('external_id', (string) $payload['click_trans_id'])
                ->lockForUpdate()
                ->first();

            if ($existing instanceof PaymentTransaction) {
                return $existing;
            }

            Payment::query()->whereKey($intent->payment->getKey())->lockForUpdate()->first();

            $lockedIntent = PaymentIntent::query()
                ->with(['payment', 'provider'])
                ->whereKey($intent->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            return $this->checkout->syncProviderTransaction(
                $lockedIntent,
                (string) optional($lockedIntent->provider)->code,
                (string) $payload['click_trans_id'],
                'prepared',
                $payload,
            );
        });

        $this->audit->record('click', $auditId, $payload, 'processed');

        return response()->json([
            'click_trans_id' => (int) $payload['click_trans_id'],
            'merchant_trans_id' => $this->merchantReference($payload),
            'merchant_prepare_id' => (int) $transaction->getKey(),
            'error' => 0,
            'error_note' => 'Success',
        ]);
    }

    private function complete(array $payload, array $ids, int $amountMinor, string $auditId): JsonResponse
    {
        try {
            return $this->completeLocked($payload, $ids, $amountMinor, $auditId);
        } catch (PDOException $exception) {
            if (! $this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            Log::warning('click.complete.concurrency_conflict', ['click_trans_id' => (string) $payload['click_trans_id']]);

            return $this->error(-7, 'Failed to update user', $ids);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $ids
     */
    private function completeLocked(array $payload, array $ids, int $amountMinor, string $auditId): JsonResponse
    {
        return DB::transaction(function () use ($payload, $ids, $amountMinor, $auditId): JsonResponse {
            $transaction = $this->findTransaction((string) $payload['click_trans_id'], lock: true);
            if (! $transaction instanceof PaymentTransaction) {
                return $this->refused($auditId, $payload, 'transaction_unknown', -6, 'Transaction does not exist', $ids);
            }

            $payment = $transaction->payment
                ? Payment::query()->whereKey($transaction->payment->getKey())->lockForUpdate()->firstOrFail()
                : null;
            $intent = $payment?->intent
                ? PaymentIntent::query()
                    ->with(['payment', 'provider'])
                    ->whereKey($payment->payment_intent_id)
                    ->lockForUpdate()
                    ->firstOrFail()
                : null;

            if (! $intent instanceof PaymentIntent || (int) $transaction->getKey() !== (int) $payload['merchant_prepare_id']) {
                return $this->refused($auditId, $payload, 'transaction_unknown', -6, 'Transaction does not exist', $ids);
            }

            $providerCode = (string) optional($intent->provider)->code;
            $preparedMerchantReference = trim((string) data_get($transaction->payload, 'merchant_trans_id'));
            if (($preparedMerchantReference !== '' && $preparedMerchantReference !== $this->merchantReference($payload))
                || ! in_array($providerCode, ['click', 'click_card'], true)) {
                return $this->refused($auditId, $payload, 'transaction_reference_mismatch', -6, 'Transaction does not exist', $ids);
            }

            if ((int) ($transaction->amount_minor ?? 0) > 0 && (int) $transaction->amount_minor !== $amountMinor) {
                return $this->refused($auditId, $payload, 'amount_mismatch', -2, 'Incorrect parameter amount', $ids);
            }

            if (! $this->checkout->intentMatchesProviderBinding(
                $intent,
                $providerCode,
                ['merchant_trans_id' => $this->merchantReference($payload)],
                $payload['amount'],
            )) {
                return $this->refused($auditId, $payload, 'binding_mismatch', -5, 'User does not exist', $ids);
            }

            // "Already paid" only answers for THIS transaction. When the order was settled
            // by a different click_trans_id, a Success here tells Click to capture a second
            // payment that no grant and no refund would ever follow.
            $orderAlreadyPaid = $intent->status === 'paid' || $payment?->status === PaymentStatus::Paid;
            $thisTransactionPaid = $transaction->status === 'paid';

            if ((int) ($payload['error'] ?? 0) < 0) {
                if ($thisTransactionPaid) {
                    return $this->successResponse($payload, $intent->payment?->id);
                }

                $transaction->forceFill([
                    'status' => 'cancelled',
                    'payload' => $this->checkout->safeProviderPayload($payload),
                ])->save();

                // Cancelling this attempt must not cancel an order another transaction paid.
                if (! $orderAlreadyPaid) {
                    $this->cancelOrder($intent, $payment, $providerCode);
                }

                $this->audit->record('click', $auditId, $payload, 'processed');

                return $this->error(-9, 'Transaction cancelled', $ids);
            }

            if ($thisTransactionPaid) {
                return $this->successResponse($payload, $intent->payment?->id);
            }

            if ($orderAlreadyPaid) {
                if ($providerCode === 'click_card' && $this->completesSettledPayment($intent, $payment, $payload)) {
                    $transaction->forceFill([
                        'status' => 'paid',
                        'payload' => $this->checkout->safeProviderPayload($payload),
                    ])->save();
                    $this->audit->record('click', $auditId, $payload, 'processed');

                    return $this->successResponse($payload, $payment->id);
                }

                return $this->ignored($auditId, $payload, -4, 'Already paid', $ids);
            }

            if (in_array($transaction->status, ['cancelled', 'failed'], true)
                || $intent->status === 'cancelled'
                || ($intent->status === 'failed' && data_get($intent->metadata, 'renewal_origin'))) {
                return $this->ignored($auditId, $payload, -9, 'Transaction cancelled', $ids);
            }

            try {
                $confirmedIntent = $this->checkout->confirmPaid(
                    $intent,
                    (string) $payload['click_trans_id'],
                    $this->checkout->safeProviderPayload($payload),
                );
            } catch (PromoLimitReachedException|UpgradeCreditChangedException|AccountClosedException) {
                // The promo or upgrade credit on this intent stopped standing between quote
                // time and this confirmation. Reject the completion so Click reverses the
                // charge and no such entitlement is granted.
                $transaction->forceFill([
                    'status' => 'cancelled',
                    'payload' => $this->checkout->safeProviderPayload($payload),
                ])->save();
                $this->cancelOrder($intent, $payment, $providerCode);
                $this->audit->record('click', $auditId, $payload, 'processed');

                return $this->error(-9, 'Transaction cancelled', $ids);
            }

            $this->checkout->syncProviderTransaction(
                $confirmedIntent->fresh(['payment', 'provider']),
                $providerCode,
                (string) $payload['click_trans_id'],
                'paid',
                $payload,
            );
            $this->checkout->finishSavedCardCharge($confirmedIntent->fresh() ?? $confirmedIntent);
            $this->audit->record('click', $auditId, $payload, 'processed');

            return $this->successResponse($payload, $confirmedIntent->payment?->id);
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function completesSettledPayment(PaymentIntent $intent, Payment $payment, array $payload): bool
    {
        $paydocId = trim((string) ($payload['click_paydoc_id'] ?? ''));

        return $paydocId !== '' && $paydocId === $this->checkout->storedClickPaymentId($payment->setRelation('intent', $intent));
    }

    private function cancelOrder(PaymentIntent $intent, ?Payment $payment, string $providerCode): void
    {
        if ($providerCode === 'click_card') {
            $this->checkout->closeUnpaidCardOrder($intent, PaymentStatus::Cancelled);

            return;
        }

        $payment?->forceFill(['status' => PaymentStatus::Cancelled])->save();
        $intent->forceFill(['status' => 'cancelled'])->save();
    }

    private function findTransaction(string $externalId, bool $lock = false): ?PaymentTransaction
    {
        // A predicate on the row keeps the locked read on the (provider_id, external_id)
        // unique; an EXISTS subquery may scan, and a scan under FOR UPDATE locks the table.
        $providerIds = PaymentProvider::query()
            ->whereIn('code', ['click', 'click_card'])
            ->pluck('id')
            ->all();

        $query = PaymentTransaction::query()
            ->with(['provider', 'payment.intent'])
            ->whereIn('provider_id', $providerIds)
            ->where('external_id', $externalId);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function prepareResponseForExisting(PaymentTransaction $transaction, string $auditId, array $payload, array $ids): JsonResponse
    {
        $paymentStatus = $transaction->payment?->status;
        $intentStatus = $transaction->payment?->intent?->status;

        if ($transaction->status === 'paid' || $paymentStatus === PaymentStatus::Paid || $intentStatus === 'paid') {
            return $this->ignored($auditId, $payload, -4, 'Already paid', $ids);
        }

        if (in_array($transaction->status, ['cancelled', 'failed'], true) || $intentStatus === 'cancelled') {
            return $this->ignored($auditId, $payload, -9, 'Transaction cancelled', $ids);
        }

        return response()->json([
            'click_trans_id' => (int) $payload['click_trans_id'],
            'merchant_trans_id' => $this->merchantReference($payload),
            'merchant_prepare_id' => (int) $transaction->getKey(),
            'error' => 0,
            'error_note' => 'Success',
        ]);
    }

    private function successResponse(array $payload, int|string|null $merchantConfirmId): JsonResponse
    {
        return response()->json([
            'click_trans_id' => (int) $payload['click_trans_id'],
            'merchant_trans_id' => $this->merchantReference($payload),
            'merchant_confirm_id' => $merchantConfirmId,
            'error' => 0,
            'error_note' => 'Success',
        ]);
    }

    private function hasRequiredPayload(array $payload, int $action): bool
    {
        $required = ['click_trans_id', 'service_id', 'click_paydoc_id', 'merchant_trans_id', 'amount', 'action', 'sign_time', 'sign_string'];
        if ($action === 1) {
            $required[] = 'merchant_prepare_id';
            $required[] = 'error';
        }

        foreach ($required as $key) {
            if (! array_key_exists($key, $payload)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Owner row O-65: the freshness window is observed, never enforced. `sign_window_seconds`
     * is read here and nowhere else, a delivery outside it is answered exactly as one inside
     * it, and only this log says a signed body arrived stale. A window of zero — an emptied
     * or missing key — observes nothing rather than reporting every delivery as drifted.
     *
     * @param  array<string, mixed>  $payload
     */
    private function observeSignTime(array $payload, int $action, string $auditId): void
    {
        $window = (int) config('edugames.payments.click.sign_window_seconds');
        $signedAt = $this->signedAtTimestamp($payload['sign_time'] ?? null);

        if ($window <= 0 || $signedAt === null) {
            return;
        }

        $drift = now()->getTimestamp() - $signedAt;

        if (abs($drift) <= $window) {
            return;
        }

        Log::warning('click.webhook_sign_time_drift', [
            'action' => $action,
            'drift_seconds' => $drift,
            'window_seconds' => $window,
            'audit_id' => $this->audit->eventKey('click', $auditId),
        ]);
    }

    private function signedAtTimestamp(mixed $signTime): ?int
    {
        $raw = is_scalar($signTime) ? trim((string) $signTime) : '';

        if ($raw === '') {
            return null;
        }

        try {
            return ctype_digit($raw)
                ? (int) $raw
                : Carbon::parse($raw, config('app.timezone'))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    private function validSignature(array $payload, string $secret, bool $complete): bool
    {
        $base = (string) $payload['click_trans_id']
            .(string) $payload['service_id']
            .$secret
            .(string) $payload['merchant_trans_id'];

        if ($complete) {
            $base .= (string) $payload['merchant_prepare_id'];
        }

        $base .= (string) $payload['amount']
            .(string) $payload['action']
            .(string) $payload['sign_time'];

        return hash_equals(
            strtolower(md5($base)),
            strtolower((string) ($payload['sign_string'] ?? '')),
        );
    }

    /**
     * Click matches a callback on the reference the payer typed into its own app, and the
     * reply has to carry it back. The bytes are not text, so the scrubbed form is what
     * every answer echoes, what Prepare stores and what Complete compares: one form, or
     * the reply cannot be encoded and the handshake reads two different references.
     *
     * @param  array<string, mixed>  $payload
     */
    private function merchantReference(array $payload): string
    {
        return PayloadEncoding::text((string) ($payload['merchant_trans_id'] ?? ''));
    }

    private function ids(array $payload): array
    {
        return [
            'click_trans_id' => (int) ($payload['click_trans_id'] ?? 0),
            'merchant_trans_id' => $this->merchantReference($payload),
            'merchant_prepare_id' => (int) ($payload['merchant_prepare_id'] ?? 0),
        ];
    }

    /**
     * A refusal an operator has to see. `refused` stays outside
     * {@see WebhookEvent::SETTLED_STATUSES}, so the triage badge keeps counting the
     * delivery and it is no longer stored exactly like a handler that died. Every one of
     * these means the provider and this platform disagree, so each logs at `error`: a
     * production `LOG_LEVEL` drops warnings.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $ids
     */
    private function refused(string $auditId, array $payload, string $reason, int $code, string $note, array $ids): JsonResponse
    {
        $key = $this->audit->eventKey('click', $auditId);

        Log::error('click.webhook_refused', [
            'reason' => $reason,
            'error' => $code,
            'audit_id' => $key,
        ]);

        $this->audit->record('click', $auditId, $payload, WebhookEvent::STATUS_REFUSED);
        $this->events->record(
            PaymentEvent::WEBHOOK_REFUSED_CLICK,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: 'click',
            externalId: $key,
            context: ['reason' => $reason, 'error' => $code],
        );

        return $this->error($code, $note, $ids);
    }

    /**
     * A refusal the protocol expects — a lookup of an account this rail does not
     * carry, a retry of a settled order, an attempt already cancelled. It is answered and settled so it leaves the triage surface, and it is
     * not logged: Click sends these routinely and alerting on them would be noise.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $ids
     */
    private function ignored(string $auditId, array $payload, int $code, string $note, array $ids): JsonResponse
    {
        $this->audit->record('click', $auditId, $payload, WebhookEvent::STATUS_IGNORED);

        return $this->error($code, $note, $ids);
    }

    private function error(int $code, string $note, array $ids): JsonResponse
    {
        return response()->json([
            'click_trans_id' => $ids['click_trans_id'],
            'merchant_trans_id' => $ids['merchant_trans_id'],
            'merchant_prepare_id' => $ids['merchant_prepare_id'],
            'error' => $code,
            'error_note' => $note,
        ]);
    }
}
