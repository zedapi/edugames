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
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function compatibilityPlan(string $code = 'premium'): Plan
{
    return Plan::query()->where('code', $code)->firstOrFail();
}

function compatibilityIntent(
    string $providerCode,
    array $binding = [],
    ?User $user = null,
    ?Plan $plan = null,
    ?string $publicId = null,
    ?int $amountMinor = null,
    string $status = 'pending',
): array {
    $user ??= User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'legacy_'.Str::lower(Str::random(8)),
    ]);
    $plan ??= compatibilityPlan();
    $provider = PaymentProvider::query()->create([
        'code' => $providerCode,
        'name' => strtoupper($providerCode),
        'is_active' => true,
    ]);
    $publicId ??= (string) Str::ulid();
    $amountMinor ??= (int) $plan->price_minor;

    $intent = PaymentIntent::query()->create([
        'public_id' => $publicId,
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => $status,
        'metadata' => [
            'merchant_reference' => $publicId,
            'provider_binding' => $binding,
            'amount_after_minor' => $amountMinor,
            'amount_before_minor' => $amountMinor,
            'discount_amount_minor' => 0,
            'provider_markup_amount_minor' => 0,
        ],
        'expires_at' => now()->addHour(),
        'confirmed_at' => $status === 'paid' ? now() : null,
    ]);

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => $status,
    ]);

    return [$user, $plan, $provider, $intent->fresh(['payment', 'provider', 'user', 'plan']), $payment];
}

function clickSignature(array $payload, string $secret, bool $complete = false): string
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

    return md5($base);
}

it('exposes click canonical and legacy aliases without 404 or 419 responses', function (): void {
    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    foreach ([
        '/payments/click/webhook',
        '/click_webhook.php',
        '/payments/click/advanced_shop.php',
        '/payments/click/advenced_shop.php',
    ] as $path) {
        $response = $this->post($path, [
            'action' => 0,
            'service_id' => 'service-1',
        ]);

        expect($response->getStatusCode(), $path)->not->toBe(404)
            ->and($response->getStatusCode(), $path)->not->toBe(419);
    }
});

it('does not expose retired global pay webhook aliases', function (): void {
    $postUris = collect(app('router')->getRoutes()->getRoutesByMethod()['POST'] ?? [])
        ->map(fn ($route): string => (string) $route->uri())
        ->values()
        ->all();

    expect($postUris)
        ->not->toContain('payments/global-pay/webhook')
        ->not->toContain('payments/checkout/webhook.php')
        ->not->toContain('api/global_pay_webhook.php');
});

it('exposes paynet canonical and legacy aliases without 404 or 419 responses', function (): void {
    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    foreach ([
        '/payments/paynet/webhook',
        '/paynet_webhook.php',
    ] as $path) {
        $response = $this
            ->withBasicAuth('paynet-user', 'paynet-pass')
            ->postJson($path, [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'GetStatement',
                'params' => [],
            ]);

        expect($response->getStatusCode(), $path)->not->toBe(404)
            ->and($response->getStatusCode(), $path)->not->toBe(419);
    }
});

it('completes the legacy click username flow through the advanced alias', function (): void {
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'legacy_click_username',
    ]);
    $plan = compatibilityPlan('premium');

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $prepare = [
        'click_trans_id' => 510001,
        'service_id' => 'service-1',
        'click_paydoc_id' => 880001,
        'merchant_trans_id' => $user->username,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->subMinutes(10)->timestamp,
    ];
    $prepare['sign_string'] = clickSignature($prepare, 'click-secret');

    $prepared = $this->post('/payments/click/advanced_shop.php', $prepare)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $complete = array_merge($prepare, [
        'merchant_prepare_id' => $prepared->json('merchant_prepare_id'),
        'action' => 1,
        'error' => 0,
    ]);
    $complete['sign_string'] = clickSignature($complete, 'click-secret', true);

    $this->post('/payments/click/advanced_shop.php', $complete)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $intent = PaymentIntent::query()->with(['payment', 'provider'])->sole();
    expect($intent->provider?->code)->toBe('click')
        ->and((int) $intent->amount_minor)->toBe((int) $plan->price_minor)
        ->and($intent->status)->toBe('paid')
        ->and($intent->payment?->status)->toBe(PaymentStatus::Paid)
        ->and(PaymentTransaction::query()->where('external_id', '510001')->where('status', 'paid')->count())->toBe(1);
});

it('completes the legacy click u{id} flow through the misspelled advenced alias', function (): void {
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'legacy_click_uid',
    ]);
    $plan = compatibilityPlan('plus');

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $prepare = [
        'click_trans_id' => 510002,
        'service_id' => 'service-1',
        'click_paydoc_id' => 880002,
        'merchant_trans_id' => 'u'.$user->getKey(),
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->subMinutes(10)->timestamp,
    ];
    $prepare['sign_string'] = clickSignature($prepare, 'click-secret');

    $prepared = $this->post('/payments/click/advenced_shop.php', $prepare)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $complete = array_merge($prepare, [
        'merchant_prepare_id' => $prepared->json('merchant_prepare_id'),
        'action' => 1,
        'error' => 0,
    ]);
    $complete['sign_string'] = clickSignature($complete, 'click-secret', true);

    $this->post('/payments/click/advenced_shop.php', $complete)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $intent = PaymentIntent::query()->with(['payment', 'provider'])->sole();
    expect((int) $intent->user_id)->toBe((int) $user->getKey())
        ->and($intent->provider?->code)->toBe('click')
        ->and($intent->status)->toBe('paid')
        ->and($intent->payment?->status)->toBe(PaymentStatus::Paid);
});

it('prefers a real u-prefixed username over the legacy click user id alias', function (): void {
    $numericTarget = User::factory()->create([
        'id' => 42,
        'email_verified_at' => now(),
        'username' => 'numeric_target_42',
    ]);
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'u42',
    ]);
    $plan = compatibilityPlan('plus');

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $prepare = [
        'click_trans_id' => 510102,
        'service_id' => 'service-1',
        'click_paydoc_id' => 880102,
        'merchant_trans_id' => $user->username,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->subMinutes(10)->timestamp,
    ];
    $prepare['sign_string'] = clickSignature($prepare, 'click-secret');

    $prepared = $this->post('/payments/click/advanced_shop.php', $prepare)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $complete = array_merge($prepare, [
        'merchant_prepare_id' => $prepared->json('merchant_prepare_id'),
        'action' => 1,
        'error' => 0,
    ]);
    $complete['sign_string'] = clickSignature($complete, 'click-secret', true);

    $this->post('/payments/click/advanced_shop.php', $complete)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $intent = PaymentIntent::query()->with(['payment', 'provider'])->sole();
    expect($intent->user_id)->toBe($user->getKey())
        ->and($intent->user_id)->not->toBe($numericTarget->getKey())
        ->and($intent->payment?->user_id)->toBe($user->getKey())
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', SubscriptionStatus::Active->value)->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $numericTarget->getKey())->count())->toBe(0);
});

it('completes a click public-intent flow from a JSON payload', function (): void {
    [, $plan, , $intent] = compatibilityIntent('click', [
        'merchant_trans_id' => 'CLICK-PUBLIC-INTENT-001',
        'transaction_param' => 'CLICK-PUBLIC-INTENT-001',
        'order_id' => 'CLICK-PUBLIC-INTENT-001',
    ], publicId: 'CLICK-PUBLIC-INTENT-001');

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $prepare = [
        'click_trans_id' => 510003,
        'service_id' => 'service-1',
        'click_paydoc_id' => 880003,
        'merchant_trans_id' => 'CLICK-PUBLIC-INTENT-001',
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $prepare['sign_string'] = clickSignature($prepare, 'click-secret');

    $prepared = $this->postJson('/payments/click/webhook', $prepare)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $complete = array_merge($prepare, [
        'merchant_prepare_id' => $prepared->json('merchant_prepare_id'),
        'action' => 1,
        'error' => 0,
    ]);
    $complete['sign_string'] = clickSignature($complete, 'click-secret', true);

    $this->postJson('/payments/click/webhook', $complete)
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($intent->payment?->fresh()->status)->toBe(PaymentStatus::Paid);
});

it('keeps click_card transactions bound to the click_card provider row', function (): void {
    [, $plan, $provider, $intent] = compatibilityIntent('click_card', [
        'merchant_trans_id' => 'CLICK-CARD-INTENT-001',
        'transaction_param' => 'CLICK-CARD-INTENT-001',
        'order_id' => 'CLICK-CARD-INTENT-001',
    ], publicId: 'CLICK-CARD-INTENT-001');

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $prepare = [
        'click_trans_id' => 510004,
        'service_id' => 'service-1',
        'click_paydoc_id' => 880004,
        'merchant_trans_id' => 'CLICK-CARD-INTENT-001',
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $prepare['sign_string'] = clickSignature($prepare, 'click-secret');

    $prepared = $this->postJson('/payments/click/webhook', $prepare)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $complete = array_merge($prepare, [
        'merchant_prepare_id' => $prepared->json('merchant_prepare_id'),
        'action' => 1,
        'error' => 0,
    ]);
    $complete['sign_string'] = clickSignature($complete, 'click-secret', true);

    $this->postJson('/payments/click/webhook', $complete)
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and(PaymentTransaction::query()->where('external_id', '510004')->sole()->provider_id)->toBe($provider->getKey())
        ->and(PaymentTransaction::query()
            ->where('external_id', '510004')
            ->whereHas('provider', fn ($query) => $query->where('code', 'click'))
            ->exists())->toBeFalse();
});

it('matches click_card username webhooks to the pending click_card intent', function (): void {
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'click_card_username',
    ]);

    [, $plan, $provider, $intent] = compatibilityIntent('click_card', [
        'merchant_trans_id' => $user->username,
        'transaction_param' => $user->username,
        'order_id' => $user->username,
    ], user: $user);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $prepare = [
        'click_trans_id' => 510005,
        'service_id' => 'service-1',
        'click_paydoc_id' => 880005,
        'merchant_trans_id' => $user->username,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $prepare['sign_string'] = clickSignature($prepare, 'click-secret');

    $prepared = $this->postJson('/payments/click/webhook', $prepare)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $complete = array_merge($prepare, [
        'merchant_prepare_id' => $prepared->json('merchant_prepare_id'),
        'action' => 1,
        'error' => 0,
    ]);
    $complete['sign_string'] = clickSignature($complete, 'click-secret', true);

    $this->postJson('/payments/click/webhook', $complete)
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and(PaymentTransaction::query()->where('external_id', '510005')->sole()->provider_id)->toBe($provider->getKey())
        ->and(PaymentTransaction::query()
            ->where('external_id', '510005')
            ->whereHas('provider', fn ($query) => $query->where('code', 'click'))
            ->exists())->toBeFalse();
});

it('returns paynet GetInformation for legacy single-key username fields', function (): void {
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'paynet_legacy_user',
        'name' => 'Legacy Paynet User',
    ]);

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 51,
        'method' => 'GetInformation',
        'params' => [
            'serviceId' => 'paynet-service',
            'fields' => [
                $user->username => '',
                'tariff' => 'premium',
            ],
        ],
    ];

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('result.status', '0')
        ->assertJsonPath('result.fields.username', $user->username)
        ->assertJsonPath('result.fields.name', 'Legacy P.')
        // Premium's tariff button, not its list price: the terminal collects buttons, so the
        // answer names the figure the buyer can actually be charged (O-287).
        ->assertJsonPath('result.fields.amount', 69000);
});

it('creates and confirms a paynet provider-origin intent from username-only fields', function (): void {
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'paynet_provider_origin',
    ]);
    $plan = compatibilityPlan('premium');

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 52,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '990001',
            'amount' => (int) $plan->price_minor,
            'fields' => [
                'username' => $user->username,
            ],
        ],
    ];

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('result.fields.username', $user->username);

    $intent = PaymentIntent::query()->with(['payment', 'provider'])->sole();
    expect($intent->provider?->code)->toBe('paynet')
        ->and((int) $intent->amount_minor)->toBe((int) $plan->price_minor)
        ->and($intent->status)->toBe('paid')
        ->and($intent->payment?->status)->toBe(PaymentStatus::Paid)
        ->and(PaymentTransaction::query()->where('external_id', '990001')->where('status', 'paid')->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', SubscriptionStatus::Active->value)->count())->toBe(1);
});

it('rejects a one-tiyin paynet mismatch against a bound pending intent', function (): void {
    [$user, $plan, , $intent] = compatibilityIntent('paynet', [
        'account' => 'PAYNET-RAW-MINOR-001',
        'order_id' => 'PAYNET-RAW-MINOR-001',
    ], publicId: 'PAYNET-RAW-MINOR-001');

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 53,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '990002',
            'amount' => (int) $plan->price_minor + 1,
            'fields' => [
                'account' => 'PAYNET-RAW-MINOR-001',
                'order_id' => 'PAYNET-RAW-MINOR-001',
                'username' => $user->username,
            ],
        ],
    ];

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error.code', 413);

    expect($intent->fresh()->status)->toBe('pending')
        ->and(PaymentTransaction::query()->where('external_id', '990002')->count())->toBe(0);
});

// A Paynet reversal now needs an approved support request from the authenticated
// account holder, and a provider-initiated cancel carries no such request. The
// webhook therefore refuses a settled transaction instead of reversing it.
it('refuses to cancel a paid paynet transaction through the webhook contract', function (): void {
    [$user, $plan, $provider, $intent, $payment] = compatibilityIntent(
        'paynet',
        [
            'account' => 'PAYNET-CANCEL-001',
            'order_id' => 'PAYNET-CANCEL-001',
        ],
        publicId: 'PAYNET-CANCEL-001',
        status: 'paid',
    );

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now(),
        'ends_at' => now()->addMonths(3),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonths(3),
    ]);

    $intent->forceFill([
        'status' => 'paid',
        'subscription_id' => $subscription->getKey(),
        'confirmed_at' => now(),
    ])->save();
    $payment->forceFill([
        'status' => 'paid',
        'subscription_id' => $subscription->getKey(),
        'external_transaction_id' => '990003',
    ])->save();

    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '990003',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => $plan->price_minor,
        'payload' => ['seeded' => true],
    ]);

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 54,
        'method' => 'CancelTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '990003',
        ],
    ];

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error.code', 501)
        ->assertJsonMissingPath('result');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and(PaymentTransaction::query()->where('external_id', '990003')->value('status'))->toBe('paid')
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0);
});

it('supports the remaining paynet JSON-RPC methods against legacy transaction rows', function (): void {
    [$user, $plan, $provider, $intent, $payment] = compatibilityIntent(
        'paynet',
        [
            'account' => 'PAYNET-METHODS-001',
            'order_id' => 'PAYNET-METHODS-001',
        ],
        publicId: 'PAYNET-METHODS-001',
        status: 'paid',
    );

    $payment->forceFill([
        'status' => 'paid',
        'external_transaction_id' => '990004',
    ])->save();

    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '990004',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => $plan->price_minor,
        'payload' => ['seeded' => true],
    ]);

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 55,
            'method' => 'CheckTransaction',
            'params' => [
                'serviceId' => 'paynet-service',
                'transactionId' => '990004',
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.transactionState', 1)
        ->assertJsonPath('result.providerTrnId', $payment->id);

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 56,
            'method' => 'GetStatement',
            'params' => [
                'serviceId' => 'paynet-service',
                'dateFrom' => now()->subDay()->toDateTimeString(),
                'dateTo' => now()->addDay()->toDateTimeString(),
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.statements.0.amount', (int) $plan->price_minor);

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 57,
            'method' => 'ChangePassword',
            'params' => [
                'serviceId' => 'paynet-service',
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.changed', true);
});
