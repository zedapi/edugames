<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentTransaction;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);
});

function clickPayOrder(string $reference, int $priceMinor, int $clickTransId): void
{
    $prepare = [
        'click_trans_id' => $clickTransId,
        'service_id' => 'service-1',
        'click_paydoc_id' => $clickTransId + 1000,
        'merchant_trans_id' => $reference,
        'amount' => Money::major($priceMinor),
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
}

it('refuses to prepare a second click transaction against an already paid order', function (): void {
    [$user, $plan, , $intent] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-DOUBLE-001',
        'transaction_param' => 'CLICK-DOUBLE-001',
        'order_id' => 'CLICK-DOUBLE-001',
    ], 'CLICK-DOUBLE-001');

    clickPayOrder('CLICK-DOUBLE-001', (int) $plan->price_minor, 41001);

    expect($intent->fresh()->status)->toBe('paid');

    $second = [
        'click_trans_id' => 41002,
        'service_id' => 'service-1',
        'click_paydoc_id' => 52002,
        'merchant_trans_id' => 'CLICK-DOUBLE-001',
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $second['sign_string'] = signClickWebhook($second, 'click-secret');

    postJson('/payments/click/webhook', $second)
        ->assertOk()
        ->assertJsonPath('error', -4);

    expect(PaymentTransaction::query()->where('external_id', '41002')->count())->toBe(0)
        ->and(Payment::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', SubscriptionStatus::Active->value)->count())->toBe(1);
});

it('refuses to complete a second click transaction prepared before the order was paid', function (): void {
    [$user, $plan, , $intent, $payment] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-DOUBLE-002',
        'transaction_param' => 'CLICK-DOUBLE-002',
        'order_id' => 'CLICK-DOUBLE-002',
    ], 'CLICK-DOUBLE-002');

    // Two attempts are prepared while the order is still open, as a payer retrying in a
    // second Click session produces.
    $prepareSecond = [
        'click_trans_id' => 42002,
        'service_id' => 'service-1',
        'click_paydoc_id' => 53002,
        'merchant_trans_id' => 'CLICK-DOUBLE-002',
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $prepareSecond['sign_string'] = signClickWebhook($prepareSecond, 'click-secret');

    $preparedSecond = postJson('/payments/click/webhook', $prepareSecond)
        ->assertOk()
        ->assertJsonPath('error', 0);

    clickPayOrder('CLICK-DOUBLE-002', (int) $plan->price_minor, 42001);

    expect($intent->fresh()->status)->toBe('paid');

    $completeSecond = array_merge($prepareSecond, [
        'merchant_prepare_id' => $preparedSecond->json('merchant_prepare_id'),
        'action' => 1,
        'error' => 0,
    ]);
    $completeSecond['sign_string'] = signClickWebhook($completeSecond, 'click-secret', true);

    postJson('/payments/click/webhook', $completeSecond)
        ->assertOk()
        ->assertJsonPath('error', -4);

    expect(PaymentTransaction::query()->where('external_id', '42002')->where('status', 'paid')->count())->toBe(0)
        ->and(PaymentTransaction::query()->where('status', 'paid')->count())->toBe(1)
        ->and(Payment::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', SubscriptionStatus::Active->value)->count())->toBe(1);
});

it('refuses a second paynet transaction against an already paid order', function (): void {
    [$user, $plan, , $intent, $payment] = idempotencyBoundIntent('paynet', [
        'account' => 'PAYNET-DOUBLE-001',
        'order_id' => 'PAYNET-DOUBLE-001',
    ], 'PAYNET-DOUBLE-001');

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 101,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '991000',
            'amount' => (int) $plan->price_minor,
            'fields' => [
                'account' => 'PAYNET-DOUBLE-001',
                'order_id' => 'PAYNET-DOUBLE-001',
                'username' => $user->username,
            ],
        ],
    ];

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('result.providerTrnId', $payment->id);

    expect($intent->fresh()->status)->toBe('paid');

    // A different transaction id for the same order: the provider would capture again.
    $second = $payload;
    $second['id'] = 102;
    $second['params']['transactionId'] = '991001';

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $second)
        ->assertOk()
        ->assertJsonPath('error.code', 201);

    expect(PaymentTransaction::query()->where('external_id', '991001')->count())->toBe(0)
        ->and(PaymentTransaction::query()->where('status', 'paid')->count())->toBe(1)
        ->and(Payment::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', SubscriptionStatus::Active->value)->count())->toBe(1);
});

/**
 * ARCH-03 (`reports/full-audit/2026-09-28-audit.md`): a transaction id Paynet already performed
 * is answered 201 before any order is resolved. The legacy username path creates an intent and a
 * payment for the account it names, so resolving first left one orphaned pair per replay.
 */
it('creates no order for a paynet transaction id that was already performed', function (string $who): void {
    [$user, $plan, , , $payment] = idempotencyBoundIntent('paynet', [
        'account' => 'PAYNET-REPLAY-001',
        'order_id' => 'PAYNET-REPLAY-001',
    ], 'PAYNET-REPLAY-001');
    $other = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'paynet_other_'.Str::lower(Str::random(6)),
    ]);

    $perform = fn (int $id, array $fields): array => [
        'jsonrpc' => '2.0',
        'id' => $id,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '992000',
            'amount' => (int) $plan->price_minor,
            'fields' => $fields,
        ],
    ];

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $perform(201, [
            'account' => 'PAYNET-REPLAY-001',
            'order_id' => 'PAYNET-REPLAY-001',
            'username' => $user->username,
        ]))
        ->assertOk()
        ->assertJsonPath('result.providerTrnId', $payment->id);

    $target = $who === 'another account' ? $other : $user;
    $intentsBefore = PaymentIntent::query()->count();
    $paymentsBefore = Payment::query()->count();

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $perform(202, ['username' => $target->username]))
        ->assertOk()
        ->assertJsonPath('error.code', 201);

    expect(PaymentIntent::query()->count())->toBe($intentsBefore)
        ->and(Payment::query()->count())->toBe($paymentsBefore)
        ->and(PaymentTransaction::query()->where('external_id', '992000')->count())->toBe(1);
})->with(['the same account', 'another account']);

/**
 * SEC-02 (`reports/full-audit/2026-09-28-security.md`): the replay check above is a read, so two
 * deliveries of one id in flight together would both pass it and each resolve an order. The id is
 * claimed first; a lock already held stands in for the delivery still being performed, and the
 * second one resolves nothing.
 */
it('resolves no order for a paynet transaction id another delivery is still performing', function (): void {
    [, $plan] = idempotencyBoundIntent('paynet', [
        'account' => 'PAYNET-INFLIGHT-001',
        'order_id' => 'PAYNET-INFLIGHT-001',
    ], 'PAYNET-INFLIGHT-001');
    $other = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'paynet_inflight_'.Str::lower(Str::random(6)),
    ]);

    $held = Cache::lock('paynet:perform:992100', 30);
    expect($held->get())->toBeTrue();

    $intentsBefore = PaymentIntent::query()->count();
    $paymentsBefore = Payment::query()->count();

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 301,
            'method' => 'PerformTransaction',
            'params' => [
                'serviceId' => 'paynet-service',
                'transactionId' => '992100',
                'amount' => (int) $plan->price_minor,
                'fields' => ['username' => $other->username],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('error.code', -32603);

    $held->release();

    expect(PaymentIntent::query()->count())->toBe($intentsBefore)
        ->and(Payment::query()->count())->toBe($paymentsBefore)
        ->and(PaymentTransaction::query()->where('external_id', '992100')->exists())->toBeFalse();
});

/**
 * QA-02 (`reports/full-audit/2026-10-03-qa.md`): if the durable audit row is gone before the
 * perform claim runs, the handler must refuse with -32603 (no order resolution).
 */
it('answers paynet perform with -32603 when the audit row is missing at claim time', function (): void {
    [, $plan] = idempotencyBoundIntent('paynet', [
        'account' => 'PAYNET-MISSING-AUDIT-001',
        'order_id' => 'PAYNET-MISSING-AUDIT-001',
    ], 'PAYNET-MISSING-AUDIT-001');
    $other = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'paynet_missing_audit_'.Str::lower(Str::random(6)),
    ]);

    $stripFirstAuditInsert = true;
    DB::listen(function (QueryExecuted $query) use (&$stripFirstAuditInsert): void {
        if (! $stripFirstAuditInsert) {
            return;
        }
        $sql = strtolower($query->sql);
        if (! str_contains($sql, 'insert') || ! str_contains($sql, 'webhook_events')) {
            return;
        }
        $stripFirstAuditInsert = false;
        WebhookEvent::query()->orderByDesc('id')->limit(1)->delete();
    });

    $intentsBefore = PaymentIntent::query()->count();
    $paymentsBefore = Payment::query()->count();

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 401,
            'method' => 'PerformTransaction',
            'params' => [
                'serviceId' => 'paynet-service',
                'transactionId' => '992200',
                'amount' => (int) $plan->price_minor,
                'fields' => ['username' => $other->username],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('error.code', -32603);

    expect(PaymentIntent::query()->count())->toBe($intentsBefore)
        ->and(Payment::query()->count())->toBe($paymentsBefore)
        ->and(PaymentTransaction::query()->where('external_id', '992200')->exists())->toBeFalse();
});
