<?php

namespace App\Services\Billing\Webhooks;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\PlanProviderPrice;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\PaymentEventRecorder;
use App\Services\Billing\ProviderCancellationService;
use App\Services\Billing\Providers\LemonSqueezyClient;
use App\Services\Billing\Providers\LemonSqueezyStores;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\RefundService;
use App\Services\Billing\SubscriptionQueue;
use App\Services\Billing\WebhookAuditService;
use App\Support\AuditTrace;
use App\Support\Localization;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class LemonSqueezyWebhookService
{
    public const PROVIDER_CODE = 'lemon_squeezy';

    private const REFUSED_ORDERS = 'refused_provider_orders';

    /**
     * Seconds a provider call may take while a delivery is open. The `503` retry is the
     * in-request answer for anything slower.
     */
    private const WEBHOOK_PROVIDER_CALL_TIMEOUT = 5;

    private const DEFERRED_AFTER_MINUTES = 5;

    private const DEFERRED_MAX_ATTEMPTS = 36;

    private const DEFERRED_BATCH = 100;

    private const FAILED_LOOKBACK_DAYS = 7;

    /**
     * Events the provider sends again for the same resource, each carrying new state. One
     * key per resource would answer every delivery after the first `replayed` and drop the
     * state change it carried, so these take a per-delivery discriminator.
     */
    private const REPEATING_EVENTS = [
        'subscription_updated',
        'subscription_cancelled',
        'subscription_expired',
        'subscription_paused',
        'subscription_unpaused',
        'subscription_resumed',
        'subscription_plan_changed',
        'subscription_payment_success',
        'subscription_payment_recovered',
        'subscription_payment_failed',
        'subscription_payment_refunded',
        'order_refunded',
    ];

    /**
     * Every event the provider publishes that carries the whole subscription object. The
     * provider states that `subscription_updated` accompanies each of them, so one handler
     * reads them all and a store that has the granular events enabled without the
     * catch-all still stays in sync.
     */
    private const SUBSCRIPTION_STATE_EVENTS = [
        'subscription_updated',
        'subscription_cancelled',
        'subscription_expired',
        'subscription_paused',
        'subscription_unpaused',
        'subscription_resumed',
        'subscription_plan_changed',
    ];

    private string $deliveryStoreKey = '';

    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly WebhookAuditService $audit,
        private readonly RefundService $refunds,
        private readonly LemonSqueezyClient $client,
        private readonly PaymentEventRecorder $events,
        private readonly FreeSubscriptionService $freeSubscriptions,
        private readonly ProviderCancellationService $cancellations,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $secrets = LemonSqueezyStores::secrets();

        // Absence is never permission: the signature is the only authentication this
        // provider offers — it publishes no sender IP allowlist.
        if ($secrets === []) {
            Log::warning('lemon_squeezy.webhook_refused', ['reason' => 'signing_secret_missing']);

            return $this->unauthorized();
        }

        $raw = $request->getContent();
        $signature = trim((string) $request->header('X-Signature'));
        $matched = [];

        // The secret selects the store, which keeps the signature check ahead of the parse:
        // every configured store is tried over the fixed set, so a delivery from one store
        // can never be verified with another's secret. Two stanzas may hold the same secret
        // — the operator picks each webhook's secret — so every match is kept and the
        // payload decides between them.
        foreach ($secrets as $candidate => $candidateSecret) {
            if ($signature !== '' && hash_equals(hash_hmac('sha256', $raw, $candidateSecret), $signature)) {
                $matched[] = (string) $candidate;
            }
        }

        if ($matched === []) {
            Log::warning('lemon_squeezy.webhook_refused', ['reason' => 'signature_mismatch']);

            return $this->unauthorized();
        }

        $payload = json_decode($raw, true);

        if (! is_array($payload)) {
            return $this->refused('payload_unreadable');
        }

        $declaredStoreId = data_get($payload, 'data.attributes.store_id');
        // A non-scalar store id is a malformed delivery, not a store: reading it as a string
        // would throw and answer 500 with no audit row.
        $payloadStoreId = is_scalar($declaredStoreId) ? trim((string) $declaredStoreId) : '';

        if ($declaredStoreId !== null && ! is_scalar($declaredStoreId)) {
            return $this->refusedBeforeStore('store_id_unreadable', $matched);
        }

        $storeKey = $this->resolveDeliveryStore($matched, $payloadStoreId);

        // A payload that names a store must name one whose secret signed it. One that names
        // none is handled by the single matching store rather than refused: the provider does
        // not document the attribute on every resource it delivers.
        if ($storeKey === null) {
            return $this->refusedBeforeStore(
                count($matched) > 1 ? 'store_ambiguous' : 'store_mismatch',
                $matched,
            );
        }

        $this->deliveryStoreKey = $storeKey;

        if (App::isProduction() && ! $this->isLiveDelivery($payload)) {
            Log::warning('lemon_squeezy.webhook_refused', ['reason' => 'test_mode_in_production']);

            return $this->refused('test_mode_refused');
        }

        $eventName = strtolower(trim((string) data_get($payload, 'meta.event_name')));
        $resourceId = trim((string) data_get($payload, 'data.id'));

        // Every later read and every persist works on the stripped payload: the provider's
        // signed capability links may not reach an audit row, a transaction payload or the
        // intent metadata. The replay digest is computed after stripping too — the links
        // are re-signed per delivery, so a raw-body digest would let a redelivery whose
        // only difference is a fresh URL through as a new event.
        $payload = $this->withoutProviderLinks($payload);
        $auditId = $this->auditId($eventName, $resourceId, $payload);

        $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'received');

        if ($this->audit->wasProcessed(self::PROVIDER_CODE, $auditId)) {
            return $this->ok('replayed');
        }

        $attributes = data_get($payload, 'data.attributes');
        $attributes = is_array($attributes) ? $attributes : [];

        try {
            if (in_array($eventName, self::SUBSCRIPTION_STATE_EVENTS, true)) {
                return $this->subscriptionStateChanged($payload, $attributes, $auditId);
            }

            return match ($eventName) {
                'order_created' => $this->orderCreated($payload, $attributes, $auditId),
                'subscription_created' => $this->subscriptionCreated($payload, $attributes, $auditId),
                'subscription_payment_success' => $this->subscriptionPaymentSuccess($payload, $attributes, $auditId),
                'subscription_payment_recovered' => $this->recoveryObserved($payload, $auditId),
                'subscription_payment_failed' => $this->subscriptionPaymentFailed($payload, $attributes, $auditId),
                'dispute_created', 'dispute_resolved' => $this->disputeObserved($eventName, $payload, $attributes, $auditId),
                'subscription_payment_refunded', 'order_refunded' => $this->refundObserved($eventName, $payload, $attributes, $auditId),
                default => $this->eventIgnored($payload, $auditId),
            };
        } catch (Throwable $exception) {
            Log::error('lemon_squeezy.webhook_failed', [
                'event' => $eventName,
                'resource_id' => $resourceId,
                'exception' => $exception::class,
            ]);

            throw $exception;
        }
    }

    /**
     * @return array{settled:int, pending:int, alerted:int}
     */
    public function settleDeferredEvents(): array
    {
        $counts = ['settled' => 0, 'pending' => 0, 'alerted' => 0];
        $open = WebhookEvent::query()
            ->where('provider_id', $this->checkout->resolveProviderRow(self::PROVIDER_CODE)->getKey())
            ->where('status', WebhookEvent::STATUS_RECEIVED)
            ->whereNull('alerted_at');

        $deferred = (clone $open)
            ->where('retry_requested_at', '<=', now()->subMinutes(self::DEFERRED_AFTER_MINUTES))
            ->orderBy('retry_attempts')
            ->orderBy('id')
            ->limit(self::DEFERRED_BATCH)
            ->get();

        foreach ($deferred as $event) {
            $event->increment('retry_attempts');

            try {
                $this->settleDeferred($event);
            } catch (Throwable $exception) {
                report($exception);
            }

            if ($event->refresh()->status !== WebhookEvent::STATUS_RECEIVED) {
                $counts['settled']++;
            } elseif ((int) $event->getAttribute('retry_attempts') >= self::DEFERRED_MAX_ATTEMPTS) {
                $this->alertUnsettled($event, 'retries_exhausted');
                $counts['alerted']++;
            } else {
                $counts['pending']++;
            }
        }

        $failed = (clone $open)
            ->whereNull('retry_requested_at')
            ->whereBetween('created_at', [now()->subDays(self::FAILED_LOOKBACK_DAYS), now()->subHour()])
            ->limit(self::DEFERRED_BATCH)
            ->get();

        foreach ($failed as $event) {
            $this->alertUnsettled($event, 'handler_failed');
            $counts['alerted']++;
        }

        return $counts;
    }

    private function settleDeferred(WebhookEvent $event): void
    {
        $payload = $event->payload ?? [];
        $attributes = data_get($payload, 'data.attributes');
        $attributes = is_array($attributes) ? $attributes : [];
        $storeKey = $this->resolveDeliveryStore(
            array_map(strval(...), array_keys(LemonSqueezyStores::secrets())),
            trim((string) ($attributes['store_id'] ?? '')),
        );

        if ($storeKey === null) {
            return;
        }

        $this->deliveryStoreKey = $storeKey;
        $auditId = (string) $event->external_event_id;

        match (strtolower(trim((string) data_get($payload, 'meta.event_name')))) {
            'subscription_created' => $this->subscriptionCreated($payload, $attributes, $auditId),
            'subscription_payment_success' => $this->settleDeferredRenewal($payload, $attributes, $auditId),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function settleDeferredRenewal(array $payload, array $attributes, string $auditId): JsonResponse
    {
        $subscription = $this->resolveSubscription(trim((string) ($attributes['subscription_id'] ?? '')));

        if (! $subscription instanceof Subscription) {
            return $this->eventRefused($payload, $auditId, 'subscription_unmatched');
        }

        if (SubscriptionStatus::normalize($subscription->status)->isTerminal()) {
            return $this->refuseTerminalRenewal($payload, $auditId, $subscription);
        }

        return $this->settleRenewalPeriod(
            $subscription,
            $payload,
            $auditId,
            'renewal_recorded',
            $this->parseDate($attributes['created_at'] ?? null),
        );
    }

    private function alertUnsettled(WebhookEvent $event, string $reason): void
    {
        Log::error('billing.lemon_squeezy.webhook_unsettled', ['webhook_event_id' => $event->getKey(), 'reason' => $reason]);
        $this->events->record(
            PaymentEvent::WEBHOOK_UNSETTLED,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: self::PROVIDER_CODE,
            externalId: (string) $event->external_event_id,
            context: ['reason' => $reason, 'webhook_event_id' => $event->getKey()],
        );
        $event->forceFill(['alerted_at' => now()])->save();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function orderCreated(array $payload, array $attributes, string $auditId): JsonResponse
    {
        if (strtolower(trim((string) ($attributes['status'] ?? ''))) !== 'paid') {
            return $this->eventIgnored($payload, $auditId, 'order_not_paid');
        }

        $intent = $this->resolveBoundIntent($payload);

        if (! $intent instanceof PaymentIntent) {
            $reference = $this->externalReference($payload, $attributes);

            Log::error('lemon_squeezy.order_unmatched', [
                'event' => 'order_created',
                'reference' => $reference,
            ]);
            $this->events->record(
                PaymentEvent::ORDER_UNMATCHED,
                PaymentEvent::SEVERITY_ERROR,
                providerCode: self::PROVIDER_CODE,
                amountMinor: $this->minorValue($attributes['total'] ?? null),
                externalId: $reference,
                context: ['event' => 'order_created'],
            );

            return $this->eventRefused($payload, $auditId, 'intent_unmatched');
        }

        if (! $this->variantMatchesPlan($intent, trim((string) data_get($attributes, 'first_order_item.variant_id')))) {
            Log::error('lemon_squeezy.webhook_refused', [
                'reason' => 'variant_plan_mismatch',
                'intent' => $intent->public_id,
            ]);
            $this->markOrderRefused($intent, $payload, true);

            return $this->eventRefused($payload, $auditId, 'variant_mismatch', PaymentEvent::SEVERITY_ERROR, $intent);
        }

        if (! $this->chargedCurrencyMatchesIntent($attributes, $intent)) {
            Log::error('lemon_squeezy.order_currency_mismatch', [
                'intent_id' => $intent->getKey(),
                'intent_currency' => (string) $intent->currency,
                'payload_currency' => strtoupper(trim((string) ($attributes['currency'] ?? ''))),
            ]);
            $this->markOrderRefused($intent, $payload, true);

            return $this->eventRefused($payload, $auditId, 'currency_mismatch', PaymentEvent::SEVERITY_ERROR, $intent);
        }

        if (! $this->chargedAmountMatchesIntent($attributes, $intent)) {
            // The buyer's card was charged and this refusal is what withholds the plan, so
            // it is louder than the renewal discrepancy beside it, not quieter.
            Log::error('lemon_squeezy.webhook_refused', [
                'reason' => 'order_total_mismatch',
                'intent' => $intent->public_id,
            ]);
            $this->markOrderRefused($intent, $payload, true);

            return $this->eventRefused($payload, $auditId, 'amount_mismatch', PaymentEvent::SEVERITY_ERROR, $intent);
        }

        $externalId = $this->externalReference($payload, $attributes);

        if ($externalId === '') {
            return $this->eventRefused($payload, $auditId, 'missing_order_reference');
        }

        // One transaction and one lock scope: the charge row and the entitlement it
        // pays for are written together or not at all.
        DB::transaction(function () use ($intent, $externalId, $payload): void {
            $locked = PaymentIntent::query()
                ->with(['payment', 'plan', 'provider', 'user'])
                ->whereKey($intent->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->payment !== null) {
                Payment::query()->whereKey($locked->payment->getKey())->lockForUpdate()->first();
            }

            $this->markOrderRefused($locked, $payload, false);
            $confirmed = $this->checkout->confirmPaid($locked, $externalId, $this->checkout->safeProviderPayload($payload));
            $this->stampDeliveryStore($confirmed->payment);
            $this->checkout->syncProviderTransaction(
                $confirmed->load(['payment', 'provider']),
                self::PROVIDER_CODE,
                $externalId,
                'paid',
                $payload,
            );
        });

        $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

        return $this->ok('activated');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function markOrderRefused(PaymentIntent $intent, array $payload, bool $refused): void
    {
        $order = AuditTrace::of((string) data_get($payload, 'data.id'));

        DB::transaction(function () use ($intent, $order, $refused): void {
            $locked = PaymentIntent::query()->whereKey($intent->getKey())->lockForUpdate()->firstOrFail();
            $before = (array) data_get($locked->metadata, self::REFUSED_ORDERS, []);
            $after = [...array_values(array_diff($before, [$order])), ...($refused ? [$order] : [])];

            if ($after !== $before) {
                $locked->forceFill(['metadata' => array_merge($locked->metadata ?: [], [self::REFUSED_ORDERS => $after])])->save();
            }
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function orderWasRefused(PaymentIntent $intent, array $attributes): bool
    {
        $refused = (array) data_get($intent->metadata, self::REFUSED_ORDERS, []);
        $order = AuditTrace::of((string) ($attributes['order_id'] ?? ''));

        return $order !== ''
            ? in_array($order, $refused, true)
            : $refused !== [] && $intent->status !== 'paid';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function disputeObserved(string $eventName, array $payload, array $attributes, string $auditId): JsonResponse
    {
        $resourceId = trim((string) data_get($payload, 'data.id'));

        Log::error('lemon_squeezy.payment_dispute', ['event' => $eventName, 'resource_id' => $resourceId]);
        $this->events->record(
            PaymentEvent::PAYMENT_DISPUTE,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: self::PROVIDER_CODE,
            amountMinor: $this->minorValue($attributes['amount'] ?? null),
            externalId: $resourceId,
            context: ['event' => $eventName, 'order_id' => (string) ($attributes['order_id'] ?? '')],
        );
        $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

        return $this->ok('dispute_recorded');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function subscriptionCreated(array $payload, array $attributes, string $auditId): JsonResponse
    {
        $intent = $this->resolveBoundIntent($payload, ['pending', 'expired', 'paid']);

        if (! $intent instanceof PaymentIntent) {
            $reference = $this->externalReference($payload, $attributes);

            Log::error('lemon_squeezy.order_unmatched', [
                'event' => 'subscription_created',
                'reference' => $reference,
            ]);
            $this->events->record(
                PaymentEvent::ORDER_UNMATCHED,
                PaymentEvent::SEVERITY_ERROR,
                providerCode: self::PROVIDER_CODE,
                externalId: $reference,
                context: ['event' => 'subscription_created'],
            );

            return $this->eventRefused($payload, $auditId, 'intent_unmatched');
        }

        $orderRefused = $this->orderWasRefused($intent, $attributes);

        if (! $orderRefused && ! $this->variantMatchesPlan($intent, trim((string) ($attributes['variant_id'] ?? '')))) {
            if ($intent->status !== 'paid') {
                return $this->retryLater($auditId, 'order_not_settled_yet', [
                    'event' => 'subscription_created',
                    'intent' => $intent->public_id,
                ]);
            }

            Log::error('lemon_squeezy.webhook_refused', [
                'reason' => 'variant_plan_mismatch',
                'intent' => $intent->public_id,
            ]);

            return $this->eventRefused($payload, $auditId, 'variant_mismatch', PaymentEvent::SEVERITY_ERROR, $intent);
        }

        $providerSubscriptionId = trim((string) data_get($payload, 'data.id'));

        if ($providerSubscriptionId === '') {
            return $this->eventRefused($payload, $auditId, 'missing_subscription_id');
        }

        $heldFor = match (true) {
            data_get($intent->metadata, CheckoutService::DUPLICATE_PURCHASE) === true => Subscription::PROVIDER_DUPLICATE_REASON,
            data_get($intent->metadata, CheckoutService::CLOSED_ACCOUNT_CHARGE) === true => Subscription::PROVIDER_CLOSED_ACCOUNT_REASON,
            $orderRefused => Subscription::PROVIDER_UNLINKED_REASON,
            default => null,
        };

        if ($heldFor !== null) {
            return $this->holdSubscription($intent, $heldFor, $payload, $attributes, $auditId, $providerSubscriptionId);
        }

        $subscription = $intent->subscription;

        // The order confirmation owns activation; without it there is no local row to
        // hold the durable key, so the provider is asked to redeliver.
        if (! $subscription instanceof Subscription) {
            return $this->retryLater($auditId, 'subscription_not_activated_yet', [
                'event' => 'subscription_created',
                'provider_subscription_id' => $providerSubscriptionId,
                'intent' => $intent->public_id,
            ]);
        }

        $linked = null;

        $response = DB::transaction(function () use ($intent, $subscription, $payload, $attributes, $auditId, $providerSubscriptionId, &$linked): JsonResponse {
            $owner = User::withTrashed()->whereKey($subscription->user_id)->lockForUpdate()->first();
            $locked = Subscription::query()
                ->with(['user', 'plan'])
                ->whereKey($subscription->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $linked = trim((string) $locked->provider_subscription_id);

            // A key a row already holds is never written over: the hosted checkout stays usable
            // until it expires, so a second purchase can name the same intent.
            if ($linked !== '' && ! hash_equals($linked, $providerSubscriptionId)) {
                Log::warning('lemon_squeezy.webhook_refused', [
                    'reason' => 'subscription_already_linked',
                    'subscription_id' => $locked->getKey(),
                ]);

                return $this->refuseAndHold($intent, $locked, 'subscription_already_linked', $payload, $attributes, $auditId, $providerSubscriptionId);
            }

            // A row the provider already ended and O-111 gave back to the free grant has had its key
            // cleared; relinking it would let the provider end the grant a second time (QA-08).
            if ($linked === '' && $locked->plan?->code === FreeSubscriptionService::PLAN_CODE) {
                return $this->refuseAndHold($intent, $locked, 'subscription_returned_to_free', $payload, $attributes, $auditId, $providerSubscriptionId);
            }

            // A refund settled before this delivery is terminal here exactly as it is for the
            // state events: a late `subscription_created` may not link or revive it (ARCH-02).
            if ($locked->hasStatus(SubscriptionStatus::Refunded)) {
                return $linked === ''
                    ? $this->refuseAndHold($intent, $locked, 'subscription_refunded', $payload, $attributes, $auditId, $providerSubscriptionId)
                    : $this->eventRefused($payload, $auditId, 'subscription_refunded', subscription: $locked);
            }

            $unordered = $this->answerUnorderedProviderState(
                $locked,
                $payload,
                $attributes,
                $auditId,
                $this->mapProviderStatus($attributes)['status'] ?? null,
            );

            if ($unordered instanceof JsonResponse) {
                return $unordered;
            }

            $conflict = Subscription::query()
                ->where('provider_subscription_id', $providerSubscriptionId)
                ->whereKeyNot($locked->getKey())
                ->exists();

            if ($conflict) {
                Log::warning('lemon_squeezy.webhook_refused', ['reason' => 'provider_subscription_id_conflict']);

                return $this->eventRefused($payload, $auditId, 'subscription_id_conflict');
            }

            $customerId = trim((string) ($attributes['customer_id'] ?? ''));

            $observedVariantId = trim((string) ($attributes['variant_id'] ?? ''));

            $locked->forceFill([
                'provider_subscription_id' => $providerSubscriptionId,
                'provider_customer_id' => $customerId !== '' ? $customerId : null,
                'auto_renew' => true,
                // Which store sells this subscription, and which variant it renews on: a
                // cancellation, portal link or drift check made against the other store's
                // credentials or the moved price row answers for the wrong one.
                'store_key' => $this->deliveryStoreKey !== '' ? $this->deliveryStoreKey : $locked->store_key,
                'provider_variant_id' => $observedVariantId !== '' ? $observedVariantId : $locked->provider_variant_id,
            ])->save();

            $linked = $locked;

            // The link itself is kept whatever the status says — an unlinked row is orphaned
            // from the provider — but a status this platform cannot map is not allowed to
            // carry a period write with it, and the delivery stays on the triage surface.
            $statusMapped = $this->applyProviderStatus($locked, $attributes);

            if ($statusMapped) {
                $this->rememberProviderStateTime($locked, $attributes);
                $this->applyProviderPeriod($locked, $attributes);
            }

            if ($this->ownerMayNotRenew($owner)) {
                $this->cancellations->requestFor($locked);
            }

            if (! $statusMapped) {
                return $this->eventRefused($payload, $auditId, 'status_unmapped');
            }

            $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

            return $this->ok('subscription_linked');
        });

        // Provider I/O stays outside the row lock: the drift lookup waits up to the call timeout.
        if ($linked instanceof Subscription) {
            $this->applyStateRefusedBeforeLink($linked, $providerSubscriptionId);
            $this->reportPriceBindingDrift(
                $linked,
                $attributes,
                (int) $intent->amount_minor,
                (int) data_get($intent->metadata, 'campaign_discount_minor', 0),
            );
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function holdSubscription(PaymentIntent $intent, string $reason, array $payload, array $attributes, string $auditId, string $providerSubscriptionId): JsonResponse
    {
        return DB::transaction(function () use ($intent, $reason, $payload, $attributes, $auditId, $providerSubscriptionId): JsonResponse {
            User::query()->whereKey($intent->user_id)->lockForUpdate()->first();

            if (! Subscription::query()->where('provider_subscription_id', $providerSubscriptionId)->exists()) {
                $this->createHeldRow($intent, $reason, $attributes, $providerSubscriptionId);
            }

            $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

            return $this->ok(match ($reason) {
                Subscription::PROVIDER_DUPLICATE_REASON => 'duplicate_subscription_held',
                Subscription::PROVIDER_UNLINKED_REASON => 'refused_order_subscription_held',
                default => 'closed_account_subscription_held',
            });
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createHeldRow(PaymentIntent $intent, string $reason, array $attributes, string $providerSubscriptionId): void
    {
        $customerId = trim((string) ($attributes['customer_id'] ?? ''));
        $variantId = trim((string) ($attributes['variant_id'] ?? ''));
        $row = Subscription::query()->create([
            'user_id' => $intent->user_id,
            'plan_id' => $intent->plan_id,
            'status' => SubscriptionStatus::Cancelled->value,
            'source' => 'payment',
            'cancelled_at' => now(),
            'cancel_at_period_end' => $this->providerHasEnded($attributes),
            'cancellation_reason' => $reason,
            'auto_renew' => false,
            'price_currency' => strtoupper(trim((string) $intent->currency)) ?: null,
            'store_key' => $this->deliveryStoreKey !== '' ? $this->deliveryStoreKey : null,
            'provider_variant_id' => $variantId !== '' ? $variantId : null,
            'provider_subscription_id' => $providerSubscriptionId,
            'provider_customer_id' => $customerId !== '' ? $customerId : null,
        ]);

        $this->rememberProviderStateTime($row, $attributes);
        $this->cancellations->requestFor($row);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function refuseAndHold(PaymentIntent $intent, Subscription $linked, string $result, array $payload, array $attributes, string $auditId, string $providerSubscriptionId): JsonResponse
    {
        $existing = Subscription::query()->where('provider_subscription_id', $providerSubscriptionId)->first();

        if ($existing instanceof Subscription && $existing->isProviderHeld()) {
            $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, WebhookEvent::STATUS_REFUSED);

            return $this->ok($result);
        }

        if (! $existing instanceof Subscription) {
            $this->createHeldRow($intent, Subscription::PROVIDER_UNLINKED_REASON, $attributes, $providerSubscriptionId);
        }

        return $this->eventRefused($payload, $auditId, $result, $existing === null ? PaymentEvent::SEVERITY_ERROR : PaymentEvent::SEVERITY_WARNING, $intent, $linked);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function providerHasEnded(array $attributes): bool
    {
        $state = $this->mapProviderStatus($attributes);

        return $state !== null
            && ($state['cancel_at_period_end'] || ($state['status'] === SubscriptionStatus::Expired && ! ($state['suspended'] ?? false)));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function subscriptionStateChanged(array $payload, array $attributes, string $auditId): JsonResponse
    {
        $subscription = $this->resolveSubscription(trim((string) data_get($payload, 'data.id')));

        if (! $subscription instanceof Subscription) {
            return $this->eventRefused($payload, $auditId, 'subscription_unmatched');
        }

        $ended = false;

        // One locked row for the ordering guard and the three writes: the granular event and
        // the `subscription_updated` beside it cannot both read the same access-granting state.
        $response = DB::transaction(function () use ($subscription, $payload, $attributes, $auditId, &$ended): JsonResponse {
            $owner = User::withTrashed()->whereKey($subscription->user_id)->lockForUpdate()->first();
            $locked = Subscription::query()
                ->with(['user', 'plan'])
                ->whereKey($subscription->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $unordered = $this->answerUnorderedProviderState(
                $locked,
                $payload,
                $attributes,
                $auditId,
                $this->mapProviderStatus($attributes)['status'] ?? null,
            );

            if ($unordered instanceof JsonResponse) {
                return $unordered;
            }

            // A refund is terminal: it cancels at the provider, and the `cancelled` event that
            // follows maps to an access-granting state, so nothing the provider sends is written
            // onto a refunded row (SEC-01).
            if ($locked->hasStatus(SubscriptionStatus::Refunded)) {
                return $this->eventRefused($payload, $auditId, 'subscription_refunded', subscription: $locked);
            }

            if ($locked->isProviderHeld()) {
                $locked->forceFill(['cancel_at_period_end' => $this->providerHasEnded($attributes)])->save();
                $this->rememberProviderStateTime($locked, $attributes);
                $this->cancelWhenOwnerMayNotRenew($owner, $locked, $attributes);
                $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

                return $this->ok('held_subscription_synced');
            }

            $grantedAccess = SubscriptionStatus::normalize($locked->status)->grantsAccess();

            if (! $this->applyProviderStatus($locked, $attributes)) {
                return $this->eventRefused($payload, $auditId, 'status_unmapped');
            }

            $this->rememberProviderStateTime($locked, $attributes);
            $this->applyProviderPeriod($locked, $attributes);
            $this->reportVariantDrift($locked, $attributes);
            $this->cancelWhenOwnerMayNotRenew($owner, $locked, $attributes);

            $ended = $grantedAccess && ! SubscriptionStatus::normalize($locked->status)->grantsAccess();

            $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

            return $this->ok('subscription_synced');
        });

        // Only the crossing is announced, once the row is committed: the second of the pair
        // to arrive already reads the ended state, so the subscriber is told once.
        if ($ended) {
            $this->notifySubscriptionEnded($subscription);
            $this->restoreFreeGrant($subscription);
        }

        return $response;
    }

    private function applyStateRefusedBeforeLink(Subscription $subscription, string $providerSubscriptionId): void
    {
        if (! $this->stateWasRefused($providerSubscriptionId)) {
            return;
        }

        $state = $this->storeClient()->subscriptionState($providerSubscriptionId, self::WEBHOOK_PROVIDER_CALL_TIMEOUT);

        if (! $state['ok']) {
            $context = ['reason' => 'state_unread_after_refusal', 'error' => $state['error']];

            Log::error('lemon_squeezy.provider_state_unordered', ['subscription_id' => $subscription->getKey(), ...$context]);
            $this->events->record(
                PaymentEvent::PROVIDER_STATE_UNORDERED,
                PaymentEvent::SEVERITY_ERROR,
                providerCode: self::PROVIDER_CODE,
                subscription: $subscription,
                context: $context,
            );

            return;
        }

        $this->subscriptionStateChanged(
            [
                'meta' => ['event_name' => 'subscription_state_read'],
                'data' => ['type' => 'subscriptions', 'id' => $providerSubscriptionId, 'attributes' => $state['attributes']],
            ],
            $state['attributes'],
            $this->replayKey('subscription_state_read', $providerSubscriptionId),
        );
    }

    private function stateWasRefused(string $providerSubscriptionId): bool
    {
        return WebhookEvent::query()
            ->where('provider_id', $this->checkout->resolveProviderRow(self::PROVIDER_CODE)->getKey())
            ->where('status', WebhookEvent::STATUS_REFUSED)
            ->where(function ($events) use ($providerSubscriptionId): void {
                foreach (self::SUBSCRIPTION_STATE_EVENTS as $eventName) {
                    $prefix = $this->replayKey($eventName, $providerSubscriptionId).':';
                    $events->orWhereRaw("external_event_id LIKE ? ESCAPE '!'", [$this->escapeLike($prefix).'%']);
                }
            })
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function cancelWhenOwnerMayNotRenew(?User $owner, Subscription $subscription, array $attributes): void
    {
        $state = $this->mapProviderStatus($attributes);
        $renews = $state !== null && $state['status']->grantsAccess() && ! $state['cancel_at_period_end'];

        if ($renews && $this->ownerMayNotRenew($owner)) {
            $this->cancellations->requestFor($subscription);
        }
    }

    private function ownerMayNotRenew(?User $owner): bool
    {
        return $owner instanceof User && ($owner->trashed() || $owner->isBanned());
    }

    /**
     * The account returns to whatever is left of its one free grant at the moment the
     * provider closes the paid period, not at the subscriber's next visit (O-77). Nothing
     * here decides anything: `restore()` re-opens only a grant this account already holds
     * and refuses every row it may not re-open, so this moves the restore off the login
     * path without handing a first grant to an account the login path never reached. The
     * sibling paths reaching the same state: a settled refund restores it here too and a
     * released organization seat already did (`SeatService::release()`), while an
     * administrator's revocation and a period that simply lapses have no writer to hook
     * and stay on the login-time restore (retro-07).
     *
     * A failure may never fail the delivery — the provider would redeliver an event this
     * platform has already applied — so it is logged and swallowed.
     */
    private function restoreFreeGrant(Subscription $subscription): void
    {
        $user = $subscription->loadMissing('user')->user;

        if (! $user instanceof User) {
            return;
        }

        try {
            $this->freeSubscriptions->restore($user);
        } catch (Throwable $exception) {
            Log::warning('lemon_squeezy.free_grant_restore_failed', [
                'subscription_id' => $subscription->getKey(),
                'user_id' => $user->getKey(),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * A plan changed in the provider's dashboard moves the variant without moving the
     * entitlement this platform grants. Granting a different plan from a webhook is an
     * owner decision, so the pair is reported and never resolved here.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function reportVariantDrift(Subscription $subscription, array $attributes): void
    {
        $observed = trim((string) ($attributes['variant_id'] ?? ''));
        // The subscription's own variant, because the plan's price row moves to the other
        // store at a price change and every grandfathered row would otherwise report drift
        // on every state event, burying the real one.
        $configured = trim((string) $subscription->provider_variant_id);

        if ($configured === '') {
            $configured = trim((string) PlanProviderPrice::forPlan(
                (int) ($subscription->plan?->getKey() ?? 0),
                self::PROVIDER_CODE,
            )?->provider_variant_id);
        }

        if ($observed === '' || $configured === '' || hash_equals($configured, $observed)) {
            return;
        }

        Log::warning('lemon_squeezy.subscription_variant_drift', [
            'subscription_id' => $subscription->getKey(),
            'plan_id' => $subscription->plan?->getKey(),
            'configured_variant_id' => $configured,
            'observed_variant_id' => $observed,
        ]);
    }

    /**
     * `custom_price` sets the first charge, but the subscription item still names the
     * variant's own price record, and that record is what the provider bills next period.
     * The offer publishes that the renewal takes the same amount again, so a binding that
     * names a different figure is reported the day the subscription is created instead of a
     * period later, when the first wrong charge has already been taken.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function reportPriceBindingDrift(Subscription $subscription, array $attributes, int $chargedMinor, int $campaignDiscountMinor = 0): void
    {
        $priceId = trim((string) data_get($attributes, 'first_subscription_item.price_id'));

        // Silence is not verification. Each of these paths used to return without a word,
        // which is indistinguishable from a bound price that matches.
        if ($priceId === '' || $chargedMinor <= 0 || ! $this->storeClient()->isConfigured()) {
            Log::warning('billing.lemon_squeezy.price_binding_unverified', [
                'subscription_id' => $subscription->getKey(),
                'price_id' => $priceId,
                'store_key' => $this->storeClient()->storeKey(),
                'reason' => $priceId === ''
                    ? 'price_id_missing'
                    : ($chargedMinor <= 0 ? 'charge_unreadable' : 'provider_config_missing'),
            ]);

            return;
        }

        $response = $this->storeClient()->priceUnitAmountMinor($priceId, self::WEBHOOK_PROVIDER_CALL_TIMEOUT);

        if (! $response['ok']) {
            Log::warning('billing.lemon_squeezy.price_binding_unverified', [
                'subscription_id' => $subscription->getKey(),
                'price_id' => $priceId,
                'store_key' => $this->storeClient()->storeKey(),
                'reason' => $response['error'],
            ]);

            return;
        }

        // A campaign-priced order is charged the bound price less the campaign's own amount, so
        // the expectation moves with it while one is bound; every other divergence still errors.
        // On this rail a campaign may instead cancel the rail's own markup, leaving the charge
        // equal to the bound price: the buyer pays what renews, which is the condition this
        // detector exists to assert, so it verifies on either figure.
        $boundMinor = (int) $response['unit_price_minor'];
        $expectedMinor = $boundMinor - max(0, $campaignDiscountMinor);

        if ($expectedMinor === $chargedMinor || $boundMinor === $chargedMinor) {
            // `LOG_LEVEL` is `warning` in production, so this is the lowest level a
            // verification can be recorded at and still survive; a silent success would
            // leave the first order on a new store unprovable.
            Log::warning('billing.lemon_squeezy.price_binding_verified', [
                'subscription_id' => $subscription->getKey(),
                'plan_id' => $subscription->plan?->getKey(),
                'price_id' => $priceId,
                'store_key' => $this->storeClient()->storeKey(),
                'charged_minor' => $chargedMinor,
                'campaign_discount_minor' => max(0, $campaignDiscountMinor),
                'renews_on_minor' => $boundMinor,
            ]);

            return;
        }

        Log::error('billing.lemon_squeezy.price_binding_drift', [
            'subscription_id' => $subscription->getKey(),
            'plan_id' => $subscription->plan?->getKey(),
            'price_id' => $priceId,
            'store_key' => $this->storeClient()->storeKey(),
            'charged_minor' => $chargedMinor,
            'campaign_discount_minor' => max(0, $campaignDiscountMinor),
            'expected_minor' => $expectedMinor,
            'renews_on_minor' => $boundMinor,
        ]);
        $this->events->record(
            PaymentEvent::PRICE_BINDING_DRIFT,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: self::PROVIDER_CODE,
            subscription: $subscription,
            amountMinor: $chargedMinor,
            externalId: $priceId,
            context: [
                'plan_id' => $subscription->plan?->getKey(),
                'campaign_discount_minor' => max(0, $campaignDiscountMinor),
                'expected_minor' => $expectedMinor,
                'renews_on_minor' => $boundMinor,
            ],
        );
    }

    /**
     * An event this rail does not act on is still an answered delivery, and it is recorded
     * as such. Leaving it at `received` would make it indistinguishable from a handler that
     * refused or died, and the admin triage surface counts exactly those: a store with
     * `customer_updated` enabled would pin that badge on forever and teach operators to
     * ignore the one delivery that mattered.
     *
     * @param  array<string, mixed>  $payload
     */
    private function eventIgnored(array $payload, string $auditId, string $result = 'event_ignored'): JsonResponse
    {
        $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, WebhookEvent::STATUS_IGNORED);

        return $this->ok($result);
    }

    /**
     * A refusal an operator has to see. The delivery is answered so the provider stops
     * retrying, but `refused` stays outside {@see WebhookEvent::SETTLED_STATUSES}: the
     * triage badge keeps counting it, and it is no longer read as a handler that died.
     *
     * @param  array<string, mixed>  $payload
     */
    private function eventRefused(
        array $payload,
        string $auditId,
        string $result,
        string $severity = PaymentEvent::SEVERITY_WARNING,
        ?PaymentIntent $intent = null,
        ?Subscription $subscription = null,
    ): JsonResponse {
        $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, WebhookEvent::STATUS_REFUSED);
        $this->events->record(
            PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY,
            $severity,
            providerCode: self::PROVIDER_CODE,
            intent: $intent,
            subscription: $subscription,
            externalId: $auditId,
            context: ['reason' => $result],
        );

        return $this->ok($result);
    }

    /**
     * A recovery is recorded as observed and nothing more. The provider always sends
     * `subscription_payment_success` beside it for the same invoice, and that is the one
     * delivery allowed to record the charge: settling one invoice from two events would
     * leave the second competing over a period the first already advanced.
     *
     * @param  array<string, mixed>  $payload
     */
    private function recoveryObserved(array $payload, string $auditId): JsonResponse
    {
        $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

        return $this->ok('recovery_observed');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function subscriptionPaymentSuccess(array $payload, array $attributes, string $auditId): JsonResponse
    {
        // Only an explicit renewal creates a payment row. `initial` is the charge
        // order_created already recorded, and any other reason grants nothing.
        if (strtolower(trim((string) ($attributes['billing_reason'] ?? ''))) !== 'renewal') {
            return $this->eventIgnored($payload, $auditId, 'billing_reason_not_renewal');
        }

        $subscription = $this->resolveSubscription(trim((string) ($attributes['subscription_id'] ?? '')));

        if (! $subscription instanceof Subscription) {
            return $this->eventRefused($payload, $auditId, 'subscription_unmatched');
        }

        // A refunded, cancelled or expired row was already returned to the free plan, so
        // recording a renewal against it would activate the free plan as a paid one. The
        // charge is left visible in the audit row instead of written to a dead subscription.
        // A suspension is the exception: the provider recovers it with exactly this charge.
        $duplicate = $subscription->isProviderHeld();
        $terminal = ! $duplicate && SubscriptionStatus::normalize($subscription->status)->isTerminal();

        if ($terminal && ! $this->recoversSuspension($subscription, $attributes)) {
            Log::warning('lemon_squeezy.webhook_refused', [
                'reason' => 'subscription_terminal',
                'subscription_id' => $subscription->getKey(),
                'status' => $subscription->statusValue(),
            ]);

            return $this->refuseTerminalRenewal($payload, $auditId, $subscription);
        }

        // Same unit as the first charge's `amount_minor`, or every renewal is a discrepancy.
        $total = $this->platformAmountMinor($attributes) ?? 0;
        $user = $subscription->user;
        $plan = $subscription->plan;

        if ($total <= 0 || $plan === null || $user === null) {
            Log::warning('lemon_squeezy.webhook_refused', ['reason' => 'renewal_context_incomplete']);

            return $this->eventRefused(
                $payload,
                $auditId,
                'renewal_context_incomplete',
                $user === null ? PaymentEvent::SEVERITY_ERROR : PaymentEvent::SEVERITY_WARNING,
                subscription: $subscription,
            );
        }

        $externalId = $this->externalReference($payload, $attributes);

        if ($externalId === '') {
            return $this->eventRefused($payload, $auditId, 'renewal_reference_missing');
        }

        $declaredCurrency = strtoupper(trim((string) ($attributes['currency'] ?? '')));

        // A currency this platform does not hold cannot be recorded in any unit, so it is
        // the one renewal case refused. Everything else records: the provider has already
        // charged the card, and refusing would end the subscriber's access while they pay.
        if ($declaredCurrency !== '' && ! in_array($declaredCurrency, PlanProviderPrice::CURRENCIES, true)) {
            Log::error('lemon_squeezy.renewal_currency_unreadable', [
                'subscription_id' => $subscription->getKey(),
                'payload_currency' => $declaredCurrency,
            ]);

            return $this->eventRefused($payload, $auditId, 'renewal_currency_unreadable', PaymentEvent::SEVERITY_ERROR, subscription: $subscription);
        }

        if (! $duplicate) {
            $this->reportRenewalCurrencyUnexpected($subscription, $declaredCurrency, $total, $externalId);
            $this->reportRenewalAmountDiscrepancy($subscription, $attributes, $total, $externalId);
        }

        $recorded = $this->recordRenewalCharge($subscription, $user, $plan, $total, $externalId, $payload, $terminal ? $attributes : null);

        if ($recorded === null) {
            return $this->refuseTerminalRenewal($payload, $auditId, $subscription->refresh());
        }

        if ($duplicate) {
            if ($recorded) {
                $this->reportDuplicateCharge($subscription, $total, $externalId);
            }

            $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

            return $this->ok('duplicate_charge_recorded');
        }

        return $this->settleRenewalPeriod(
            $subscription,
            $payload,
            $auditId,
            $recorded ? 'renewal_recorded' : 'renewal_already_recorded',
            $this->parseDate($attributes['created_at'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function refuseTerminalRenewal(array $payload, string $auditId, Subscription $subscription): JsonResponse
    {
        return $this->eventRefused(
            $payload,
            $auditId,
            'subscription_terminal',
            $subscription->user === null || $subscription->hasStatus(SubscriptionStatus::Refunded)
                ? PaymentEvent::SEVERITY_ERROR
                : PaymentEvent::SEVERITY_WARNING,
            subscription: $subscription,
        );
    }

    private function reportDuplicateCharge(Subscription $subscription, int $total, string $externalId): void
    {
        Log::error('billing.lemon_squeezy.duplicate_subscription_charged', [
            'subscription_id' => $subscription->getKey(),
            'external_id' => $externalId,
        ]);
        $this->events->record(
            PaymentEvent::DUPLICATE_SUBSCRIPTION_CHARGED,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: self::PROVIDER_CODE,
            payment: $this->findRenewalIntent($externalId)?->payment,
            subscription: $subscription,
            amountMinor: $total,
            externalId: $externalId,
        );
    }

    /**
     * The charge and the entitlement it buys are one write. The guard is a confirmed
     * payment, never a transaction row: a retry after a mid-failure must be able to finish
     * the grant instead of answering "already recorded" over a pending intent.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $recovery  the invoice attributes when the charge lifts a suspension
     * @return bool|null true when this delivery is what recorded the charge, null when the suspension may not be lifted
     */
    private function recordRenewalCharge(
        Subscription $subscription,
        User $user,
        Plan $plan,
        int $total,
        string $externalId,
        array $payload,
        ?array $recovery = null,
    ): ?bool {
        return DB::transaction(function () use ($subscription, $user, $plan, $total, $externalId, $payload, $recovery): ?bool {
            User::query()->whereKey($subscription->user_id)->lockForUpdate()->first();
            if ($recovery !== null && ! $this->liftSuspension($subscription, $recovery)) {
                return null;
            }

            $existing = $this->findRenewalIntent($externalId);

            if ($existing instanceof PaymentIntent) {
                $intent = PaymentIntent::query()
                    ->with(['payment', 'plan', 'provider', 'user'])
                    ->whereKey($existing->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $payment = $intent->payment !== null
                    ? Payment::query()->whereKey($intent->payment->getKey())->lockForUpdate()->first()
                    : null;

                if ($intent->status === 'paid' && $payment?->status === PaymentStatus::Paid) {
                    return false;
                }
            } else {
                $intent = $this->checkout->createProviderOriginIntent(
                    $user,
                    $plan,
                    self::PROVIDER_CODE,
                    $total,
                    ['subscription_id' => (string) $subscription->provider_subscription_id],
                    $externalId,
                    null,
                    true,
                    $subscription,
                    $this->renewalCurrency($subscription, $payload),
                );
            }

            $confirmed = $this->checkout->confirmPaid($intent, $externalId, $this->checkout->safeProviderPayload($payload));
            $this->stampDeliveryStore($confirmed->payment);
            $this->checkout->syncProviderTransaction(
                $confirmed->load(['payment', 'provider']),
                self::PROVIDER_CODE,
                $externalId,
                'paid',
                $payload,
            );

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function liftSuspension(Subscription $subscription, array $attributes): bool
    {
        $locked = Subscription::query()->whereKey($subscription->getKey())->lockForUpdate()->first();

        if (! $locked instanceof Subscription) {
            return false;
        }

        if (SubscriptionStatus::normalize($locked->status)->grantsAccess()) {
            return true;
        }

        return $this->recoversSuspension($locked, $attributes)
            && $this->applyProviderStatus($locked, ['status' => 'active']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function recoversSuspension(Subscription $subscription, array $attributes): bool
    {
        if (! $subscription->hasStatus(SubscriptionStatus::Expired)
            || $subscription->cancellation_reason !== Subscription::PROVIDER_SUSPENDED_REASON) {
            return false;
        }

        $paidAt = $this->parseDate($attributes['updated_at'] ?? null) ?? $this->parseDate($attributes['created_at'] ?? null);
        $suspendedAt = $subscription->provider_state_updated_at;

        // A charge older than the suspension, or one that cannot be ordered, never widens access (retro-11).
        return $paidAt !== null && $suspendedAt !== null && ! $paidAt->lessThan($suspendedAt);
    }

    /**
     * The renewal invoice carries no period of its own. The paired `subscription_updated`
     * usually has it; when it has not arrived the provider is asked directly, and an event
     * whose period end cannot be resolved is left unprocessed rather than closed over a
     * stale date the subscriber's access expires on.
     *
     * @param  array<string, mixed>  $payload
     */
    private function settleRenewalPeriod(
        Subscription $subscription,
        array $payload,
        string $auditId,
        string $result,
        ?Carbon $issuedAt,
    ): JsonResponse {
        $fresh = $subscription->fresh();

        if (! $this->applyStoredRenewalPeriod($fresh, $issuedAt) && ! $this->refreshPeriodFromProvider($fresh)) {
            return $this->retryLater($auditId, 'renewal_period_unresolved', [
                'event' => 'subscription_payment_success',
                'subscription_id' => $subscription->getKey(),
                'provider_subscription_id' => (string) $subscription->provider_subscription_id,
            ]);
        }

        $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

        return $this->ok($result);
    }

    private function refreshPeriodFromProvider(?Subscription $subscription): bool
    {
        if (! $subscription instanceof Subscription) {
            return false;
        }

        // Short on purpose: this runs while the provider's delivery is still open, and a
        // slow answer must become a `503` the provider retries rather than a timed-out
        // delivery plus a redelivery of the same charge.
        $response = $this->storeClient()->subscriptionRenewsAt(
            (string) $subscription->provider_subscription_id,
            self::WEBHOOK_PROVIDER_CALL_TIMEOUT,
        );
        $renewsAt = $response['ok'] ? $this->parseDate($response['renews_at']) : null;

        if ($renewsAt === null || ! $renewsAt->isFuture()) {
            return false;
        }

        return $this->writeProviderPeriodUnderLock($subscription, static fn (): array => [
            'renews_at' => $renewsAt,
            'current_period_ends_at' => $renewsAt,
            'ends_at' => $renewsAt,
        ]);
    }

    /**
     * The provider charged whatever it charged and the money is recorded either way, but a
     * renewal that does not match what this subscription was last charged is a discrepancy
     * an operator has to see. Recorded at `error` rather than `warning` because the offer
     * publishes that the renewal takes the same amount again: below `error` a production
     * `LOG_LEVEL` drops the only signal that the published promise broke.
     *
     * The comparison carries the same one-cent tolerance as the intent assertion. The
     * provider bills in whole US cents and reports the store currency back through its own
     * rate, so an exact match never holds on a UZS store: the first live renewal charged
     * 9 601 321 against 9 600 000 and raised this alarm on a healthy cycle.
     *
     * @param  array<string, mixed>  $attributes
     */
    /**
     * The subscription's own `price_currency` is the expectation; the payload is the fact.
     * A difference is an operator's problem rather than the subscriber's, so it alerts and
     * the charge is still recorded and the period still extended.
     */
    private function reportRenewalCurrencyUnexpected(
        Subscription $subscription,
        string $declaredCurrency,
        int $total,
        string $externalId,
    ): void {
        $expected = strtoupper(trim((string) $subscription->price_currency));

        if ($declaredCurrency === '' || $expected === '' || $declaredCurrency === $expected) {
            return;
        }

        Log::error('billing.lemon_squeezy.renewal_currency_unexpected', [
            'subscription_id' => $subscription->getKey(),
            'expected_currency' => $expected,
            'payload_currency' => $declaredCurrency,
            'amount_minor' => $total,
            'external_id' => $externalId,
        ]);
        $this->events->record(
            PaymentEvent::RENEWAL_CURRENCY_UNEXPECTED,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: self::PROVIDER_CODE,
            subscription: $subscription,
            amountMinor: $total,
            externalId: $externalId,
            context: [
                'expected_currency' => $expected,
                'payload_currency' => $declaredCurrency,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reportRenewalAmountDiscrepancy(Subscription $subscription, array $attributes, int $total, string $externalId): void
    {
        $declared = strtoupper(trim((string) ($attributes['currency'] ?? '')));
        $latest = Payment::query()
            ->where('subscription_id', $subscription->getKey())
            ->where('status', PaymentStatus::Paid->value)
            ->latest('id')
            ->first(['currency']);

        // Comparing a dollar renewal against a soum charge would report every healthy
        // grandfathered cycle; the currency mismatch has its own alert (§5d).
        if ($declared !== '' && $latest instanceof Payment && strtoupper(trim((string) $latest->currency)) !== $declared) {
            return;
        }

        $expected = (int) Payment::query()
            ->where('subscription_id', $subscription->getKey())
            ->where('status', PaymentStatus::Paid->value)
            ->latest('id')
            ->value('amount_minor');

        if ($expected <= 0) {
            return;
        }

        $tolerance = min($this->oneCentToleranceMinor($attributes), max(1, intdiv($expected, 100)));

        if (abs($total - $expected) <= $tolerance) {
            return;
        }

        $this->events->record(
            PaymentEvent::RENEWAL_AMOUNT_DISCREPANCY,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: self::PROVIDER_CODE,
            subscription: $subscription,
            amountMinor: $total,
            externalId: $externalId,
            context: ['expected_minor' => $expected, 'tolerance_minor' => $tolerance],
        );
        Log::error('billing.lemon_squeezy.renewal_amount_discrepancy', [
            'subscription_id' => $subscription->getKey(),
            'invoice' => $externalId,
            'expected_minor' => $expected,
            'charged_minor' => $total,
            // Zero means the payload claimed no readable conversion rate, so the bar was an
            // exact match; without it a repricing and an unreadable rate read alike.
            'tolerance_minor' => $tolerance,
        ]);
    }

    private function findRenewalIntent(string $externalId): ?PaymentIntent
    {
        return PaymentIntent::query()
            ->with(['payment', 'plan', 'provider', 'user'])
            ->where('provider_id', $this->checkout->resolveProviderRow(self::PROVIDER_CODE)->getKey())
            ->where('metadata->merchant_reference', $externalId)
            ->latest('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function subscriptionPaymentFailed(array $payload, array $attributes, string $auditId): JsonResponse
    {
        $subscription = $this->resolveSubscription(trim((string) ($attributes['subscription_id'] ?? '')));

        if (! $subscription instanceof Subscription) {
            return $this->eventRefused($payload, $auditId, 'subscription_unmatched');
        }

        if ($subscription->isProviderHeld()) {
            return $this->eventIgnored($payload, $auditId, 'held_subscription');
        }

        // A terminal row was already returned to the free plan, and `past_due` grants
        // access, so a resent or late failure would re-open a cancelled, expired or
        // refunded subscription that nothing else ever moves back. The read and the write
        // share one locked row with the state events, or a terminal commit landing between
        // them is overwritten.
        $refusal = DB::transaction(function () use ($subscription, $payload, $attributes, $auditId): ?JsonResponse {
            User::query()->whereKey($subscription->user_id)->lockForUpdate()->first();
            $locked = Subscription::query()
                ->with(['user', 'plan'])
                ->whereKey($subscription->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (SubscriptionStatus::normalize($locked->status)->isTerminal()) {
                Log::warning('lemon_squeezy.webhook_refused', [
                    'reason' => 'subscription_terminal',
                    'subscription_id' => $locked->getKey(),
                    'status' => $locked->statusValue(),
                ]);

                return $this->eventRefused($payload, $auditId, 'subscription_terminal');
            }

            $unordered = $this->answerUnorderedProviderState($locked, $payload, $attributes, $auditId, SubscriptionStatus::PastDue);

            if ($unordered instanceof JsonResponse) {
                return $unordered;
            }

            // The dunning window is not a lapse: access continues while the provider retries.
            // This body is an invoice's, so its timestamp may not become the subscription-state
            // clock `applyStoredRenewalPeriod()` orders an invoice against: written here, the
            // recovered payment of this same invoice would be ordered against its own failure
            // and settle the renewal from the date that failure left behind.
            $locked->forceFill(['status' => SubscriptionStatus::PastDue->value])->save();

            return null;
        });

        if ($refusal instanceof JsonResponse) {
            return $refusal;
        }

        $subscription->refresh();

        $invoiceId = trim((string) data_get($payload, 'data.id'));
        $alreadyNotified = $this->renewalFailureAlreadyNotified($subscription, $invoiceId);

        if ($alreadyNotified) {
            Log::info('billing.lemon_squeezy.renewal_failure_already_notified', [
                'subscription_id' => $subscription->getKey(),
                'invoice' => $invoiceId,
            ]);
        } else {
            // In-app only by owner decision (O-41): the provider already e-mails the
            // customer through its own retry cycle.
            $this->notifyRenewalFailed($subscription);
        }

        $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

        return $this->ok($alreadyNotified ? 'past_due_already_notified' : 'past_due_recorded');
    }

    private function renewalFailureAlreadyNotified(Subscription $subscription, string $invoiceId): bool
    {
        $providerSubscriptionId = trim((string) $subscription->provider_subscription_id);

        if ($invoiceId === '' || $providerSubscriptionId === '') {
            return false;
        }

        $prefix = $this->replayKey('subscription_payment_failed', $invoiceId).':';

        return WebhookEvent::query()
            ->where('provider_id', $this->checkout->resolveProviderRow(self::PROVIDER_CODE)->getKey())
            ->where('status', WebhookEvent::STATUS_PROCESSED)
            ->whereRaw("external_event_id LIKE ? ESCAPE '!'", [$this->escapeLike($prefix).'%'])
            ->get(['id', 'payload'])
            ->contains(fn (WebhookEvent $event): bool => trim((string) data_get($event->payload, 'data.attributes.subscription_id')) === $providerSubscriptionId);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * The money and, when the refund covers the whole charge, the access it bought (O-62).
     * A partial refund and a refunded renewal cycle both leave the subscription exactly as
     * it was; `RefundService` owns which of the two a movement is.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function refundObserved(string $eventName, array $payload, array $attributes, string $auditId): JsonResponse
    {
        $resourceId = trim((string) data_get($payload, 'data.id'));
        $charge = $this->resolveChargeTransaction($payload, $attributes);
        $payment = $charge?->payment;

        // Never guessed at: an unmatched refund is recorded `refused`, which keeps it off
        // the settled set and in front of reconciliation instead of marked handled.
        if (! $charge instanceof PaymentTransaction || ! $payment instanceof Payment) {
            Log::error('lemon_squeezy.refund_unmatched', [
                'event' => $eventName,
                'resource_id' => $resourceId,
            ]);
            $this->events->record(
                PaymentEvent::REFUND_UNMATCHED,
                PaymentEvent::SEVERITY_ERROR,
                providerCode: self::PROVIDER_CODE,
                amountMinor: $this->minorValue($attributes['refunded_amount'] ?? null),
                externalId: $resourceId,
                context: ['event' => $eventName],
            );

            return $this->eventRefused($payload, $auditId, 'refund_unmatched');
        }

        $reportedMinor = $this->refundedAmountMinor($attributes, $payment);

        if ($reportedMinor <= 0) {
            Log::warning('lemon_squeezy.refund_amount_unreadable', [
                'event' => $eventName,
                'resource_id' => $resourceId,
                'payment_id' => $payment->getKey(),
            ]);

            return $this->eventRefused($payload, $auditId, 'refund_amount_unreadable');
        }

        $customerId = trim((string) ($attributes['customer_id'] ?? ''));
        $ownerId = trim((string) $payment->subscription?->provider_customer_id);

        // The resolver matches on the provider's `(type, id)` alone, so the customer the
        // payload names is checked against the subscription owner before any ledger write.
        if ($ownerId !== '' && ($customerId === '' || ! hash_equals($ownerId, $customerId))) {
            Log::error('lemon_squeezy.webhook_refused', [
                'reason' => 'refund_owner_mismatch',
                'event' => $eventName,
                'payment_id' => $payment->getKey(),
            ]);

            return $this->eventRefused(
                $payload,
                $auditId,
                'refund_owner_mismatch',
                PaymentEvent::SEVERITY_ERROR,
                subscription: $payment->subscription,
            );
        }

        // `refunded_amount` is the order's running total, not this event's movement, so a
        // second partial refund reports the whole sum again. Only the delta is money that
        // moved since the last recorded refund.
        $deltaMinor = $reportedMinor - $this->settledRefundMinor($payment);

        if ($deltaMinor <= 0) {
            Log::info('billing.lemon_squeezy.refund_already_settled', [
                'event' => $eventName,
                'payment_id' => $payment->getKey(),
                'reported_minor' => $reportedMinor,
            ]);

            $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

            return $this->ok('refund_already_settled');
        }

        // The cumulative total goes in, not `$deltaMinor`: the delta above is read outside
        // the payment row lock, so only the recorder can subtract what is already settled
        // without a concurrent delivery measuring against the same stale sum.
        //
        // Prefixed and carrying the cumulative total: `(provider_id, external_id)` and the
        // idempotency key are both unique, so an identical resend collapses onto the same
        // row while a genuinely new partial refund of the same order gets its own.
        $recorded = $this->refunds->recordProviderInitiatedRefund(
            $payment,
            $reportedMinor,
            'refund:'.$resourceId.':'.$reportedMinor,
            'Lemon Squeezy '.$eventName,
            'lemon_squeezy:refund:'.$resourceId.':'.$reportedMinor,
        );

        $this->audit->record(self::PROVIDER_CODE, $auditId, $payload, 'processed');

        return $this->ok($recorded instanceof PaymentTransaction ? 'refund_recorded' : 'refund_already_settled');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function resolveChargeTransaction(array $payload, array $attributes): ?PaymentTransaction
    {
        // Orders and subscription invoices share one numeric id namespace, so the stored
        // resource type is part of the match: without it a refund settles against another
        // account's charge that happens to carry the same number.
        $resourceType = trim((string) data_get($payload, 'data.type'));

        if ($resourceType === '') {
            return null;
        }

        $providerId = $this->checkout->resolveProviderRow(self::PROVIDER_CODE)->getKey();

        $candidates = array_values(array_filter([
            trim((string) ($attributes['identifier'] ?? '')),
            trim((string) data_get($payload, 'data.id')),
        ], static fn (string $value): bool => $value !== ''));

        foreach ($candidates as $candidate) {
            $charge = PaymentTransaction::query()
                ->with('payment')
                ->where('provider_id', $providerId)
                ->where('type', 'charge')
                ->where('external_id', $candidate)
                ->latest('id')
                ->get()
                ->first(function (PaymentTransaction $row) use ($resourceType): bool {
                    $stored = data_get($row->payload, 'data.type');

                    return is_scalar($stored) && (string) $stored === $resourceType;
                });

            if ($charge instanceof PaymentTransaction) {
                return $charge;
            }
        }

        return null;
    }

    /**
     * Every amount in the payload is already the minor-unit integer `amount_minor` holds,
     * in the currency the delivering store is configured with — soum tiyin on the live
     * store, cents on a dollar one — and both are two-decimal ISO currencies, so no
     * conversion happens here or anywhere else on this rail. A value above what was charged
     * is clamped rather than recorded, because the platform cannot give back more than it
     * took.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function refundedAmountMinor(array $attributes, Payment $payment): int
    {
        // An unreadable amount is not a full refund: falling back to `total` would reverse
        // the whole licence for a partial refund whose figure never arrived. Zero keeps
        // the caller's `refund_amount_unreadable` refusal and the audit row at `refused`.
        $amountMinor = $this->minorValue($attributes['refunded_amount'] ?? null);

        if ($amountMinor === null) {
            return 0;
        }

        $charged = (int) $payment->amount_minor;
        $orderTotal = $this->minorValue($attributes['total'] ?? null);
        $taxOnTop = ($attributes['tax_inclusive'] ?? null) === false && ($this->minorValue($attributes['tax'] ?? null) ?? 0) > 0;

        if ($taxOnTop && $amountMinor > 0 && $amountMinor < (int) $orderTotal) {
            return max(1, intdiv($amountMinor * $charged, (int) $orderTotal));
        }

        if ($amountMinor > $charged) {
            Log::error('lemon_squeezy.refund_amount_clamped', [
                'payment_id' => $payment->getKey(),
                'reported_minor' => $amountMinor,
            ]);
            $this->events->record(
                PaymentEvent::REFUND_AMOUNT_CLAMPED,
                PaymentEvent::SEVERITY_ERROR,
                providerCode: self::PROVIDER_CODE,
                payment: $payment,
                amountMinor: $amountMinor,
                context: ['charged_minor' => $charged],
            );

            return $charged;
        }

        // A converted total can land a few tiyin under the charge; refunding all of it is a full refund.
        if ($orderTotal !== null && $orderTotal > 0 && $amountMinor >= $orderTotal) {
            return $charged;
        }

        return $amountMinor;
    }

    /**
     * Only what this rail already reported back is subtracted from the provider's running
     * total. A refund recorded outside the provider — a hand settlement — is not part of
     * that total, and counting it would answer a real provider refund `already settled`.
     */
    private function settledRefundMinor(Payment $payment): int
    {
        return (int) PaymentTransaction::query()
            ->where('payment_id', $payment->getKey())
            ->where('type', 'refund')
            ->where('status', RefundGatewayResult::REFUNDED)
            ->get()
            ->filter(fn (PaymentTransaction $row): bool => data_get($row->payload, 'origin') === RefundService::REFUND_ORIGIN_PROVIDER_WEBHOOK)
            ->sum('amount_minor');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $statuses
     */
    private function resolveBoundIntent(array $payload, array $statuses = ['pending', 'expired']): ?PaymentIntent
    {
        $custom = data_get($payload, 'meta.custom_data');
        $custom = is_array($custom) ? $custom : [];
        $publicId = trim((string) ($custom['intent'] ?? ''));

        if ($publicId === '') {
            return null;
        }

        $intent = $this->checkout->resolveIntentByPublicId($publicId, [self::PROVIDER_CODE], $statuses);

        if (! $intent instanceof PaymentIntent) {
            return null;
        }

        if (! $this->checkout->intentMatchesProviderBinding($intent, self::PROVIDER_CODE, $custom)) {
            return null;
        }

        return $intent;
    }

    private function resolveSubscription(string $providerSubscriptionId): ?Subscription
    {
        if ($providerSubscriptionId === '') {
            return null;
        }

        return Subscription::query()
            ->with(['user', 'plan'])
            ->where('provider_subscription_id', $providerSubscriptionId)
            ->first();
    }

    private function variantMatchesPlan(PaymentIntent $intent, string $observedVariantId): bool
    {
        if ($observedVariantId === '') {
            return false;
        }

        // The plan's price row moves to another store at a price change, so an order the
        // buyer opened minutes earlier is asserted against the variant its own intent was
        // bound to; without it that charge is taken and the activation refused.
        $bound = trim((string) data_get($intent->metadata, 'provider_binding.variant_id'));

        if ($bound !== '') {
            return hash_equals($bound, $observedVariantId);
        }

        $intent->loadMissing('plan');
        $configured = trim((string) PlanProviderPrice::forPlan(
            (int) ($intent->plan?->getKey() ?? 0),
            self::PROVIDER_CODE,
        )?->provider_variant_id);

        return $configured !== '' && hash_equals($configured, $observedVariantId);
    }

    /**
     * `total` is what the buyer's card was actually charged, so it is the only figure the
     * intent amount may be asserted against: `subtotal` still reads `custom_price` after a
     * discount the hosted page applied, and accepting it would activate a plan the buyer
     * paid less for.
     *
     * @param  array<string, mixed>  $attributes
     */
    /**
     * A charge is an amount **in a currency**: with two currencies on one rail an equal
     * number is no longer proof, and a dollar figure accepted against a soum intent would
     * activate a plan for a hundredth of its price.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function chargedCurrencyMatchesIntent(array $attributes, PaymentIntent $intent): bool
    {
        $declared = strtoupper(trim((string) ($attributes['currency'] ?? '')));

        if ($declared === '') {
            return true;
        }

        return $declared === strtoupper(trim((string) $intent->currency));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function chargedAmountMatchesIntent(array $attributes, PaymentIntent $intent): bool
    {
        $total = $this->platformAmountMinor($attributes);

        if ($total === null) {
            return false;
        }

        $expected = (int) $intent->amount_minor;
        $difference = abs($total - $expected);

        // The provider bills the card in whole US cents and converts the UZS report back
        // through its own rate, so a genuine payment can deviate by up to one cent's
        // worth of tiyin; without the payload rate the exact match stays the only proof,
        // and the tolerance never exceeds 1% of the expected amount whatever the rate says.
        return $difference <= min($this->oneCentToleranceMinor($attributes), max(1, intdiv($expected, 100)));
    }

    /**
     * `total` less the merchant of record's tax, unless the store's prices already include
     * it (`tax_inclusive`); an absent flag reads as tax added on top, the stricter case.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function platformAmountMinor(array $attributes): ?int
    {
        $total = $this->minorValue($attributes['total'] ?? null);

        if ($total === null || ($attributes['tax_inclusive'] ?? null) === true) {
            return $total;
        }

        return $total - ($this->minorValue($attributes['tax'] ?? null) ?? 0);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function oneCentToleranceMinor(array $attributes): int
    {
        $rate = $attributes['currency_rate'] ?? null;

        if (! is_string($rate) && ! is_float($rate)) {
            return 0;
        }

        $rate = (float) $rate;

        if ($rate <= 0.0 || $rate >= 1.0) {
            return 0;
        }

        $cents = ceil(1.0 / $rate);

        // A rate small enough to overflow the cast is not a conversion claim this can
        // read: `(int) INF` and values past PHP_INT_MAX wrap negative, and a negative
        // tolerance refuses an exactly matching order instead of accepting it.
        if (! is_finite($cents) || $cents < 1.0 || $cents > (float) PHP_INT_MAX) {
            return 0;
        }

        return (int) $cents;
    }

    private function minorValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit(trim($value)) ? (int) trim($value) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function externalReference(array $payload, array $attributes): string
    {
        $identifier = trim((string) ($attributes['identifier'] ?? ''));

        return $identifier !== '' ? $identifier : trim((string) data_get($payload, 'data.id'));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function auditId(string $eventName, string $resourceId, array $payload): string
    {
        $key = $this->replayKey($eventName, $resourceId);

        // `order_created` and `subscription_created` describe one act each, so their
        // replays must collapse onto one key and grant once. Every other event repeats
        // for the same resource, so its key carries the delivery's own body digest: an
        // identical resend still answers `replayed`, a new state change is processed.
        return in_array($eventName, self::REPEATING_EVENTS, true)
            ? $key.':'.substr(hash('sha256', (string) json_encode($payload)), 0, 32)
            : $key;
    }

    private function replayKey(string $eventName, string $resourceId): string
    {
        return sprintf(
            'lemon_squeezy:%s:%s',
            $eventName !== '' ? $eventName : 'unknown',
            $resourceId !== '' ? $resourceId : 'missing-resource-id',
        );
    }

    /**
     * Only an explicit live claim passes in production: an absent, empty or unreadable
     * `test_mode`, and every truthy spelling of it, is a test delivery that may not grant
     * a plan on the live store.
     *
     * @param  array<string, mixed>  $payload
     */
    private function isLiveDelivery(array $payload): bool
    {
        $testMode = data_get($payload, 'meta.test_mode');

        if ($testMode === null || $testMode === '') {
            return false;
        }

        return filter_var($testMode, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutProviderLinks(array $payload): array
    {
        if (is_array($payload['meta'] ?? null)) {
            unset($payload['meta']['urls']);
        }

        if (is_array($payload['data'] ?? null) && is_array($payload['data']['attributes'] ?? null)) {
            unset($payload['data']['attributes']['urls']);
        }

        return $payload;
    }

    /**
     * Every provider state is named here. An unnamed one grants nothing and writes
     * nothing: `SubscriptionStatus::normalize()` would resolve it to `expired` and
     * silently revoke a paying subscriber.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{status: SubscriptionStatus, cancel_at_period_end: bool, suspended?: bool}|null
     */
    private function mapProviderStatus(array $attributes): ?array
    {
        $status = strtolower(trim((string) ($attributes['status'] ?? '')));
        $endsAt = $this->parseDate($attributes['ends_at'] ?? null);

        return match ($status) {
            'active' => ['status' => SubscriptionStatus::Active, 'cancel_at_period_end' => false],
            'on_trial' => ['status' => SubscriptionStatus::Trialing, 'cancel_at_period_end' => false],
            'past_due' => ['status' => SubscriptionStatus::PastDue, 'cancel_at_period_end' => false],
            'paused' => $this->mapPausedStatus($attributes),
            'unpaid' => ['status' => SubscriptionStatus::Expired, 'cancel_at_period_end' => false, 'suspended' => true],
            'cancelled' => $endsAt !== null && $endsAt->isFuture()
                ? ['status' => SubscriptionStatus::Active, 'cancel_at_period_end' => true]
                : ['status' => SubscriptionStatus::Cancelled, 'cancel_at_period_end' => true],
            'expired' => ['status' => SubscriptionStatus::Expired, 'cancel_at_period_end' => false],
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{status: SubscriptionStatus, cancel_at_period_end: bool, suspended?: bool}
     */
    private function mapPausedStatus(array $attributes): array
    {
        // An absent or unreadable pause mode takes the least-privileged sibling: `void`
        // ends access, `free` keeps it.
        return strtolower(trim((string) data_get($attributes, 'pause.mode'))) === 'free'
            ? ['status' => SubscriptionStatus::Active, 'cancel_at_period_end' => false]
            : ['status' => SubscriptionStatus::Expired, 'cancel_at_period_end' => false, 'suspended' => true];
    }

    /**
     * The per-delivery audit key is a digest of the body, so a manual resend from the
     * provider's webhook log is a new key rather than a replay. Provider state is
     * therefore ordered by the provider's own `updated_at`: a body older than the state
     * already applied is ignored, equal timestamps still apply because the granular event
     * and the `subscription_updated` beside it share one value, and a body with no readable
     * timestamp may narrow access but never widen it — the least-privileged reading of a
     * field that cannot be ordered (retro-06).
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     * @return JsonResponse|null the answer for a body that may not be applied
     */
    private function answerUnorderedProviderState(
        Subscription $subscription,
        array $payload,
        array $attributes,
        string $auditId,
        ?SubscriptionStatus $incoming,
    ): ?JsonResponse {
        $observed = $this->providerStateTime($attributes);
        $applied = $subscription->provider_state_updated_at;

        if ($observed === null) {
            $widens = $incoming instanceof SubscriptionStatus
                && $incoming->grantsAccess()
                && ! SubscriptionStatus::normalize($subscription->status)->grantsAccess();

            if ($widens) {
                Log::warning('lemon_squeezy.webhook_refused', [
                    'reason' => 'state_unordered',
                    'subscription_id' => $subscription->getKey(),
                ]);

                return $this->eventRefused($payload, $auditId, 'state_unordered', subscription: $subscription);
            }

            Log::warning('lemon_squeezy.provider_state_unordered', [
                'subscription_id' => $subscription->getKey(),
            ]);
            $this->events->record(
                PaymentEvent::PROVIDER_STATE_UNORDERED,
                PaymentEvent::SEVERITY_WARNING,
                providerCode: self::PROVIDER_CODE,
                subscription: $subscription,
                context: ['reason' => 'observed_at_unreadable'],
            );

            return null;
        }

        if ($applied === null || ! $observed->lessThan($applied)) {
            return null;
        }

        $context = [
            'reason' => 'stale_provider_state',
            'applied_at' => $applied->toIso8601String(),
            'observed_at' => $observed->toIso8601String(),
        ];

        Log::warning('lemon_squeezy.provider_state_unordered', [
            'subscription_id' => $subscription->getKey(),
            ...$context,
        ]);
        $this->events->record(
            PaymentEvent::PROVIDER_STATE_UNORDERED,
            PaymentEvent::SEVERITY_WARNING,
            providerCode: self::PROVIDER_CODE,
            subscription: $subscription,
            context: $context,
        );

        return $this->eventIgnored($payload, $auditId, 'stale_provider_state');
    }

    /**
     * The one writer of `provider_state_updated_at`, called only where `$attributes` are a
     * subscription's own: one column name may hold one clock (retro-07).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function rememberProviderStateTime(Subscription $subscription, array $attributes): void
    {
        $observed = $this->providerStateTime($attributes);

        if ($observed === null) {
            return;
        }

        $subscription->forceFill(['provider_state_updated_at' => $observed])->save();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function providerStateTime(array $attributes): ?Carbon
    {
        // Through `parseDate()`, not a bare `Carbon::parse()`: the column stores what the
        // instance carries, so a UTC instance is written back as an app-timezone local
        // time and lands five hours behind the instant it describes — a window in which
        // the staleness guard refuses nothing.
        return $this->parseDate($attributes['updated_at'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function applyProviderStatus(Subscription $subscription, array $attributes): bool
    {
        $state = $this->mapProviderStatus($attributes);

        if ($state === null) {
            Log::warning('lemon_squeezy.unmapped_subscription_status', [
                'status' => strtolower(trim((string) ($attributes['status'] ?? ''))),
                'subscription_id' => $subscription->getKey(),
            ]);

            return false;
        }

        $ending = $state['cancel_at_period_end'] || $state['status'] === SubscriptionStatus::Cancelled;

        // `auto_renew` and `cancel_at_period_end` describe one fact and are written here
        // together, so a cancel requested in our UI and a resume performed in the
        // provider's portal cannot leave the pair disagreeing.
        $writes = [
            'status' => $state['status']->value,
            'cancel_at_period_end' => $state['cancel_at_period_end'],
            'auto_renew' => ! $ending && $state['status']->grantsAccess(),
            'cancelled_at' => $ending ? ($subscription->cancelled_at ?: now()) : null,
        ];

        // A suspension the provider can still recover is not the end O-111 returns the free
        // grant for; the reason is the only mark that tells the two `expired` states apart.
        if ($state['suspended'] ?? false) {
            $writes['cancellation_reason'] = Subscription::PROVIDER_SUSPENDED_REASON;
        } elseif ($subscription->cancellation_reason === Subscription::PROVIDER_SUSPENDED_REASON) {
            $writes['cancellation_reason'] = null;
        }

        $endsAccess = $subscription->grantsAccess() && ! $state['status']->grantsAccess();
        $wasRenewing = $subscription->renewsWithProvider();
        $subscription->forceFill($writes)->save();

        if ($endsAccess) {
            SubscriptionQueue::reflow($subscription, $subscription->effectivePeriodEndsAt(), now());
        }

        if (! $wasRenewing && $subscription->renewsWithProvider() && SubscriptionQueue::queuedBehind($subscription)->isNotEmpty()) {
            $this->events->record(
                PaymentEvent::PROVIDER_RENEWS_OVER_QUEUED_GRANT,
                PaymentEvent::SEVERITY_WARNING,
                providerCode: self::PROVIDER_CODE,
                subscription: $subscription,
                context: ['period_ends_at' => $subscription->effectivePeriodEndsAt()?->toDateTimeString()],
            );
        }

        return true;
    }

    /**
     * The provider owns the period end for a provider-managed subscription; the
     * `now + duration_months` arithmetic stays on the local rails.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function applyProviderPeriod(Subscription $subscription, array $attributes): void
    {
        $renewsAt = $this->parseDate($attributes['renews_at'] ?? null);
        $endsAt = $this->parseDate($attributes['ends_at'] ?? null);
        $periodEnd = $endsAt ?? $renewsAt;

        $update = ['renews_at' => $renewsAt];

        if ($periodEnd !== null) {
            $update['current_period_ends_at'] = $periodEnd;
            $update['ends_at'] = $periodEnd;
        }

        $this->writeProviderPeriod($subscription, $update);
    }

    /**
     * @param  callable(Subscription): (array<string, mixed>|null)  $periodFor
     */
    private function writeProviderPeriodUnderLock(Subscription $subscription, callable $periodFor): bool
    {
        return DB::transaction(function () use ($subscription, $periodFor): bool {
            User::query()->whereKey($subscription->user_id)->lockForUpdate()->first();
            $locked = Subscription::query()->whereKey($subscription->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Subscription) {
                return false;
            }

            if ($locked->hasStatus(SubscriptionStatus::Refunded)) {
                return true;
            }

            $update = $periodFor($locked);

            if ($update === null) {
                return false;
            }

            $this->writeProviderPeriod($locked, $update);

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $update
     */
    private function writeProviderPeriod(Subscription $subscription, array $update): void
    {
        $previousEnd = $subscription->effectivePeriodEndsAt();
        $subscription->forceFill($update)->save();
        $this->moveBoughtPeriods($subscription, $previousEnd);
    }

    private function moveBoughtPeriods(Subscription $subscription, ?CarbonInterface $previousEnd): void
    {
        $end = $subscription->effectivePeriodEndsAt();

        if (! $subscription->grantsAccess() || $previousEnd === null || $end === null || $end->equalTo($previousEnd)) {
            return;
        }

        $queued = SubscriptionQueue::queuedBehind($subscription, $previousEnd, lock: true)
            ->map(fn (Subscription $row): int => (int) $row->getKey());

        $bought = Payment::query()
            ->whereIn('subscription_id', $queued->all())
            ->where('status', PaymentStatus::Paid->value)
            ->whereHas('intent', fn ($intent) => $intent->where('metadata->'.CheckoutService::QUEUED_PURCHASE, true));
        $bought->getQuery()->lockForUpdate();

        if ($queued->isEmpty() || ! $bought->exists()) {
            return;
        }

        SubscriptionQueue::reflow($subscription, $previousEnd, $end, lapsed: true);
    }

    /**
     * A renewal invoice carries no `renews_at` of its own, and the paired `subscription_updated`
     * writes the renewal date and the period end as one value, so the date alone cannot tell
     * the renewed period from the one this charge just ended. The stored date settles the
     * renewal only when the provider state it came from is at least as new as this invoice.
     * Either timestamp missing leaves the pair unorderable, and an unorderable pair asks the
     * provider rather than closing the period over a date this charge may not have bought
     * (retro-06). `provider_state_updated_at` is written only from subscription payloads, by
     * `subscriptionCreated()` and `subscriptionStateChanged()`, so it is a subscription clock and
     * never an invoice's own.
     *
     * @return bool true when the stored date settled the renewed period or a refund ended it
     */
    private function applyStoredRenewalPeriod(?Subscription $subscription, ?Carbon $issuedAt): bool
    {
        if (! $subscription instanceof Subscription) {
            return false;
        }

        return $this->writeProviderPeriodUnderLock($subscription, static function (Subscription $locked) use ($issuedAt): ?array {
            $renewsAt = $locked->renews_at;
            $stateAt = $locked->provider_state_updated_at;

            if ($renewsAt === null || ! $renewsAt->isFuture()) {
                return null;
            }

            $stateAfterInvoice = $issuedAt !== null && $stateAt !== null && ! $stateAt->lessThan($issuedAt);

            return $stateAfterInvoice
                ? ['current_period_ends_at' => $renewsAt, 'ends_at' => $renewsAt]
                : null;
        });
    }

    /**
     * The provider ends a subscription on its own schedule — dunning that ran out, a
     * grace period that closed, a collection pause that voids access. None of those reach
     * the expiry reminders, which only run on a period end still in the future, so this is
     * the only message the subscriber gets that their access has stopped.
     */
    private function notifySubscriptionEnded(Subscription $subscription): void
    {
        $subscription->loadMissing(['user', 'plan']);
        $user = $subscription->user;

        if (! $user instanceof User) {
            Log::warning('lemon_squeezy.subscription_ended_notice_skipped', [
                'reason' => 'user_missing',
                'subscription_id' => $subscription->getKey(),
            ]);

            return;
        }

        $locale = $user->locale ?: app()->getLocale();
        $parameters = ['plan' => $subscription->plan?->name ?: __('billing.unknown_plan', [], $locale)];

        $notification = Notification::query()->create([
            'sender_type' => Notification::SENDER_TYPE_SYSTEM,
            'sender_id' => null,
            'type' => 'warning',
            'title' => __('notifications.billing.subscription_ended_title', [], $locale),
            'message' => __('notifications.billing.subscription_ended_message', $parameters, $locale),
            'message_key' => 'notifications.billing.subscription_ended_message',
            'params' => $parameters,
            'link' => Localization::appAbsoluteUrl(Localization::path('/pricing', $locale)),
            'created_at' => now(),
        ]);

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $user->getKey(),
            'created_at' => now(),
        ]);
    }

    private function notifyRenewalFailed(Subscription $subscription): void
    {
        $subscription->loadMissing(['user', 'plan']);
        $user = $subscription->user;

        if (! $user instanceof User) {
            Log::warning('lemon_squeezy.renewal_notice_skipped', [
                'reason' => 'user_missing',
                'subscription_id' => $subscription->getKey(),
            ]);

            return;
        }

        $locale = $user->locale ?: app()->getLocale();
        $previousLocale = app()->getLocale();
        App::setLocale($locale);
        $periodEndsAt = $subscription->effectivePeriodEndsAt();

        try {
            $parameters = [
                'name' => $user->name ?: $user->username ?: $user->email,
                'tarifname' => $subscription->plan?->name ?: __('billing.unknown_plan', [], $locale),
                'plan' => $subscription->plan?->name ?: __('billing.unknown_plan', [], $locale),
                'provider' => __('billing.providers.'.self::PROVIDER_CODE.'.title', [], $locale),
                'support_url' => Localization::appAbsoluteUrl(Localization::path('/support', $locale)),
            ];

            // The dunning window has no local end date, so a period that already lapsed
            // cannot be published as the date access continues to.
            $messageKey = $periodEndsAt !== null && $periodEndsAt->isFuture()
                ? 'notifications.billing.renewal_failed_message'
                : 'notifications.billing.renewal_failed_without_period_message';
            $parameters = $periodEndsAt !== null && $periodEndsAt->isFuture()
                ? [...$parameters, 'expire_date' => $periodEndsAt->format('d.m.Y')]
                : $parameters;

            $notification = Notification::query()->create([
                'sender_type' => Notification::SENDER_TYPE_SYSTEM,
                'sender_id' => null,
                'type' => 'warning',
                'title' => __((string) preg_replace('/_message$/', '_title', $messageKey), $parameters, $locale),
                'message' => __($messageKey, $parameters, $locale),
                'message_key' => $messageKey,
                'params' => $parameters,
                'link' => Localization::appAbsoluteUrl(Localization::path('/payments', $locale)),
                'created_at' => now(),
            ]);
        } finally {
            App::setLocale($previousLocale);
        }

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $user->getKey(),
            'created_at' => now(),
        ]);
    }

    /**
     * The payload states its dates in UTC while every stored timestamp is read back in the
     * application timezone, so the instant is converted here. Storing the UTC wall clock
     * would move every provider date by the offset (ARCH-34).
     */
    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Which of the stores whose secret verified this delivery actually sent it. With one
     * match and no declared store id the answer is that store; with several, only the
     * payload can decide, and an undecidable delivery is refused rather than guessed.
     *
     * @param  array<int, string>  $matched
     */
    private function resolveDeliveryStore(array $matched, string $payloadStoreId): ?string
    {
        if ($payloadStoreId !== '') {
            foreach ($matched as $candidate) {
                if (hash_equals(LemonSqueezyStores::value($candidate, 'store_id'), $payloadStoreId)) {
                    return $candidate;
                }
            }

            return null;
        }

        return count($matched) === 1 ? $matched[0] : null;
    }

    /**
     * A signed delivery refused before its store is known has no audit row yet — the audit
     * id is derived from the event name, which is read after this point — so the refusal is
     * recorded as a payment event rather than as a log line nothing watches.
     *
     * @param  array<int, string>  $matched
     */
    private function refusedBeforeStore(string $reason, array $matched): JsonResponse
    {
        Log::warning('lemon_squeezy.webhook_refused', [
            'reason' => $reason,
            'store_keys' => $matched,
        ]);
        $this->events->record(
            PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: self::PROVIDER_CODE,
            context: ['reason' => $reason, 'store_keys' => $matched],
        );

        return $this->refused($reason);
    }

    private function storeClient(): LemonSqueezyClient
    {
        return $this->client->forStore($this->deliveryStoreKey);
    }

    /**
     * What the provider charged, in its own words. The subscription's `price_currency` is
     * the expectation a mismatch is reported against, never the figure recorded, and the
     * quote is never consulted: a grandfathered soum renewal arriving while the price row
     * already points at the dollar store would otherwise be recorded as dollars.
     *
     * @param  array<string, mixed>  $payload
     */
    private function renewalCurrency(Subscription $subscription, array $payload): string
    {
        $declared = strtoupper(trim((string) data_get($payload, 'data.attributes.currency')));

        if (in_array($declared, PlanProviderPrice::CURRENCIES, true)) {
            return $declared;
        }

        $expected = strtoupper(trim((string) $subscription->price_currency));

        if (in_array($expected, PlanProviderPrice::CURRENCIES, true)) {
            return $expected;
        }

        return LemonSqueezyStores::currency($this->deliveryStoreKey !== '' ? $this->deliveryStoreKey : LemonSqueezyStores::defaultKey());
    }

    private function stampDeliveryStore(?Payment $payment): void
    {
        if (! $payment instanceof Payment || $this->deliveryStoreKey === '' || $payment->store_key !== null) {
            return;
        }

        $payment->forceFill(['store_key' => $this->deliveryStoreKey])->save();
    }

    private function ok(string $result): JsonResponse
    {
        return response()->json(['result' => $result]);
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json(['error' => 'unauthorized'], 401);
    }

    private function refused(string $reason): JsonResponse
    {
        return response()->json(['error' => $reason], 400);
    }

    /**
     * The event stays unprocessed on purpose so the provider redelivers it. Nothing else
     * watches that state, so every answer of this kind is also an observable warning.
     *
     * @param  array<string, mixed>  $context
     */
    private function retryLater(string $auditId, string $reason, array $context = []): JsonResponse
    {
        WebhookEvent::query()
            ->where('provider_id', $this->checkout->resolveProviderRow(self::PROVIDER_CODE)->getKey())
            ->where('external_event_id', $this->audit->eventKey(self::PROVIDER_CODE, $auditId))
            ->whereNull('retry_requested_at')
            ->update(['retry_requested_at' => now()]);

        Log::warning('billing.lemon_squeezy.webhook_retry_requested', [
            'reason' => $reason,
            ...$context,
        ]);

        return response()->json(['error' => $reason], 503);
    }
}
