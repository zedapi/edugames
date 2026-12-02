<?php

use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Support\AuditTrace;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
        'edugames.payments.paynet.service_id' => 'paynet-service-1',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    Log::spy();
});

function refusalClickSign(array $payload, string $secret): string
{
    $base = (string) $payload['click_trans_id']
        .(string) $payload['service_id']
        .$secret
        .(string) $payload['merchant_trans_id'];

    if ((int) $payload['action'] === 1) {
        $base .= (string) $payload['merchant_prepare_id'];
    }

    return md5($base.(string) $payload['amount'].(string) $payload['action'].(string) $payload['sign_time']);
}

function refusalClickPayload(array $overrides = []): array
{
    $payload = array_merge([
        'click_trans_id' => 90001,
        'service_id' => 'service-1',
        'click_paydoc_id' => 70001,
        'merchant_trans_id' => 'reference-nobody-holds',
        'amount' => '480.00',
        'action' => 0,
        'error' => 0,
        'error_note' => 'Success',
        'merchant_prepare_id' => 1,
        'sign_time' => '2026-09-10 10:00:00',
    ], $overrides);

    $payload['sign_string'] = refusalClickSign($payload, 'click-secret');

    return $payload;
}

function refusalClickIntent(string $status): PaymentIntent
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(
        ['code' => 'click'],
        ['name' => 'CLICK', 'is_active' => true],
    );
    $publicId = (string) Str::ulid();

    $intent = PaymentIntent::query()->create([
        'public_id' => $publicId,
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => $status,
        'metadata' => [
            'merchant_reference' => $publicId,
            'provider_binding' => ['merchant_trans_id' => $publicId],
        ],
        'expires_at' => now()->addHour(),
        'confirmed_at' => $status === 'paid' ? now() : null,
    ]);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => $status,
    ]);

    return $intent->fresh(['payment', 'provider']);
}

function refusalPreparedClickTransaction(PaymentIntent $intent, ?string $preparedReference = null): PaymentTransaction
{
    return PaymentTransaction::query()->create([
        'payment_id' => $intent->payment?->getKey(),
        'provider_id' => $intent->provider_id,
        'external_id' => '90010',
        'type' => 'charge',
        'status' => 'prepared',
        'amount_minor' => $intent->amount_minor,
        'payload' => ['merchant_trans_id' => $preparedReference ?? $intent->public_id],
    ]);
}

function refusalClickAmount(int $amountMinor): string
{
    return number_format($amountMinor / 100, 2, '.', '');
}

function refusalClickIntentWithoutPayment(string $status): PaymentIntent
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(
        ['code' => 'click'],
        ['name' => 'CLICK', 'is_active' => true],
    );

    return PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => $status,
        'expires_at' => $status === 'pending' ? now()->addHour() : now()->subHour(),
    ]);
}

function refusalPaidPaynetOrder(): PaymentIntent
{
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'paynet_'.Str::lower(Str::random(8)),
    ]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(
        ['code' => 'paynet'],
        ['name' => 'PAYNET', 'is_active' => true],
    );
    $publicId = (string) Str::ulid();

    $intent = PaymentIntent::query()->create([
        'public_id' => $publicId,
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => [
            'merchant_reference' => $publicId,
            'provider_binding' => ['account' => $publicId, 'order_id' => $publicId],
        ],
        'expires_at' => now()->addHour(),
        'confirmed_at' => now(),
    ]);

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'external_transaction_id' => '7200001',
        'paid_at' => now(),
    ]);

    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '7200001',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => $plan->price_minor,
        'payload' => ['seeded' => true],
    ]);

    return $intent->fresh(['payment', 'provider']);
}

function refusalPromoLimitedPaynetIntent(): PaymentIntent
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(
        ['code' => 'paynet'],
        ['name' => 'PAYNET', 'is_active' => true],
    );
    $promo = PromoCode::query()->create([
        'code' => 'REFUSALMAXED',
        'type' => 'percent',
        'value_minor' => 10000,
        'currency' => 'UZS',
        'max_uses' => 1,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);
    $promo->forceFill(['uses_count' => 1])->save();
    $publicId = (string) Str::ulid();

    $intent = PaymentIntent::query()->create([
        'public_id' => $publicId,
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => [
            'merchant_reference' => $publicId,
            'provider_binding' => ['account' => $publicId, 'order_id' => $publicId],
            'promo' => ['id' => $promo->getKey(), 'code' => $promo->code],
        ],
        'expires_at' => now()->addHour(),
    ]);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    return $intent->fresh(['payment', 'provider']);
}

function refusalPaynetPost(array $rpc): Illuminate\Testing\TestResponse
{
    return postJson('/payments/paynet/webhook', $rpc, [
        'Authorization' => 'Basic '.base64_encode('paynet-user:paynet-pass'),
    ]);
}

// retro-13: a fix to one branch of an enumerated seam closes only with a case iterating
// the enumeration. Every refusal exit the Click handler can reach without provider state
// is driven here, and each must leave a row an operator can still see.
it('records every unbound click refusal as refused and names the reason', function (array $overrides, string $reason): void {
    $payload = refusalClickPayload($overrides);

    if ($reason === 'signature_invalid') {
        $payload['sign_string'] = str_repeat('0', 32);
    }

    if ($reason === 'payload_incomplete') {
        unset($payload['sign_time']);
    }

    postJson('/payments/click/webhook', $payload)->assertOk();

    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($event->status)->toBe(WebhookEvent::STATUS_REFUSED)
        ->and(WebhookEvent::SETTLED_STATUSES)->not->toContain($event->status);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'click.webhook_refused'
            && ($context['reason'] ?? null) === $reason)
        ->once();
})->with([
    'action outside the protocol' => [['action' => 5], 'action_unsupported'],
    'required key absent' => [[], 'payload_incomplete'],
    'another merchant service' => [['service_id' => 'service-2'], 'service_mismatch'],
    'signature that does not verify' => [[], 'signature_invalid'],
    'amount that is not a number' => [['amount' => 'four hundred'], 'amount_unreadable'],
    'completion of a transaction never prepared' => [['action' => 1, 'click_trans_id' => 90002], 'transaction_unknown'],
]);

// The other half of the classification: a refusal the protocol expects settles instead,
// or Click's routine retry of a paid order would pin the triage badge on for good.
it('settles a click retry of an order already paid instead of refusing it', function (): void {
    $intent = refusalClickIntent('paid');

    postJson('/payments/click/webhook', refusalClickPayload([
        'merchant_trans_id' => $intent->public_id,
        'amount' => number_format((int) $intent->amount_minor / 100, 2, '.', ''),
    ]))->assertOk()->assertJsonPath('error', -4);

    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($event->status)->toBe(WebhookEvent::STATUS_IGNORED)
        ->and(WebhookEvent::SETTLED_STATUSES)->toContain($event->status);

    Log::shouldNotHaveReceived('error', fn (mixed $message): bool => $message === 'click.webhook_refused');
});

// retro-13: resolveClickIntent() collapses three populations into one null and the
// classification splits on them, so the enumeration is iterated. The payload amount
// matches no plan price, which is what keeps the resolved account unresolvable.
it('classifies an unresolved click reference by whether it names a real account', function (string $population, string $status, bool $answerable): void {
    $payload = refusalClickPayload();

    if ($population === 'account') {
        User::factory()->create([
            'username' => 'reference-nobody-holds',
            'email_verified_at' => now(),
        ]);
    }

    $intentStatus = match ($population) {
        'killed_intent' => 'cancelled',
        'open_intent' => 'pending',
        default => null,
    };

    if ($intentStatus !== null) {
        $payload = refusalClickPayload(['merchant_trans_id' => refusalClickIntentWithoutPayment($intentStatus)->public_id]);
    }

    postJson('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', -5);

    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($event->status)->toBe($status)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_REFUSED_CLICK)->count())
        ->toBe($answerable ? 1 : 0);

    if ($answerable) {
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context = []): bool => $message === 'click.webhook_refused'
                && ($context['reason'] ?? null) === 'intent_unresolved')
            ->once();

        return;
    }

    expect(WebhookEvent::SETTLED_STATUSES)->toContain($event->status);

    Log::shouldNotHaveReceived('error', fn (mixed $message): bool => $message === 'click.webhook_refused');
})->with([
    'reference naming a real account' => ['account', WebhookEvent::STATUS_REFUSED, true],
    'reference naming an intent this platform already killed' => ['killed_intent', WebhookEvent::STATUS_REFUSED, true],
    'reference naming an open intent no payment row backs' => ['open_intent', WebhookEvent::STATUS_REFUSED, true],
    'reference naming nobody' => ['nobody', WebhookEvent::STATUS_IGNORED, false],
]);

// The five refusal exits only a prepared transaction reaches, so the enumeration above is
// complete: every `refused()` call site has a row that drives it.
it('records every click refusal of a prepared transaction as refused and names the reason', function (string $exit, string $reason): void {
    $intent = refusalClickIntent('pending');
    $transaction = refusalPreparedClickTransaction($intent, $exit === 'complete_binding_mismatch' ? 'stale-reference' : null);
    $complete = [
        'action' => 1,
        'click_trans_id' => (int) $transaction->external_id,
        'merchant_prepare_id' => (int) $transaction->getKey(),
        'merchant_trans_id' => (string) $intent->public_id,
        'amount' => refusalClickAmount((int) $intent->amount_minor),
    ];

    $payload = refusalClickPayload(match ($exit) {
        'prepare_binding_mismatch' => ['click_trans_id' => 90011, 'merchant_trans_id' => (string) $intent->public_id, 'amount' => '1.00'],
        'complete_prepare_id_mismatch' => [...$complete, 'merchant_prepare_id' => (int) $transaction->getKey() + 1],
        'complete_reference_mismatch' => [...$complete, 'merchant_trans_id' => 'someone-else'],
        'complete_amount_mismatch' => [...$complete, 'amount' => '1.00'],
        'complete_binding_mismatch' => [...$complete, 'merchant_trans_id' => 'stale-reference'],
    });

    postJson('/payments/click/webhook', $payload)->assertOk();

    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($event->status)->toBe(WebhookEvent::STATUS_REFUSED)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_REFUSED_CLICK)->count())->toBe(1);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'click.webhook_refused'
            && ($context['reason'] ?? null) === $reason)
        ->once();
})->with([
    'prepare of an intent bound to another amount' => ['prepare_binding_mismatch', 'binding_mismatch'],
    'completion naming another prepare id' => ['complete_prepare_id_mismatch', 'transaction_unknown'],
    'completion naming another merchant reference' => ['complete_reference_mismatch', 'transaction_reference_mismatch'],
    'completion at another amount' => ['complete_amount_mismatch', 'amount_mismatch'],
    'completion whose prepared reference no longer binds the intent' => ['complete_binding_mismatch', 'binding_mismatch'],
]);

// One "Already paid" condition, one label: Complete settles it exactly as Prepare does.
it('settles a click completion of a second transaction against an order already paid', function (): void {
    $intent = refusalClickIntent('paid');
    $transaction = refusalPreparedClickTransaction($intent);

    postJson('/payments/click/webhook', refusalClickPayload([
        'action' => 1,
        'click_trans_id' => (int) $transaction->external_id,
        'merchant_prepare_id' => (int) $transaction->getKey(),
        'merchant_trans_id' => (string) $intent->public_id,
        'amount' => refusalClickAmount((int) $intent->amount_minor),
    ]))->assertOk()->assertJsonPath('error', -4);

    $event = WebhookEvent::query()->where('external_event_id', 'click:1:90010:'.AuditTrace::of($intent->public_id))->firstOrFail();

    expect($event->status)->toBe(WebhookEvent::STATUS_IGNORED)
        ->and($transaction->fresh()->status)->toBe('prepared');

    Log::shouldNotHaveReceived('error', fn (mixed $message): bool => $message === 'click.webhook_refused');
});

// The Click delivery key carries the account reference the payer typed, which on this rail is
// a username. retro-07: one delivery has one key, written by one path — the triage row an
// operator searches and the payment event they pivot to must hold the same string, or the
// pivot lands on nothing.
it('gives one click delivery one traced key across the audit row and the payment event', function (): void {
    User::factory()->create(['username' => 'reference-nobody-holds', 'email_verified_at' => now()]);

    postJson('/payments/click/webhook', refusalClickPayload())
        ->assertOk()
        ->assertJsonPath('error', -5);

    $row = PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_REFUSED_CLICK)->sole();
    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($row->external_id)->toBe('click:0:90001:'.AuditTrace::of('reference-nobody-holds'))
        ->and($event->external_event_id)->toBe($row->external_id)
        ->and($row->external_id)->not->toContain('reference-nobody-holds');
});

// retro-13: `ignored()` is an enumeration of six exits — two in prepare(), two in complete()
// and two in the answer prepare() gives for a click_trans_id it has already seen — and three
// of them had no case. Each is a refusal the protocol expects, so each settles without the
// refusal log and without a payment event, or Click's routine retries would pin the triage
// badge on for good.
it('settles every click delivery the protocol expects as ignored', function (string $exit, int $code): void {
    $payload = match ($exit) {
        'prepare_reference_nobody_holds' => refusalClickPayload(),
        'prepare_order_already_paid' => (function (): array {
            $intent = refusalClickIntent('paid');

            return refusalClickPayload([
                'merchant_trans_id' => (string) $intent->public_id,
                'amount' => refusalClickAmount((int) $intent->amount_minor),
            ]);
        })(),
        'prepare_retry_of_a_settled_transaction' => (function (): array {
            $intent = refusalClickIntent('paid');
            $transaction = refusalPreparedClickTransaction($intent);

            return refusalClickPayload([
                'click_trans_id' => (int) $transaction->external_id,
                'merchant_trans_id' => (string) $intent->public_id,
                'amount' => refusalClickAmount((int) $intent->amount_minor),
            ]);
        })(),
        'prepare_retry_of_a_cancelled_transaction' => (function (): array {
            $intent = refusalClickIntent('pending');
            $transaction = refusalPreparedClickTransaction($intent);
            $transaction->forceFill(['status' => 'cancelled'])->save();

            return refusalClickPayload([
                'click_trans_id' => (int) $transaction->external_id,
                'merchant_trans_id' => (string) $intent->public_id,
                'amount' => refusalClickAmount((int) $intent->amount_minor),
            ]);
        })(),
        'complete_order_already_paid' => (function (): array {
            $intent = refusalClickIntent('paid');
            $transaction = refusalPreparedClickTransaction($intent);

            return refusalClickPayload([
                'action' => 1,
                'click_trans_id' => (int) $transaction->external_id,
                'merchant_prepare_id' => (int) $transaction->getKey(),
                'merchant_trans_id' => (string) $intent->public_id,
                'amount' => refusalClickAmount((int) $intent->amount_minor),
            ]);
        })(),
        'complete_of_a_cancelled_transaction' => (function (): array {
            $intent = refusalClickIntent('pending');
            $transaction = refusalPreparedClickTransaction($intent);
            $transaction->forceFill(['status' => 'cancelled'])->save();

            return refusalClickPayload([
                'action' => 1,
                'click_trans_id' => (int) $transaction->external_id,
                'merchant_prepare_id' => (int) $transaction->getKey(),
                'merchant_trans_id' => (string) $intent->public_id,
                'amount' => refusalClickAmount((int) $intent->amount_minor),
            ]);
        })(),
    };

    postJson('/payments/click/webhook', $payload)->assertOk()->assertJsonPath('error', $code);

    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($event->status)->toBe(WebhookEvent::STATUS_IGNORED)
        ->and(WebhookEvent::SETTLED_STATUSES)->toContain($event->status)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_REFUSED_CLICK)->count())->toBe(0);

    Log::shouldNotHaveReceived('error', fn (mixed $message): bool => $message === 'click.webhook_refused');
})->with([
    'prepare naming a reference nobody holds' => ['prepare_reference_nobody_holds', -5],
    'prepare of a new transaction against an order already paid' => ['prepare_order_already_paid', -4],
    'prepare retried on a click_trans_id whose order is settled' => ['prepare_retry_of_a_settled_transaction', -4],
    'prepare retried on a click_trans_id already cancelled' => ['prepare_retry_of_a_cancelled_transaction', -9],
    'completion of a second transaction against an order already paid' => ['complete_order_already_paid', -4],
    'completion of a transaction already cancelled' => ['complete_of_a_cancelled_transaction', -9],
]);

it('logs a click delivery refused before authentication without storing a row for it', function (): void {
    config(['edugames.payments.click.allowed_ips' => ['203.0.113.9']]);

    postJson('/payments/click/webhook', refusalClickPayload())->assertOk();

    expect(WebhookEvent::query()->count())->toBe(0);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'click.webhook_rejected'
            && ($context['reason'] ?? null) === 'ip_not_allowed')
        ->once();
});

// retro-13: the Paynet classification is an enumeration too, and it is driven here end to
// end. A refusal is `refused` plus the `error` log plus one payment event, exactly as the
// Click rail records its own; a refusal the protocol expects settles with neither. The
// malformed envelope is answered after the `received` write, so it leaves a row like every
// other post-authentication refusal, and the cancel of a settled transaction is a refusal
// because this platform applies nothing and gives nothing back.
it('records every paynet refusal as refused with its log and its payment event', function (string $exit, string $status, ?string $reason): void {
    $rpc = match ($exit) {
        'malformed_envelope' => ['jsonrpc' => '1.0', 'id' => 31, 'method' => 'GetInformation', 'params' => ['serviceId' => 'paynet-service-1']],
        'unknown_method' => ['jsonrpc' => '2.0', 'id' => 32, 'method' => 'Unknown', 'params' => ['serviceId' => 'paynet-service-1']],
        'service_mismatch' => ['jsonrpc' => '2.0', 'id' => 33, 'method' => 'GetInformation', 'params' => ['serviceId' => 'other-service']],
        'unreadable_transaction' => ['jsonrpc' => '2.0', 'id' => 34, 'method' => 'PerformTransaction', 'params' => ['serviceId' => 'paynet-service-1', 'transactionId' => 'not-a-number']],
        'cancel_of_a_settled_transaction' => (function (): array {
            refusalPaidPaynetOrder();

            return [
                'jsonrpc' => '2.0',
                'id' => 35,
                'method' => 'CancelTransaction',
                'params' => ['serviceId' => 'paynet-service-1', 'transactionId' => '7200001'],
            ];
        })(),
        'lookup_of_an_unheld_payer' => ['jsonrpc' => '2.0', 'id' => 36, 'method' => 'GetInformation', 'params' => ['serviceId' => 'paynet-service-1', 'fields' => ['username' => 'nobody-here']]],
    };

    refusalPaynetPost($rpc)->assertOk();

    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($event->status)->toBe($status)
        ->and($event->status)->not->toBe(WebhookEvent::STATUS_PROCESSED)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_REFUSED_PAYNET)->count())
        ->toBe($reason === null ? 0 : 1);

    if ($reason === null) {
        expect(WebhookEvent::SETTLED_STATUSES)->toContain($event->status);

        Log::shouldNotHaveReceived('error', fn (mixed $message): bool => $message === 'paynet.webhook_refused');

        return;
    }

    expect(WebhookEvent::SETTLED_STATUSES)->not->toContain($event->status);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'paynet.webhook_refused'
            && ($context['reason'] ?? null) === $reason)
        ->once();
})->with([
    'envelope this rail cannot read' => ['malformed_envelope', WebhookEvent::STATUS_REFUSED, 'InvalidRequest'],
    'method this rail does not implement' => ['unknown_method', WebhookEvent::STATUS_REFUSED, 'Unknown'],
    'another merchant service' => ['service_mismatch', WebhookEvent::STATUS_REFUSED, 'ServiceId'],
    'payment naming an unreadable transaction' => ['unreadable_transaction', WebhookEvent::STATUS_REFUSED, 'PerformTransaction'],
    'cancel of a transaction this platform already settled' => ['cancel_of_a_settled_transaction', WebhookEvent::STATUS_REFUSED, 'CancelTransaction'],
    'lookup of a payer this platform does not hold' => ['lookup_of_an_unheld_payer', WebhookEvent::STATUS_IGNORED, null],
]);

it('settles a paynet perform of a second transaction against an order already paid', function (): void {
    $intent = refusalPaidPaynetOrder();

    refusalPaynetPost([
        'jsonrpc' => '2.0',
        'id' => 11,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service-1',
            'transactionId' => '7200002',
            'amount' => (int) $intent->amount_minor,
            'fields' => ['account' => $intent->public_id, 'order_id' => $intent->public_id],
        ],
    ])->assertOk()->assertJsonPath('error.code', 201);

    $event = WebhookEvent::query()->where('external_event_id', 'paynet:performtransaction:7200002')->firstOrFail();

    expect($event->status)->toBe(WebhookEvent::STATUS_IGNORED)
        ->and(PaymentTransaction::query()->where('external_id', '7200002')->count())->toBe(0);
});

// The exit that settles a delivery as applied inside its own transaction: it cancelled the
// order, so the seam that classifies the answer must not also file it as a refusal. The
// cancel of a settled transaction used to be labelled this way and applies nothing, so it
// now drives the refusal enumeration above instead.
it('keeps a paynet delivery the handler applied out of the refusal surfaces', function (string $exit, int $code): void {
    $rpc = match ($exit) {
        'promo_limit' => (function (): array {
            $intent = refusalPromoLimitedPaynetIntent();

            return [
                'jsonrpc' => '2.0',
                'id' => 21,
                'method' => 'PerformTransaction',
                'params' => [
                    'serviceId' => 'paynet-service-1',
                    'transactionId' => '7200011',
                    'amount' => (int) $intent->amount_minor,
                    'fields' => ['account' => $intent->public_id, 'order_id' => $intent->public_id],
                ],
            ];
        })(),
    };

    refusalPaynetPost($rpc)->assertOk()->assertJsonPath('error.code', $code);

    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($event->status)->toBe(WebhookEvent::STATUS_PROCESSED)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_REFUSED_PAYNET)->count())->toBe(0);

    Log::shouldNotHaveReceived('error', fn (mixed $message): bool => $message === 'paynet.webhook_refused');
})->with([
    'promo limit reached at confirmation' => ['promo_limit', 302],
]);

it('logs a paynet credential rejection without storing a row for it', function (): void {
    postJson('/payments/paynet/webhook', ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'GetInformation'], [
        'Authorization' => 'Basic '.base64_encode('paynet-user:wrong-pass'),
    ])->assertUnauthorized();

    expect(WebhookEvent::query()->count())->toBe(0);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'paynet.webhook_rejected'
            && ($context['reason'] ?? null) === 'basic_auth_failed')
        ->once();
});
