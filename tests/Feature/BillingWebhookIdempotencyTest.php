<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Billing\WebhookAuditService;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

it('rejects a click webhook whose signature does not verify', function (): void {
    [, $plan, , $intent] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-BADSIG-001',
        'transaction_param' => 'CLICK-BADSIG-001',
        'order_id' => 'CLICK-BADSIG-001',
    ], 'CLICK-BADSIG-001');

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $payload = [
        'click_trans_id' => 40001,
        'service_id' => 'service-1',
        'click_paydoc_id' => 50001,
        'merchant_trans_id' => 'CLICK-BADSIG-001',
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
        'sign_string' => str_repeat('0', 32),
    ];

    postJson('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', -1);

    expect($intent->fresh()->status)->toBe('pending')
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

it('rejects a click webhook carrying a mismatched service id', function (): void {
    [, $plan, , $intent] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-BADSVC-001',
        'transaction_param' => 'CLICK-BADSVC-001',
        'order_id' => 'CLICK-BADSVC-001',
    ], 'CLICK-BADSVC-001');

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $payload = [
        'click_trans_id' => 40002,
        'service_id' => 'WRONG-SERVICE',
        'click_paydoc_id' => 50002,
        'merchant_trans_id' => 'CLICK-BADSVC-001',
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret');

    postJson('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', -8);

    expect($intent->fresh()->status)->toBe('pending')
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

it('treats a replayed click completion as an idempotent success without double confirming', function (): void {
    [$user, $plan, , $intent, $payment] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-REPLAY-001',
        'transaction_param' => 'CLICK-REPLAY-001',
        'order_id' => 'CLICK-REPLAY-001',
    ], 'CLICK-REPLAY-001');

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $prepare = [
        'click_trans_id' => 40003,
        'service_id' => 'service-1',
        'click_paydoc_id' => 50003,
        'merchant_trans_id' => 'CLICK-REPLAY-001',
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $prepare['sign_string'] = signClickWebhook($prepare, 'click-secret');

    $prepared = postJson('/payments/click/webhook', $prepare)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $complete = array_merge($prepare, [
        'merchant_prepare_id' => $prepared->json('merchant_prepare_id'),
        'action' => 1,
        'error' => 0,
    ]);
    $complete['sign_string'] = signClickWebhook($complete, 'click-secret', true);

    postJson('/payments/click/webhook', $complete)
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);

    // Replay the exact same completion callback (as Click does on timeout).
    postJson('/payments/click/webhook', $complete)
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect(PaymentTransaction::query()->where('external_id', '40003')->where('status', 'paid')->count())->toBe(1)
        ->and(Payment::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', SubscriptionStatus::Active->value)->count())->toBe(1);
});

it('returns 201 and does not double confirm a replayed paynet PerformTransaction', function (): void {
    [$user, $plan, , $intent, $payment] = idempotencyBoundIntent('paynet', [
        'account' => 'PAYNET-REPLAY-001',
        'order_id' => 'PAYNET-REPLAY-001',
    ], 'PAYNET-REPLAY-001');

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 91,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '990100',
            'amount' => (int) $plan->price_minor,
            'fields' => [
                'account' => 'PAYNET-REPLAY-001',
                'order_id' => 'PAYNET-REPLAY-001',
                'username' => $user->username,
            ],
        ],
    ];

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('result.providerTrnId', $payment->id);

    expect($intent->fresh()->status)->toBe('paid');

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error.code', 201);

    expect(PaymentTransaction::query()->where('external_id', '990100')->count())->toBe(1)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', SubscriptionStatus::Active->value)->count())->toBe(1);
});

it('rejects a paynet webhook presenting invalid HTTP basic auth', function (): void {
    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $this->withBasicAuth('paynet-user', 'wrong-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 92,
            'method' => 'GetStatement',
            'params' => ['serviceId' => 'paynet-service'],
        ])
        ->assertStatus(401)
        ->assertHeader('WWW-Authenticate', 'Basic realm="Paynet"');

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('keeps a processed webhook event from being downgraded on replay', function (): void {
    $audit = app(WebhookAuditService::class);

    $audit->record('click', 'evt-idem-1', ['action' => 1, 'sign_string' => 'secret'], 'processed');
    $audit->record('click', 'evt-idem-1', ['action' => 1, 'sign_string' => 'secret'], 'received');

    $event = WebhookEvent::query()->where('external_event_id', 'evt-idem-1')->sole();

    expect(WebhookEvent::query()->where('external_event_id', 'evt-idem-1')->count())->toBe(1)
        ->and($event->status)->toBe('processed')
        ->and($event->processed_at)->not->toBeNull()
        ->and(data_get($event->payload, 'sign_string'))->toBe('[redacted]')
        ->and($audit->wasProcessed('click', 'evt-idem-1'))->toBeTrue()
        ->and($audit->wasProcessed('click', 'evt-unknown'))->toBeFalse();
});

it('keeps username-bound webhook identifiers traceable without storing the raw value', function (): void {
    $audit = app(WebhookAuditService::class);

    $audit->record('click', 'evt-trace-1', [
        'merchant_trans_id' => 'billing_trace_user',
        'transaction_param' => 'billing_trace_user',
        'order_id' => 'billing_trace_user',
        'account' => 'billing_trace_user',
        'username' => 'billing_trace_user',
        'sign_string' => 'secret-signature',
    ], 'received');

    $event = WebhookEvent::query()->where('external_event_id', 'evt-trace-1')->sole();
    $trace = data_get($event->payload, 'merchant_trans_id');

    expect($trace)->toBeString()
        ->and($trace)->toStartWith('[trace:')
        ->and($trace)->not->toBe('billing_trace_user')
        ->and(data_get($event->payload, 'transaction_param'))->toBe($trace)
        ->and(data_get($event->payload, 'order_id'))->toBe($trace)
        ->and(data_get($event->payload, 'account'))->toBe($trace)
        ->and(data_get($event->payload, 'username'))->toBe($trace)
        ->and(data_get($event->payload, 'sign_string'))->toBe('[redacted]');
});

/**
 * Regression: safeProviderPayload() blanket-redacts every key containing
 * "username"/"name"/"email"/"phone", and maskAuditIdentifiers() then traced the
 * literal "[redacted]". That produced one constant token for every user, so the
 * audit trail could no longer tell two accounts apart nor correlate the fields
 * of a single callback — the exact property the trace exists to provide.
 */
it('gives every username-bound field of one callback the same correlatable trace', function (): void {
    $audit = app(WebhookAuditService::class);

    $audit->record('click', 'evt-corr-1', [
        'merchant_trans_id' => 'billing_corr_user',
        'transaction_param' => 'billing_corr_user',
        'order_id' => 'billing_corr_user',
        'account' => 'billing_corr_user',
        'username' => 'billing_corr_user',
        'sign_string' => 'secret-signature',
    ], 'received');

    $payload = WebhookEvent::query()->where('external_event_id', 'evt-corr-1')->sole()->payload;
    $trace = (string) data_get($payload, 'merchant_trans_id');

    expect($trace)->toStartWith('[trace:')
        ->and($trace)->not->toContain('redacted');

    foreach (['transaction_param', 'order_id', 'account', 'username'] as $field) {
        expect(data_get($payload, $field))->toBe($trace, "{$field} must carry the same trace");
    }

    // Secrets stay fully redacted, and the raw identifier never lands anywhere.
    expect(data_get($payload, 'sign_string'))->toBe('[redacted]')
        ->and(json_encode($payload))->not->toContain('billing_corr_user');
});

it('keeps two different accounts distinguishable in the audit trail', function (): void {
    $audit = app(WebhookAuditService::class);

    foreach (['alpha_account', 'beta_account'] as $index => $username) {
        $audit->record('click', 'evt-distinct-'.$index, [
            'merchant_trans_id' => $username,
            'username' => $username,
        ], 'received');
    }

    $first = WebhookEvent::query()->where('external_event_id', 'evt-distinct-0')->sole()->payload;
    $second = WebhookEvent::query()->where('external_event_id', 'evt-distinct-1')->sole()->payload;

    expect(data_get($first, 'username'))->not->toBe(data_get($second, 'username'))
        ->and(data_get($first, 'merchant_trans_id'))->not->toBe(data_get($second, 'merchant_trans_id'));
});
