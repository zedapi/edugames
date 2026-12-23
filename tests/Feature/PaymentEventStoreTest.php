<?php

use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\ProviderCancellationService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentEventRecorder;
use App\Services\Billing\Providers\LemonSqueezyClient;
use App\Services\Billing\RefundService;
use App\Services\Billing\WebhookAuditService;
use App\Support\AuditTrace;
use Carbon\Carbon;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
        'edugames.payments.paynet.service_id' => 'paynet-service-1',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);
});

function eventStorePaidIntent(string $orderId = 'order-store-1'): PaymentIntent
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::orderCreated($intent, [], [], $orderId))
        ->assertOk();

    return $intent->fresh(['payment', 'plan', 'provider', 'user']);
}

function eventStoreClickPayload(array $overrides = []): array
{
    $payload = array_merge([
        'click_trans_id' => 91001,
        'service_id' => 'service-1',
        'click_paydoc_id' => 71001,
        'merchant_trans_id' => 'reference-nobody-holds',
        'amount' => '480.00',
        'action' => 0,
        'error' => 0,
        'error_note' => 'Success',
        'merchant_prepare_id' => 1,
        'sign_time' => '2026-09-10 10:00:00',
    ], $overrides);

    $base = (string) $payload['click_trans_id']
        .(string) $payload['service_id']
        .'click-secret'
        .(string) $payload['merchant_trans_id'];

    if ((int) $payload['action'] === 1) {
        $base .= (string) $payload['merchant_prepare_id'];
    }

    $payload['sign_string'] = md5($base.(string) $payload['amount'].(string) $payload['action'].(string) $payload['sign_time']);

    return $payload;
}

function eventStoreSubscription(array $overrides = [], ?string $providerSubscriptionId = null): Subscription
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = Subscription::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => true,
    ], $overrides));

    return $providerSubscriptionId === null
        ? $subscription
        : LemonSqueezyTestSupport::linkProviderSubscription($subscription, $providerSubscriptionId);
}

function eventStoreRefundablePayment(string $providerCode = 'manual_event_store'): Payment
{
    $customer = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(
        ['code' => $providerCode],
        ['name' => 'Manual Event Store', 'is_active' => true],
    );

    $payment = Payment::query()->create([
        'public_id' => 'event-store-payment-'.Str::lower(Str::ulid()),
        'user_id' => $customer->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 100000,
        'currency' => 'UZS',
        'status' => 'paid',
        'external_transaction_id' => 'event-store-charge-1',
    ]);

    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => 'event-store-charge-1',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => 100000,
        'payload' => ['seeded' => true],
    ]);

    return $payment->fresh(['provider']);
}

/**
 * retro-13: the recorder's value is the enumeration, not any one member of it. A fix that
 * wires one branch and forgets a sibling is exactly the failure this iterates, so every
 * event key the store ships is driven through the production path that raises it and the
 * row it writes is read back.
 */
function driveEventStoreScenario(object $test, string $scenario): void
{
    match ($scenario) {
        'order_unmatched' => (function () use ($test): void {
            $user = User::factory()->create(['email_verified_at' => now()]);
            $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
            $payload = LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-nobody-holds');
            $payload['meta']['custom_data']['intent'] = 'intent-nobody-holds';

            LemonSqueezyTestSupport::post($test, $payload)->assertOk();
        })(),

        'refund_unmatched' => (function () use ($test): void {
            LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::refundEvent(
                'order_refunded',
                'order-never-charged',
                100000,
                100000,
            ))->assertOk()->assertJsonPath('result', 'refund_unmatched');
        })(),

        'refund_amount_clamped' => (function () use ($test): void {
            $intent = eventStorePaidIntent('order-clamped-1');
            $charged = (int) $intent->payment->amount_minor;

            // A full refund asks the provider to cancel the subscription; without this the
            // case reaches the real API, takes seconds and turns on the network.
            Http::fake(['api.lemonsqueezy.com/*' => Http::response(['data' => ['attributes' => ['status' => 'cancelled']]], 200)]);

            LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::refundEvent(
                'order_refunded',
                'order-clamped-1',
                $charged + 5000,
                $charged,
            ))->assertOk();
        })(),

        'webhook_refused_lemon_squeezy_warning' => (function () use ($test): void {
            $user = User::factory()->create(['email_verified_at' => now()]);
            $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

            LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::orderCreated($intent, [
                'first_order_item' => ['variant_id' => 999999],
            ], [], 'order-variant-mismatch'))->assertOk()->assertJsonPath('result', 'variant_mismatch');
        })(),

        'webhook_refused_lemon_squeezy_error' => (function () use ($test): void {
            $user = User::factory()->create(['email_verified_at' => now()]);
            $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
            $total = (int) $intent->amount_minor + 100000;

            LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::orderCreated($intent, [
                'subtotal' => $total,
                'total' => $total,
            ], [], 'order-total-mismatch'))->assertOk()->assertJsonPath('result', 'amount_mismatch');
        })(),

        'webhook_refused_click' => (function (): void {
            postJson('/payments/click/webhook', eventStoreClickPayload(['action' => 5]))->assertOk();
        })(),

        'webhook_refused_paynet' => (function (): void {
            postJson('/payments/paynet/webhook', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'Unknown',
                'params' => ['serviceId' => 'paynet-service-1'],
            ], ['Authorization' => 'Basic '.base64_encode('paynet-user:paynet-pass')])->assertOk();
        })(),

        'provider_state_unordered' => (function () use ($test): void {
            $subscription = eventStoreSubscription([], 'sub-unordered-1');
            $subscription->forceFill(['provider_state_updated_at' => now()])->save();

            LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::subscriptionEvent(
                'subscription_updated',
                'sub-unordered-1',
                [
                    'status' => 'active',
                    'variant_id' => (int) LemonSqueezyTestSupport::variantFor('premium'),
                    'updated_at' => now()->subDay()->toIso8601ZuluString(),
                ],
            ))->assertOk();
        })(),

        'api_call_failed' => (function (): void {
            Http::fake(['api.lemonsqueezy.com/*' => Http::response(['errors' => []], 500)]);

            app(LemonSqueezyClient::class)->subscriptionRenewsAt('sub-api-failed-1');
        })(),

        'api_call_unreachable' => (function (): void {
            Http::fake(fn () => throw new RuntimeException('connection refused to https://api.lemonsqueezy.com/v1/'));

            app(LemonSqueezyClient::class)->subscriptionRenewsAt('sub-api-unreachable-1');
        })(),

        'price_binding_drift' => (function () use ($test): void {
            $user = User::factory()->create(['email_verified_at' => now()]);
            $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
            LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-drift-1'))
                ->assertOk();

            Http::fake([
                'api.lemonsqueezy.com/v1/prices/*' => Http::response([
                    'data' => ['attributes' => ['unit_price' => (int) $intent->amount_minor + 250000]],
                ], 200),
                'api.lemonsqueezy.com/*' => Http::response(['data' => ['attributes' => []]], 200),
            ]);

            LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-drift-1', [
                'first_subscription_item' => ['price_id' => '3522860'],
            ]))->assertOk();
        })(),

        'renewal_amount_discrepancy' => (function () use ($test): void {
            Http::fake(['api.lemonsqueezy.com/*' => Http::response(['data' => ['attributes' => []]], 200)]);
            $intent = eventStorePaidIntent('order-renewal-1');

            // The provider's own period write, which is what keeps the handler off the
            // provider call, so the discrepancy is the only thing this row can be about.
            $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
                Subscription::query()->where('user_id', $intent->user_id)->firstOrFail(),
                'sub-renewal-1',
            );
            LemonSqueezyTestSupport::advanceRenewalAtProvider($test, $subscription);

            LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::invoiceEvent(
                'subscription_payment_success',
                'sub-renewal-1',
                [
                    'billing_reason' => 'renewal',
                    'total' => (int) $intent->payment->amount_minor + 500000,
                    'tax' => 0,
                    'identifier' => 'INV-event-store-renewal-1',
                ],
                'inv-renewal-1',
            ))->assertOk()->assertJsonPath('result', 'renewal_recorded');
        })(),

        'provider_cancel_failed' => (function (): void {
            Http::fake(['api.lemonsqueezy.com/*' => Http::response([], 500)]);
            $intent = eventStorePaidIntent('order-closure-1');
            LemonSqueezyTestSupport::linkProviderSubscription(
                Subscription::query()->where('user_id', $intent->user_id)->firstOrFail(),
                'sub-closure-1',
            );

            rescue(fn () => DB::transaction(
                fn () => app(ProviderCancellationService::class)->request((int) $intent->user_id),
            ), report: false);
        })(),

        'refund_stale_processing' => (function (): void {
            $payment = eventStoreRefundablePayment();

            $stuck = PaymentTransaction::query()->create([
                'payment_id' => $payment->getKey(),
                'provider_id' => $payment->provider_id,
                'external_id' => null,
                'type' => 'refund',
                'idempotency_key' => 'event-store-stale-1',
                'status' => 'processing',
                'amount_minor' => 100000,
                'payload' => ['reason' => 'Crashed mid refund.'],
            ]);
            DB::table('payment_transactions')->where('id', $stuck->getKey())->update(['updated_at' => now()->subHour()]);

            expect(app(RefundService::class)->reconcileStaleProcessing(30))->toBe(1);
        })(),

        'refund_provider_amount_truncated' => (function (): void {
            $payment = eventStoreRefundablePayment();

            // The provider's running total exceeds what this ledger can still give back,
            // so the recorded movement is clamped and the difference is unaccounted money.
            app(RefundService::class)->recordProviderInitiatedRefund(
                $payment,
                150000,
                'event-store-refund-1',
                'Provider-initiated refund',
                'event-store-refund-key-1',
            );
        })(),

        'invariant_violation' => (function () use ($test): void {
            $payment = eventStoreRefundablePayment();

            PaymentTransaction::query()->create([
                'payment_id' => $payment->getKey(),
                'provider_id' => $payment->provider_id,
                'external_id' => null,
                'type' => 'refund',
                'idempotency_key' => 'event-store-review-1',
                'status' => 'pending_manual_review',
                'amount_minor' => 100000,
                'payload' => ['reason' => 'Held for review.'],
            ]);

            $test->artisan('billing:check-invariants')->assertExitCode(1);
        })(),

        'renewal_payment_method_owner_mismatch' => (function (): void {
            Http::fake(['*' => Http::response([], 200)]);
            $now = Carbon::parse('2026-06-15 12:00:00');
            test()->travelTo($now);

            $stranger = User::factory()->create();
            $method = PaymentMethod::query()->create([
                'user_id' => $stranger->getKey(),
                'provider' => 'click_card',
                'card_token' => 'TOK-STRANGER',
                'card_number_masked' => '**** **** **** 4321',
                'card_type' => 'uzcard',
                'status' => PaymentMethod::STATUS_ACTIVE,
                'verified_at' => now(),
            ]);

            $subscription = eventStoreSubscription([
                'starts_at' => $now->copy()->subMonth(),
                'ends_at' => $now->copy()->addHours(12),
                'current_period_starts_at' => $now->copy()->subMonth(),
                'current_period_ends_at' => $now->copy()->addHours(12),
                'payment_method_id' => $method->getKey(),
            ]);

            expect(app(CheckoutService::class)->chargeRenewal($subscription))->toBeFalse();
        })(),

        'renewal_stale_claim_with_open_intent' => (function (): void {
            $now = Carbon::parse('2026-06-15 12:00:00');
            test()->travelTo($now);
            $periodEnd = $now->copy()->addHours(12);

            $subscription = eventStoreSubscription([
                'starts_at' => $now->copy()->subMonth(),
                'ends_at' => $periodEnd,
                'current_period_starts_at' => $now->copy()->subMonth(),
                'current_period_ends_at' => $periodEnd,
            ]);
            $periodKey = $periodEnd->format('Y-m-d H:i:s');

            // The claim is only reached by a subscription that could actually be charged,
            // so the card is the subscriber's own and the mismatch branch stays out of it.
            $subscription->forceFill(['payment_method_id' => PaymentMethod::query()->create([
                'user_id' => $subscription->user_id,
                'provider' => 'click_card',
                'card_token' => 'TOK-OWNER',
                'card_number_masked' => '**** **** **** 1234',
                'card_type' => 'uzcard',
                'status' => PaymentMethod::STATUS_ACTIVE,
                'verified_at' => now(),
            ])->getKey()])->save();

            $subscription->forceFill([
                'renewal_claimed_period' => $periodKey,
                'renewal_claimed_at' => $now->copy()->subHours(12),
            ])->save();

            PaymentIntent::query()->create([
                'public_id' => (string) Str::ulid(),
                'user_id' => $subscription->user_id,
                'plan_id' => $subscription->plan_id,
                'provider_id' => PaymentProvider::query()->firstOrCreate(
                    ['code' => 'click_card'],
                    ['name' => 'Click card', 'is_active' => true],
                )->getKey(),
                'amount_minor' => 100000,
                'currency' => 'UZS',
                'status' => 'pending',
                'metadata' => [
                    'renewal_subscription_id' => $subscription->getKey(),
                    'renewal_period' => $periodKey,
                ],
                'expires_at' => $now->copy()->addHour(),
            ]);

            expect(app(CheckoutService::class)->chargeRenewal($subscription))->toBeFalse();
        })(),
    };
}

it('records every curated payment event through the path that raises it', function (string $scenario, string $event, string $severity, ?string $providerCode): void {
    driveEventStoreScenario($this, $scenario);

    $row = PaymentEvent::query()->where('event', $event)->latest('id')->first();

    expect($row)->not->toBeNull("no payment_events row for {$event}")
        ->and($row->severity)->toBe($severity)
        ->and($row->request_id)->not->toBeNull();

    if ($providerCode === null) {
        return;
    }

    expect($row->provider?->code)->toBe($providerCode);
})->with([
    'an order bound to no checkout' => ['order_unmatched', PaymentEvent::ORDER_UNMATCHED, PaymentEvent::SEVERITY_ERROR, 'lemon_squeezy'],
    'a refund naming no charge' => ['refund_unmatched', PaymentEvent::REFUND_UNMATCHED, PaymentEvent::SEVERITY_ERROR, 'lemon_squeezy'],
    'a refund above the charged amount' => ['refund_amount_clamped', PaymentEvent::REFUND_AMOUNT_CLAMPED, PaymentEvent::SEVERITY_ERROR, 'lemon_squeezy'],
    'a refusal that moved no money' => ['webhook_refused_lemon_squeezy_warning', PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY, PaymentEvent::SEVERITY_WARNING, 'lemon_squeezy'],
    'a refusal after the card was charged' => ['webhook_refused_lemon_squeezy_error', PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY, PaymentEvent::SEVERITY_ERROR, 'lemon_squeezy'],
    'a click delivery refused' => ['webhook_refused_click', PaymentEvent::WEBHOOK_REFUSED_CLICK, PaymentEvent::SEVERITY_ERROR, 'click'],
    'a paynet delivery refused' => ['webhook_refused_paynet', PaymentEvent::WEBHOOK_REFUSED_PAYNET, PaymentEvent::SEVERITY_ERROR, 'paynet'],
    'provider state older than the applied one' => ['provider_state_unordered', PaymentEvent::PROVIDER_STATE_UNORDERED, PaymentEvent::SEVERITY_WARNING, 'lemon_squeezy'],
    'a provider call the api rejected' => ['api_call_failed', PaymentEvent::PROVIDER_CALL_FAILED, PaymentEvent::SEVERITY_WARNING, 'lemon_squeezy'],
    'a provider that could not be reached' => ['api_call_unreachable', PaymentEvent::PROVIDER_CALL_UNREACHABLE, PaymentEvent::SEVERITY_WARNING, 'lemon_squeezy'],
    'a bound price that renews at another amount' => ['price_binding_drift', PaymentEvent::PRICE_BINDING_DRIFT, PaymentEvent::SEVERITY_ERROR, 'lemon_squeezy'],
    'a renewal charged at another amount' => ['renewal_amount_discrepancy', PaymentEvent::RENEWAL_AMOUNT_DISCREPANCY, PaymentEvent::SEVERITY_ERROR, 'lemon_squeezy'],
    'a provider cancellation that ran out of retries' => ['provider_cancel_failed', PaymentEvent::PROVIDER_CANCEL_FAILED, PaymentEvent::SEVERITY_ERROR, 'lemon_squeezy'],
    'a refund stuck in processing' => ['refund_stale_processing', PaymentEvent::REFUND_STALE_PROCESSING, PaymentEvent::SEVERITY_ERROR, null],
    'a provider refund clamped to the remaining amount' => ['refund_provider_amount_truncated', PaymentEvent::REFUND_PROVIDER_AMOUNT_TRUNCATED, PaymentEvent::SEVERITY_ERROR, null],
    'an invariant the check found broken' => ['invariant_violation', PaymentEvent::INVARIANT_VIOLATION, PaymentEvent::SEVERITY_ERROR, null],
    'a card belonging to another account' => ['renewal_payment_method_owner_mismatch', PaymentEvent::RENEWAL_PAYMENT_METHOD_OWNER_MISMATCH, PaymentEvent::SEVERITY_ERROR, null],
    'a stale claim over an open renewal intent' => ['renewal_stale_claim_with_open_intent', PaymentEvent::RENEWAL_STALE_CLAIM_WITH_OPEN_INTENT, PaymentEvent::SEVERITY_ERROR, null],
]);

/**
 * A constant nothing writes is a filter option an operator will wait for forever. This is a
 * static guard beside the executed cases above, never a substitute for them.
 */
it('raises every event key it ships from a production call site', function (): void {
    $sources = [];

    foreach ([app_path(), base_path('routes')] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php' && ! str_ends_with($file->getPathname(), 'PaymentEvent.php')) {
                $sources[] = (string) file_get_contents($file->getPathname());
            }
        }
    }

    $constants = (new ReflectionClass(PaymentEvent::class))->getConstants();
    $haystack = implode("\n", $sources);
    $unraised = [];

    foreach (PaymentEvent::EVENTS as $event) {
        $name = array_search($event, $constants, true);

        if (! is_string($name) || ! str_contains($haystack, 'PaymentEvent::'.$name)) {
            $unraised[] = $event;
        }
    }

    expect($unraised)->toBe([]);
});

/**
 * The binding invariant: an audit write may never fail the money path it observes. The
 * failure is injected at the recorder's own insert, which is where a missing table or a
 * column mismatch after a partial deploy would land.
 */
it('answers a webhook normally when the payment-event write itself fails', function (): void {
    PaymentEvent::creating(static function (): void {
        throw new RuntimeException('payment_events is unavailable');
    });

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'first_order_item' => ['variant_id' => 999999],
    ], [], 'order-recorder-down'))
        ->assertOk()
        ->assertJsonPath('result', 'variant_mismatch');

    expect(PaymentEvent::query()->count())->toBe(0)
        ->and(App\Models\WebhookEvent::query()->latest('id')->firstOrFail()->status)
        ->toBe(App\Models\WebhookEvent::STATUS_REFUSED);
});

/**
 * The other half of the containment, and the only case that reaches it: the insert is not
 * the sole way a recorder call can fail. Building the row resolves a provider, redacts a
 * context and reads a correlation id, and a failure in any of those is upstream of the
 * insert's own guard.
 */
it('answers a webhook normally when building the event row fails', function (): void {
    $this->app->when(PaymentEventRecorder::class)
        ->needs(WebhookAuditService::class)
        ->give(fn (): WebhookAuditService => new class extends WebhookAuditService
        {
            public function safeAuditPayload(array $payload): array
            {
                throw new RuntimeException('the redactor is unavailable');
            }
        });

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'first_order_item' => ['variant_id' => 999999],
    ], [], 'order-redactor-down'))
        ->assertOk()
        ->assertJsonPath('result', 'variant_mismatch');

    expect(PaymentEvent::query()->count())->toBe(0)
        ->and(App\Models\WebhookEvent::query()->latest('id')->firstOrFail()->status)
        ->toBe(App\Models\WebhookEvent::STATUS_REFUSED);
});

it('completes a refund when the payment-event write itself fails', function (): void {
    $payment = eventStoreRefundablePayment();

    PaymentEvent::creating(static function (): void {
        throw new RuntimeException('payment_events is unavailable');
    });

    $refund = app(RefundService::class)->recordProviderInitiatedRefund(
        $payment,
        150000,
        'event-store-refund-2',
        'Provider-initiated refund',
        'event-store-refund-key-2',
    );

    expect($refund)->not->toBeNull()
        ->and((int) $refund->amount_minor)->toBe(100000)
        ->and(PaymentEvent::query()->count())->toBe(0);
});

/**
 * The deferral decision, at the seam that discriminates it. Row presence after a rollback
 * does not: a write made directly inside the transaction would roll back too. What only
 * deferral gives is that nothing is written while the money transaction still holds its
 * locks, so the in-transaction count is the assertion the design rests on.
 */
it('writes no row inside the money transaction and none at all when it rolls back', function (): void {
    $payment = eventStoreRefundablePayment();

    try {
        DB::transaction(function () use ($payment): void {
            app(PaymentEventRecorder::class)->record(
                PaymentEvent::REFUND_PROVIDER_AMOUNT_TRUNCATED,
                PaymentEvent::SEVERITY_ERROR,
                payment: $payment,
                amountMinor: 150000,
            );

            expect(PaymentEvent::query()->count())->toBe(0);

            throw new DomainException('the ledger write failed');
        });
    } catch (DomainException) {
        // Deliberately not RuntimeException: PHPUnit's ExpectationFailedException extends
        // it, so catching that would swallow the assertion above and make this unfailable.
    }

    expect(PaymentEvent::query()->count())->toBe(0);
});

it('writes a row immediately for an event raised outside any transaction', function (): void {
    $payment = eventStoreRefundablePayment();

    app(PaymentEventRecorder::class)->record(
        PaymentEvent::REFUND_AMOUNT_CLAMPED,
        PaymentEvent::SEVERITY_ERROR,
        payment: $payment,
        amountMinor: 150000,
    );

    $row = PaymentEvent::query()->latest('id')->firstOrFail();

    expect($row->event)->toBe(PaymentEvent::REFUND_AMOUNT_CLAMPED)
        ->and((int) $row->payment_id)->toBe((int) $payment->getKey())
        ->and((int) $row->user_id)->toBe((int) $payment->user_id)
        ->and((int) $row->provider_id)->toBe((int) $payment->provider_id);
});

it('keeps the row a committed transaction produced, written only after the commit', function (): void {
    $payment = eventStoreRefundablePayment();

    DB::transaction(function () use ($payment): void {
        app(PaymentEventRecorder::class)->record(
            PaymentEvent::REFUND_PROVIDER_AMOUNT_TRUNCATED,
            PaymentEvent::SEVERITY_ERROR,
            payment: $payment,
            amountMinor: 150000,
        );

        expect(PaymentEvent::query()->count())->toBe(0);
    });

    expect(PaymentEvent::query()->where('event', PaymentEvent::REFUND_PROVIDER_AMOUNT_TRUNCATED)->count())->toBe(1);
});

/**
 * The context map goes through the same redaction the delivery audit trail applies. A
 * secret is replaced outright; a personal identifier keeps its one-way trace so two
 * accounts stay distinguishable in a reconciliation.
 */
it('stores no secret and no raw personal identifier in the context', function (): void {
    app(PaymentEventRecorder::class)->record(
        PaymentEvent::WEBHOOK_REFUSED_CLICK,
        PaymentEvent::SEVERITY_ERROR,
        providerCode: 'click',
        context: [
            'reason' => 'signature_invalid',
            'secret_key' => 'click-secret-value',
            'email' => 'buyer@example.test',
            'nested' => ['sign_string' => 'abc123', 'phone' => '+998901234567'],
        ],
    );

    $context = PaymentEvent::query()->latest('id')->firstOrFail()->context;

    expect($context['reason'])->toBe('signature_invalid')
        ->and($context['secret_key'])->toBe(AuditTrace::REDACTED)
        ->and($context['nested']['sign_string'])->toBe(AuditTrace::REDACTED)
        ->and($context['email'])->toBe(AuditTrace::of('buyer@example.test'))
        ->and($context['email'])->not->toContain('buyer@example.test')
        ->and($context['nested']['phone'])->not->toContain('998901234567');
});

it('refuses an unrecognised severity by storing the loudest one', function (): void {
    app(PaymentEventRecorder::class)->record(
        PaymentEvent::INVARIANT_VIOLATION,
        'debug',
    );

    expect(PaymentEvent::query()->latest('id')->firstOrFail()->severity)->toBe(PaymentEvent::SEVERITY_ERROR);
});

it('refuses to modify or delete a recorded event through the model', function (): void {
    app(PaymentEventRecorder::class)->record(
        PaymentEvent::INVARIANT_VIOLATION,
        PaymentEvent::SEVERITY_ERROR,
    );

    $row = PaymentEvent::query()->latest('id')->firstOrFail();

    expect(fn () => $row->forceFill(['severity' => PaymentEvent::SEVERITY_WARNING])->save())
        ->toThrow(RuntimeException::class)
        ->and(fn () => $row->delete())->toThrow(RuntimeException::class)
        ->and(PaymentEvent::query()->count())->toBe(1);
});

it('previews the retention sweep without deleting and applies it only past the window', function (): void {
    $inside = PaymentEvent::query()->create([
        'event' => PaymentEvent::INVARIANT_VIOLATION,
        'severity' => PaymentEvent::SEVERITY_ERROR,
        'created_at' => now()->subDays(729),
    ]);
    $outside = PaymentEvent::query()->create([
        'event' => PaymentEvent::INVARIANT_VIOLATION,
        'severity' => PaymentEvent::SEVERITY_ERROR,
        'created_at' => now()->subDays(731),
    ]);

    test()->artisan('billing:prune-payment-events')->assertExitCode(0);
    expect(PaymentEvent::query()->count())->toBe(2);

    test()->artisan('billing:prune-payment-events --apply')->assertExitCode(0);

    expect(PaymentEvent::query()->whereKey($inside->getKey())->exists())->toBeTrue()
        ->and(PaymentEvent::query()->whereKey($outside->getKey())->exists())->toBeFalse();
});

/**
 * The window is a floor, not a setting: a mis-set or emptied environment value must not
 * shorten a money-dispute trail below the financial audit policy.
 */
it('keeps the financial audit window when the configured retention is shorter', function (): void {
    config(['edugames.payments.events.retention_days' => 30]);

    $row = PaymentEvent::query()->create([
        'event' => PaymentEvent::INVARIANT_VIOLATION,
        'severity' => PaymentEvent::SEVERITY_ERROR,
        'created_at' => now()->subDays(400),
    ]);

    test()->artisan('billing:prune-payment-events --apply')->assertExitCode(0);

    expect(PaymentEvent::query()->whereKey($row->getKey())->exists())->toBeTrue();
});
