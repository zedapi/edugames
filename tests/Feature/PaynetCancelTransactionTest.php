<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Str;
use Monolog\Handler\NullHandler;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);
});

function paynetCancelProvider(): PaymentProvider
{
    return PaymentProvider::query()->firstOrCreate(
        ['code' => 'paynet'],
        ['name' => 'PAYNET', 'is_active' => true],
    );
}

/**
 * A settled Paynet order: paid intent, paid payment, paid charge row and the
 * active subscription the payment funded.
 *
 * @return array{0: User, 1: Payment, 2: Subscription, 3: PaymentTransaction}
 */
function paynetCancelScenario(
    string $externalId,
    ?User $user = null,
    string $planCode = 'premium',
    string $subscriptionSource = 'free',
): array {
    $provider = paynetCancelProvider();
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $user ??= User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'paynet_'.Str::lower(Str::random(8)),
    ]);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => $subscriptionSource,
        'starts_at' => now()->subDays(3),
        'ends_at' => now()->addMonths(12),
        'current_period_starts_at' => now()->subDays(3),
        'current_period_ends_at' => now()->addMonths(12),
    ]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => (int) $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'subscription_id' => $subscription->getKey(),
        'metadata' => ['merchant_reference' => $externalId],
        'expires_at' => now()->addHour(),
        'confirmed_at' => now(),
    ]);

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'subscription_id' => $subscription->getKey(),
        'amount_minor' => (int) $plan->price_minor,
        'currency' => 'UZS',
        'status' => PaymentStatus::Paid->value,
        'external_transaction_id' => $externalId,
        'paid_at' => now(),
    ]);

    $charge = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => $externalId,
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => (int) $plan->price_minor,
        'payload' => ['seeded' => true],
    ]);

    return [$user, $payment, $subscription, $charge];
}

function paynetCancelCall(string $externalId, array $extraParams = []): Illuminate\Testing\TestResponse
{
    return test()
        ->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 900,
            'method' => 'CancelTransaction',
            'params' => array_merge([
                'serviceId' => 'paynet-service',
                'transactionId' => $externalId,
            ], $extraParams),
        ]);
}

it('refuses cancellation even when the customer holds another paid payment', function (): void {
    [$user, $payment, $subscription] = paynetCancelScenario('7100001');

    $second = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $payment->plan_id,
        'provider_id' => $payment->provider_id,
        'amount_minor' => $payment->amount_minor,
        'currency' => 'UZS',
        'status' => PaymentStatus::Paid->value,
        'paid_at' => now(),
    ]);

    paynetCancelCall('7100001')
        ->assertOk()
        ->assertJsonPath('error.code', 501);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($second->fresh()->status)->toBe(PaymentStatus::Paid);
});

it('refuses a paid cancellation because refunds require an authenticated support request', function (): void {
    [, $payment, $subscription, $charge] = paynetCancelScenario('7100012');

    paynetCancelCall('7100012')
        ->assertOk()
        ->assertJsonPath('error.code', 501)
        ->assertJsonMissingPath('result');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($charge->fresh()->status)->toBe('paid');
});

it('refuses to reverse a payment whose subscription a later payment also funded', function (): void {
    [$user, $payment, $subscription] = paynetCancelScenario('7100010');
    $periodEnd = $subscription->current_period_ends_at;

    $renewal = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $payment->plan_id,
        'provider_id' => $payment->provider_id,
        'subscription_id' => $subscription->getKey(),
        'amount_minor' => $payment->amount_minor,
        'currency' => 'UZS',
        'status' => PaymentStatus::Paid->value,
        'paid_at' => now(),
    ]);

    paynetCancelCall('7100010')
        ->assertOk()
        ->assertJsonPath('error.code', 501)
        ->assertJsonMissingPath('result');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($renewal->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->fresh()->current_period_ends_at->toIso8601String())
        ->toBe($periodEnd->toIso8601String());
});

it('refuses paid cancellations regardless of the lifetime allowance state', function (): void {
    [$user, $first] = paynetCancelScenario('7100002');

    paynetCancelCall('7100002')->assertOk()->assertJsonPath('error.code', 501);
    expect($first->fresh()->status)->toBe(PaymentStatus::Paid);

    [, $second, $secondSubscription, $secondCharge] = paynetCancelScenario('7100003', user: $user);

    paynetCancelCall('7100003')
        ->assertOk()
        ->assertJsonPath('error.code', 501)
        ->assertJsonMissingPath('result');

    expect($second->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($secondCharge->fresh()->status)->toBe('paid')
        ->and($secondSubscription->fresh()->status)->toBe(SubscriptionStatus::Active);
});

it('leaves the paid subscription active when direct cancellation is refused', function (): void {
    [$user, , $subscription] = paynetCancelScenario('7100004');

    paynetCancelCall('7100004')->assertOk()->assertJsonPath('error.code', 501);

    $reversed = $subscription->fresh();

    expect($reversed->status)->toBe(SubscriptionStatus::Active)
        ->and($reversed->current_period_ends_at->isAfter(now()))->toBeTrue()
        ->and($user->fresh()->activeSubscription()->exists())->toBeTrue();
});

it('reports a reversed payment as cancelled and a never-settled charge row as not found', function (): void {
    [, $payment, , $charge] = paynetCancelScenario('7100005');
    $payment->forceFill(['status' => PaymentStatus::Refunded->value])->save();

    $check = function (string $externalId): Illuminate\Testing\TestResponse {
        return test()
            ->withBasicAuth('paynet-user', 'paynet-pass')
            ->postJson('/payments/paynet/webhook', [
                'jsonrpc' => '2.0',
                'id' => 901,
                'method' => 'CheckTransaction',
                'params' => ['serviceId' => 'paynet-service', 'transactionId' => $externalId],
            ]);
    };

    $check('7100005')->assertOk()->assertJsonPath('result.transactionState', 2);

    $charge->forceFill(['status' => 'prepared'])->save();
    $payment->forceFill(['status' => PaymentStatus::Pending->value])->save();

    $check('7100005')->assertOk()->assertJsonPath('result.transactionState', 3);

    $check('7199999')->assertOk()->assertJsonPath('error.code', 203);
});

it('drops a reversed payment from the reconciliation statement', function (): void {
    [, $payment] = paynetCancelScenario('7100006');

    $statement = function (): Illuminate\Testing\TestResponse {
        return test()
            ->withBasicAuth('paynet-user', 'paynet-pass')
            ->postJson('/payments/paynet/webhook', [
                'jsonrpc' => '2.0',
                'id' => 902,
                'method' => 'GetStatement',
                'params' => [
                    'serviceId' => 'paynet-service',
                    'dateFrom' => now()->subDay()->toDateTimeString(),
                    'dateTo' => now()->addDay()->toDateTimeString(),
                ],
            ]);
    };

    $statement()->assertOk()->assertJsonCount(1, 'result.statements');

    $payment->forceFill(['status' => PaymentStatus::Refunded->value])->save();

    $statement()->assertOk()->assertJsonCount(0, 'result.statements');
});

/**
 * @param  array<int, int>  $externalIds
 */
function paynetStatementOf(array $externalIds): Illuminate\Testing\TestResponse
{
    [, $payment] = paynetCancelScenario('7300000');
    PaymentTransaction::query()->where('payment_id', $payment->getKey())->delete();

    foreach (array_chunk($externalIds, 500) as $chunk) {
        PaymentTransaction::query()->insert(array_map(fn (int $externalId): array => [
            'payment_id' => $payment->getKey(),
            'provider_id' => $payment->provider_id,
            'external_id' => (string) $externalId,
            'type' => 'charge',
            'status' => 'paid',
            'amount_minor' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ], $chunk));
    }

    return test()
        ->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 903,
            'method' => 'GetStatement',
            'params' => [
                'serviceId' => 'paynet-service',
                'dateFrom' => now()->toDateString(),
                'dateTo' => now()->toDateString(),
            ],
        ])
        ->assertOk();
}

function paynetStatementWarnings(): ArrayObject
{
    config()->set('logging.channels.paynet_statement_capture', ['driver' => 'monolog', 'handler' => NullHandler::class, 'level' => 'debug']);
    Log::setDefaultDriver('paynet_statement_capture');
    $warnings = new ArrayObject;
    Log::listen(function (MessageLogged $message) use ($warnings): void {
        if ($message->level === 'warning') {
            $warnings->append([$message->message, $message->context]);
        }
    });

    return $warnings;
}

it('lists the statement in the order the charges were recorded', function (): void {
    $warnings = paynetStatementWarnings();
    $response = paynetStatementOf([7300009, 7300003, 7300007, 7300001]);

    expect($response->json('result.statements.*.transactionId'))->toBe([7300009, 7300003, 7300007, 7300001])
        ->and(array_keys($response->json('result.statements.0')))->toBe(['amount', 'providerTrnId', 'transactionId', 'timestamp'])
        ->and($warnings->getArrayCopy())->toBe([]);
});

it('warns once when a statement reaches its row limit', function (int $charges, int $expected): void {
    $warnings = paynetStatementWarnings();
    $response = paynetStatementOf(range(7400001, 7400000 + $charges));

    expect($response->json('result.statements'))->toHaveCount(min($charges, 5000))
        ->and($warnings->getArrayCopy())->toBe(array_fill(0, $expected, [
            'paynet.statement_row_limit_reached',
            ['from' => now()->startOfDay()->toDateTimeString(), 'to' => now()->endOfDay()->toDateTimeString(), 'limit' => 5000],
        ]));
})->with([
    'one below the limit' => [4999, 0],
    'at the limit' => [5000, 1],
    'above the limit' => [5001, 1],
]);

it('answers an unknown cancellation target with code 203', function (): void {
    paynetCancelScenario('7100007');

    paynetCancelCall('7188888')
        ->assertOk()
        ->assertJsonPath('error.code', 203);
});

it('answers an unreadable transaction time with code 414 and performs no cancellation', function (): void {
    [, $payment] = paynetCancelScenario('7100008');

    paynetCancelCall('7100008', ['transactionTime' => 'not-a-date-at-all'])
        ->assertOk()
        ->assertJsonPath('error.code', 414);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid);

    paynetCancelCall('7100008', ['timestamp' => 'Tue Dec 30 10:29:03 UZT 2025'])
        ->assertOk()
        ->assertJsonPath('error.code', 501);
});

/**
 * The lifetime refund allowance is one per user across every channel, so an admin-issued
 * refund spends the same slot a provider cancel would. Confirmed intentional by the owner
 * on 2026-08-21: it is what stops the same customer being refunded twice through two
 * different desks. Locked here because the guard reads only `status`, which makes the
 * cross-channel direction invisible at the call site.
 */
it('refuses a provider cancel once an admin refund has spent the lifetime allowance', function (): void {
    [$user, $refunded] = paynetCancelScenario('7100010');

    // A completed admin refund leaves exactly this state, whatever gateway carried it.
    $refunded->forceFill([
        'status' => PaymentStatus::Refunded->value,
        'refunded_at' => now(),
    ])->save();

    [, $later, $laterSubscription, $laterCharge] = paynetCancelScenario('7100011', user: $user);

    paynetCancelCall('7100011')
        ->assertOk()
        ->assertJsonPath('error.code', 501)
        ->assertJsonMissingPath('result');

    expect($later->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($laterCharge->fresh()->status)->toBe('paid')
        ->and($laterSubscription->fresh()->status)->toBe(SubscriptionStatus::Active);
});
