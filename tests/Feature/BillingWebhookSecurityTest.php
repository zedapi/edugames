<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Billing\CheckoutService;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function createBoundIntent(string $providerCode, array $binding): array
{
    $user = User::factory()->create([
        'email_verified_at' => now(),
    ]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => $providerCode,
        'name' => strtoupper($providerCode),
        'is_active' => true,
    ]);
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
            'provider_binding' => $binding,
        ],
        'expires_at' => now()->addHour(),
    ]);
    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    return [$user, $plan, $provider, $intent->fresh(['payment', 'provider']), $payment];
}

function captureLockQueries(callable $callback): array
{
    $connection = DB::connection();
    $originalGrammar = $connection->getQueryGrammar();
    $queries = [];

    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return $value ? '/* for update */' : '';
        }
    });

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        $callback();
    } finally {
        $connection->setQueryGrammar($originalGrammar);
    }

    return $queries;
}

it('rejects click webhooks whose merchant_trans_id is not bound to a local intent', function (): void {
    [, $plan, , $intent] = createBoundIntent('click', [
        'merchant_trans_id' => 'BOUND-CLICK-INTENT',
        'transaction_param' => 'BOUND-CLICK-INTENT',
        'order_id' => 'BOUND-CLICK-INTENT',
    ]);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $payload = [
        'click_trans_id' => 10001,
        'service_id' => 'service-1',
        'click_paydoc_id' => 20002,
        'merchant_trans_id' => 'WRONG-INTENT-ID',
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $payload['sign_string'] = md5(
        (string) $payload['click_trans_id']
        .$payload['service_id']
        .'click-secret'
        .$payload['merchant_trans_id']
        .$payload['amount']
        .$payload['action']
        .$payload['sign_time']
    );

    postJson('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', -5);

    expect($intent->fresh()->status)->toBe('pending');
    expect(PaymentTransaction::query()->count())->toBe(0);
});

it('cancels a prepared click transaction without relying on a missing legacy sanitizer helper', function (): void {
    [, $plan, $provider, $intent, $payment] = createBoundIntent('click', [
        'merchant_trans_id' => 'BOUND-CLICK-CANCEL',
        'transaction_param' => 'BOUND-CLICK-CANCEL',
        'order_id' => 'BOUND-CLICK-CANCEL',
    ]);

    $intent->forceFill([
        'public_id' => 'BOUND-CLICK-CANCEL',
        'metadata' => array_merge($intent->metadata ?? [], [
            'merchant_reference' => 'BOUND-CLICK-CANCEL',
            'provider_binding' => [
                'merchant_trans_id' => 'BOUND-CLICK-CANCEL',
                'transaction_param' => 'BOUND-CLICK-CANCEL',
                'order_id' => 'BOUND-CLICK-CANCEL',
            ],
        ]),
    ])->save();

    $transaction = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '30001',
        'status' => 'prepared',
        'amount_minor' => $plan->price_minor,
        'payload' => ['prepared' => true],
    ]);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $payload = [
        'click_trans_id' => 30001,
        'service_id' => 'service-1',
        'click_paydoc_id' => 20002,
        'merchant_trans_id' => 'BOUND-CLICK-CANCEL',
        'merchant_prepare_id' => $transaction->id,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 1,
        'error' => -5017,
        'sign_time' => (string) now()->timestamp,
    ];
    $payload['sign_string'] = md5(
        (string) $payload['click_trans_id']
        .$payload['service_id']
        .'click-secret'
        .$payload['merchant_trans_id']
        .$payload['merchant_prepare_id']
        .$payload['amount']
        .$payload['action']
        .$payload['sign_time']
    );

    postJson('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', -9);

    expect($intent->fresh()->status)->toBe('cancelled');
    expect($payment->fresh()->status)->toBe(PaymentStatus::Cancelled);
    expect($transaction->fresh()->status)->toBe('cancelled');
});

it('locks click billing rows before cancelling a prepared transaction', function (): void {
    [, $plan, $provider, $intent, $payment] = createBoundIntent('click', [
        'merchant_trans_id' => 'BOUND-CLICK-LOCKS',
        'transaction_param' => 'BOUND-CLICK-LOCKS',
        'order_id' => 'BOUND-CLICK-LOCKS',
    ]);

    $intent->forceFill([
        'public_id' => 'BOUND-CLICK-LOCKS',
        'metadata' => array_merge($intent->metadata ?? [], [
            'merchant_reference' => 'BOUND-CLICK-LOCKS',
            'provider_binding' => [
                'merchant_trans_id' => 'BOUND-CLICK-LOCKS',
                'transaction_param' => 'BOUND-CLICK-LOCKS',
                'order_id' => 'BOUND-CLICK-LOCKS',
            ],
        ]),
    ])->save();

    $transaction = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '30011',
        'status' => 'prepared',
        'amount_minor' => $plan->price_minor,
        'payload' => ['prepared' => true],
    ]);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $payload = [
        'click_trans_id' => 30011,
        'service_id' => 'service-1',
        'click_paydoc_id' => 20002,
        'merchant_trans_id' => 'BOUND-CLICK-LOCKS',
        'merchant_prepare_id' => $transaction->id,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 1,
        'error' => -5017,
        'sign_time' => (string) now()->timestamp,
    ];
    $payload['sign_string'] = md5(
        (string) $payload['click_trans_id']
        .$payload['service_id']
        .'click-secret'
        .$payload['merchant_trans_id']
        .$payload['merchant_prepare_id']
        .$payload['amount']
        .$payload['action']
        .$payload['sign_time']
    );

    $queries = captureLockQueries(function () use ($payload): void {
        postJson('/payments/click/webhook', $payload)
            ->assertOk()
            ->assertJsonPath('error', -9);
    });

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "payment_transactions"')
        && str_contains($sql, '/* for update */')))->toBeTrue()
        ->and(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "payments"')
            && str_contains($sql, '/* for update */')))->toBeTrue()
        ->and(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "payment_intents"')
            && str_contains($sql, '/* for update */')))->toBeTrue();
});

it('accepts legacy click retries even when sign_time is older than the old local window', function (): void {
    [, $plan, , $intent] = createBoundIntent('click', [
        'merchant_trans_id' => 'BOUND-CLICK-STALE',
        'transaction_param' => 'BOUND-CLICK-STALE',
        'order_id' => 'BOUND-CLICK-STALE',
    ]);

    $intent->forceFill([
        'public_id' => 'BOUND-CLICK-STALE',
        'metadata' => array_merge($intent->metadata ?? [], [
            'merchant_reference' => 'BOUND-CLICK-STALE',
            'provider_binding' => [
                'merchant_trans_id' => 'BOUND-CLICK-STALE',
                'transaction_param' => 'BOUND-CLICK-STALE',
                'order_id' => 'BOUND-CLICK-STALE',
            ],
        ]),
    ])->save();

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
        'edugames.payments.click.sign_window_seconds' => 300,
    ]);

    $payload = [
        'click_trans_id' => 30002,
        'service_id' => 'service-1',
        'click_paydoc_id' => 20002,
        'merchant_trans_id' => 'BOUND-CLICK-STALE',
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->subMinutes(10)->timestamp,
    ];
    $payload['sign_string'] = md5(
        (string) $payload['click_trans_id']
        .$payload['service_id']
        .'click-secret'
        .$payload['merchant_trans_id']
        .$payload['amount']
        .$payload['action']
        .$payload['sign_time']
    );

    postJson('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect($intent->fresh()->status)->toBe('pending');
    expect(PaymentTransaction::query()->where('external_id', '30002')->count())->toBe(1);
});

it('short-circuits duplicate processed click prepare callbacks', function (): void {
    [, $plan, $provider, $intent, $payment] = createBoundIntent('click', [
        'merchant_trans_id' => 'BOUND-CLICK-DUPLICATE',
        'transaction_param' => 'BOUND-CLICK-DUPLICATE',
        'order_id' => 'BOUND-CLICK-DUPLICATE',
    ]);

    $existing = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '30003',
        'status' => 'prepared',
        'amount_minor' => $plan->price_minor,
        'payload' => ['prepared' => true],
    ]);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $payload = [
        'click_trans_id' => 30003,
        'service_id' => 'service-1',
        'click_paydoc_id' => 20002,
        'merchant_trans_id' => 'BOUND-CLICK-DUPLICATE',
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $payload['sign_string'] = md5(
        (string) $payload['click_trans_id']
        .$payload['service_id']
        .'click-secret'
        .$payload['merchant_trans_id']
        .$payload['amount']
        .$payload['action']
        .$payload['sign_time']
    );

    app(\App\Services\Billing\WebhookAuditService::class)->record(
        'click',
        'click:0:30003:BOUND-CLICK-DUPLICATE',
        $payload,
        'processed',
    );

    postJson('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', 0)
        ->assertJsonPath('merchant_prepare_id', $existing->getKey());

    expect(PaymentTransaction::query()->where('external_id', '30003')->count())->toBe(1);
    expect($intent->fresh()->status)->toBe('pending');
});

it('confirms a paynet transaction against an existing pending intent instead of creating a new one', function (): void {
    [$user, $plan, , $intent, $payment] = createBoundIntent('paynet', [
        'account' => 'PAYNET-REF-001',
        'order_id' => 'PAYNET-REF-001',
    ]);

    $intent->forceFill([
        'public_id' => 'PAYNET-REF-001',
        'metadata' => array_merge($intent->metadata ?? [], [
            'merchant_reference' => 'PAYNET-REF-001',
            'provider_binding' => [
                'account' => 'PAYNET-REF-001',
                'order_id' => 'PAYNET-REF-001',
            ],
        ]),
    ])->save();

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 7,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '778899',
            'amount' => $plan->price_minor,
            'fields' => [
                'account' => 'PAYNET-REF-001',
                'order_id' => 'PAYNET-REF-001',
                'username' => $user->username,
            ],
        ],
    ];

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('result.providerTrnId', $payment->id);

    expect(PaymentIntent::query()->count())->toBe(1);
    expect(Payment::query()->count())->toBe(1);
    expect($intent->fresh()->status)->toBe('paid');
    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid);
    expect(PaymentTransaction::query()->where('external_id', '778899')->count())->toBe(1);
});

it('locks paynet billing rows before cancelling a pending transaction', function (): void {
    [, $plan, $provider, $intent, $payment] = createBoundIntent('paynet', [
        'account' => 'PAYNET-LOCK-001',
        'order_id' => 'PAYNET-LOCK-001',
    ]);

    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '778900',
        'status' => 'prepared',
        'amount_minor' => $plan->price_minor,
        'payload' => ['prepared' => true],
    ]);

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 8,
        'method' => 'CancelTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '778900',
        ],
    ];

    $queries = captureLockQueries(function () use ($payload): void {
        $this->withBasicAuth('paynet-user', 'paynet-pass')
            ->postJson('/payments/paynet/webhook', $payload)
            ->assertOk()
            ->assertJsonPath('result.transactionState', 2);
    });

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "payment_transactions"')
        && str_contains($sql, '/* for update */')))->toBeTrue()
        ->and(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "payments"')
            && str_contains($sql, '/* for update */')))->toBeTrue()
        ->and(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "payment_intents"')
            && str_contains($sql, '/* for update */')))->toBeTrue()
        ->and($intent->fresh()->status)->toBe('cancelled')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Cancelled);
});

it('does not keep the retired global pay webhook endpoint registered', function (): void {
    $postUris = collect(app('router')->getRoutes()->getRoutesByMethod()['POST'] ?? [])
        ->map(fn ($route): string => (string) $route->uri())
        ->values()
        ->all();

    expect($postUris)->not->toContain('payments/global-pay/webhook');
});

it('rejects paynet requests whose merchant service identity is missing or mismatched', function (string $label, ?string $serviceId): void {
    [$user, $plan, , $intent] = createBoundIntent('paynet', [
        'account' => 'PAYNET-SVC-001',
        'order_id' => 'PAYNET-SVC-001',
    ]);

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $params = [
        'transactionId' => '990001',
        'amount' => $plan->price_minor,
        'fields' => [
            'account' => 'PAYNET-SVC-001',
            'order_id' => 'PAYNET-SVC-001',
            'username' => $user->username,
        ],
    ];

    if ($serviceId !== null) {
        $params = ['serviceId' => $serviceId] + $params;
    }

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 91,
            'method' => 'PerformTransaction',
            'params' => $params,
        ])
        ->assertOk()
        ->assertJsonPath('error.code', 305);

    expect($intent->fresh()->status)->not->toBe('paid');
    expect(PaymentTransaction::query()->where('external_id', '990001')->count())->toBe(0);
})->with([
    ['omitted', null],
    ['empty', ''],
    ['mismatched', 'other-service'],
    ['whitespace-padded mismatch', ' paynet-service-x '],
]);

it('rejects paynet requests in production when no merchant service is configured', function (): void {
    createBoundIntent('paynet', [
        'account' => 'PAYNET-SVC-002',
        'order_id' => 'PAYNET-SVC-002',
    ]);

    config([
        'edugames.payments.paynet.service_id' => '',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => ['127.0.0.1'],
    ]);
    app()->detectEnvironment(fn (): string => 'production');

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 92,
            'method' => 'CheckTransaction',
            'params' => ['transactionId' => '990002'],
        ])
        ->assertOk()
        ->assertJsonPath('error.code', 305);
});

it('refuses every click callback in production when the allowlist is empty', function (): void {
    config(['edugames.payments.click.allowed_ips' => []]);
    app()->detectEnvironment(fn (): string => 'production');

    // `action` 99 discriminates: the gate answers -8 without reading it, and past the gate an
    // unsupported action answers -3. Asserting -8 on a well-formed action proves nothing, because
    // an incomplete payload answers -8 too.
    $this->withServerVariables(['REMOTE_ADDR' => '217.29.119.130'])
        ->postJson('/payments/click/webhook', ['action' => 99, 'click_trans_id' => '1', 'merchant_trans_id' => '1'])
        ->assertOk()
        ->assertJsonPath('error', -8);
});

it('accepts a click callback from an address inside a CIDR allowlist', function (): void {
    config(['edugames.payments.click.allowed_ips' => ['217.29.119.128/27', '84.54.83.222']]);
    app()->detectEnvironment(fn (): string => 'production');

    // -3 is reachable only past the IP gate: an unsupported action is judged after it,
    // while a refused address answers -8 without ever reading `action`.
    $this->withServerVariables(['REMOTE_ADDR' => '217.29.119.130'])
        ->postJson('/payments/click/webhook', ['action' => 99, 'click_trans_id' => '1', 'merchant_trans_id' => '1'])
        ->assertOk()
        ->assertJsonPath('error', -3);
});

it('refuses a click callback from an address outside the CIDR allowlist', function (): void {
    config(['edugames.payments.click.allowed_ips' => ['217.29.119.128/27', '84.54.83.222']]);
    app()->detectEnvironment(fn (): string => 'production');

    $this->withServerVariables(['REMOTE_ADDR' => '217.29.119.200'])
        ->postJson('/payments/click/webhook', ['action' => 99, 'click_trans_id' => '1', 'merchant_trans_id' => '1'])
        ->assertOk()
        ->assertJsonPath('error', -8);
});

it('accepts a paynet callback from an address inside a CIDR allowlist', function (): void {
    config([
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => ['5.133.120.40/29'],
    ]);
    app()->detectEnvironment(fn (): string => 'production');

    // 305 is the service-mismatch answer, judged after the IP gate; a refused address
    // answers -32600 before the envelope is read, so 305 is reachable only past it.
    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->withServerVariables(['REMOTE_ADDR' => '5.133.120.42'])
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 93,
            'method' => 'CheckTransaction',
            'params' => ['transactionId' => '990003'],
        ])
        ->assertOk()
        ->assertJsonPath('error.code', 305);
});

it('refuses a paynet callback from an address outside the CIDR allowlist', function (): void {
    config([
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => ['5.133.120.40/29'],
    ]);
    app()->detectEnvironment(fn (): string => 'production');

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->withServerVariables(['REMOTE_ADDR' => '5.133.120.50'])
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 94,
            'method' => 'CheckTransaction',
            'params' => ['transactionId' => '990004'],
        ])
        ->assertOk()
        ->assertJsonPath('error.code', -32600);

    expect(WebhookEvent::query()->count())->toBe(0);
});

/*
 * A typo in either shipped range is a total refusal in production that reads as configured: the list
 * is non-empty, and every callback is dropped before any signature check. `WebhookSourceGate::fault()`
 * now catches an entry that cannot match and a `/0` when `billing:open-rail` runs against the
 * production `.env`; this case is the other half, bounding the template step 1 builds that `.env`
 * from. Paynet's block is derived by hand from one observed address (O-130), not supplied.
 */
it('ships a webhook allowlist whose every entry parses and matches its own network', function (string $key): void {
    $line = collect(explode("\n", str_replace("\r\n", "\n", (string) file_get_contents(base_path('.env.example')))))
        ->first(fn (string $l): bool => str_starts_with($l, $key.'='));

    expect($line)->not->toBeNull();

    $entries = array_values(array_filter(array_map('trim', explode(',', substr((string) $line, strlen($key) + 1)))));

    expect($entries)->not->toBeEmpty();

    foreach ($entries as $entry) {
        $probe = str_contains($entry, '/') ? explode('/', $entry)[0] : $entry;

        expect(filter_var($probe, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))->not->toBeFalse("{$entry} is not IPv4")
            ->and(IpUtils::checkIp($probe, [$entry]))->toBeTrue("{$entry} does not match its own network");

        if (! str_contains($entry, '/')) {
            continue;
        }

        // Both assertions above pass on a range far wider than it reads: `IpUtils` takes `/0` as
        // every address and `/08` as `/8`, and each matches its own network. Width is pinned here
        // rather than in `billing:open-rail`, because only here is the shipped value known — the
        // floor moves the day a provider publishes something wider, as a deliberate edit.
        $prefix = explode('/', $entry, 2)[1];

        expect($prefix)->toMatch('/^(3[0-2]|[12][0-9]|[0-9])$/', "{$entry} has no plain 0-32 prefix")
            ->and((int) $prefix)->toBeGreaterThanOrEqual(24, "{$entry} is wider than a /24");
    }
})->with(['CLICK_WEBHOOK_ALLOWED_IPS', 'PAYNET_WEBHOOK_ALLOWED_IPS']);

it('covers the one observed Paynet source address with the range it ships', function (): void {
    config(['edugames.payments.paynet.allowed_ips' => ['109.207.244.0/24']]);

    expect(IpUtils::checkIp('109.207.244.62', (array) config('edugames.payments.paynet.allowed_ips')))->toBeTrue();
});

/*
 * SEC-07, the seam itself: the two files have to agree on `service_id`. `CheckoutService` resolved the
 * merchant through `merchant_code ?: service_id` while the webhook reads `service_id` alone, so this
 * configuration was purchasable and deaf at once — the payer is charged at Paynet and every delivery is
 * refused before any transaction is looked up. Asserting the 305 alone proves nothing; the pairing does.
 */
it('never calls the paynet rail purchasable on a configuration whose callbacks it would refuse', function (): void {
    config([
        'edugames.payments.paynet.service_id' => '',
        'edugames.payments.paynet.merchant_code' => '8765',
        'edugames.payments.paynet.checkout_url' => 'https://example.test/paynet',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => ['109.207.244.0/24'],
    ]);
    PaymentProvider::query()->updateOrCreate(['code' => 'paynet'], ['name' => 'Paynet', 'is_active' => true]);
    app()->detectEnvironment(fn (): string => 'production');

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->withServerVariables(['REMOTE_ADDR' => '109.207.244.62'])
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 95,
            'method' => 'CheckTransaction',
            'params' => ['serviceId' => '8765', 'transactionId' => '990005'],
        ])
        ->assertOk()
        ->assertJsonPath('error.code', 305);

    expect(app(CheckoutService::class)->isProviderAvailable('paynet'))->toBeFalse();
});

/*
 * ARCH-05/ARCH-06 of 2026-09-22-audit. The refusal that checklist step 20 greps is the only detector
 * of a wrong allowlist, so it has to name the source — and it has to name it as a network, because
 * raw client addresses are not written to application logs (`docs/ai/auth-session-security.md` →
 * Data Boundaries). The block is what an operator edits anyway: O-130's Paynet entry is a `/24`.
 */
it('names the refused network, never the raw address, on both rails', function (string $route, array $config, array $payload): void {
    config($config);
    app()->detectEnvironment(fn (): string => 'production');

    Log::spy();

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
        ->postJson($route, $payload)
        ->assertOk();

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message, array $context): bool {
            return str_ends_with($message, '.webhook_rejected')
                && ($context['reason'] ?? null) === 'ip_not_allowed'
                && ($context['ip_prefix'] ?? null) === '203.0.113.0'
                && ! in_array('203.0.113.77', $context, true);
        });
})->with([
    'click' => [
        '/payments/click/webhook',
        ['edugames.payments.click.allowed_ips' => ['109.207.244.0/24']],
        ['action' => 99, 'click_trans_id' => '1', 'merchant_trans_id' => '1'],
    ],
    'paynet' => [
        '/payments/paynet/webhook',
        [
            'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
            'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
            'edugames.payments.paynet.allowed_ips' => ['109.207.244.0/24'],
        ],
        ['jsonrpc' => '2.0', 'id' => 96, 'method' => 'CheckTransaction', 'params' => ['transactionId' => '990006']],
    ],
]);

it('answers a paynet perform that loses a deadlock with a retryable JSON-RPC error, not a 500', function (): void {
    [$user, $plan, , $intent] = createBoundIntent('paynet', [
        'account' => 'PAYNET-REF-DL',
        'order_id' => 'PAYNET-REF-DL',
    ]);

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    DB::beforeExecuting(function (string $sql): void {
        if (str_contains($sql, 'from "webhook_events"') && str_contains($sql, '"external_event_id"') && str_starts_with(strtolower($sql), 'select "id"')) {
            throw new \Illuminate\Database\QueryException('sqlite', $sql, [], new \PDOException('Deadlock found when trying to get lock; try restarting transaction'));
        }
    });

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 9,
            'method' => 'PerformTransaction',
            'params' => [
                'serviceId' => 'paynet-service',
                'transactionId' => '778900',
                'amount' => $plan->price_minor,
                'fields' => ['account' => 'PAYNET-REF-DL', 'order_id' => 'PAYNET-REF-DL', 'username' => $user->username],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('error.code', -32603);

    expect(PaymentTransaction::query()->where('external_id', '778900')->exists())->toBeFalse();
    expect($intent->fresh()->status)->not->toBe('paid');
});

it('opens the paynet perform claim transaction with the claim lock and re-reads the replay check under lock', function (): void {
    [$user, $plan] = createBoundIntent('paynet', [
        'account' => 'PAYNET-REF-ORDER',
        'order_id' => 'PAYNET-REF-ORDER',
    ]);

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    $log = [];
    Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$log): void {
        $log[] = 'BEGIN';
    });

    $queries = captureLockQueries(function () use ($user, $plan, &$log): void {
        DB::listen(function (QueryExecuted $query) use (&$log): void {
            $log[] = $query->sql;
        });

        $this->withBasicAuth('paynet-user', 'paynet-pass')
            ->postJson('/payments/paynet/webhook', [
                'jsonrpc' => '2.0',
                'id' => 11,
                'method' => 'PerformTransaction',
                'params' => [
                    'serviceId' => 'paynet-service',
                    'transactionId' => '778901',
                    'amount' => $plan->price_minor,
                    'fields' => ['account' => 'PAYNET-REF-ORDER', 'order_id' => 'PAYNET-REF-ORDER', 'username' => $user->username],
                ],
            ])
            ->assertOk();
    });

    $claim = collect($log)->search(fn (string $sql): bool => str_contains($sql, 'from "webhook_events"')
        && str_contains($sql, '"external_event_id"')
        && str_contains($sql, '/* for update */'));

    expect($claim)->not->toBeFalse()
        ->and($log[$claim - 1])->toBe('BEGIN');

    $replayCheck = collect($log)->slice($claim + 1)->first(fn (string $sql): bool => str_contains($sql, 'from "payment_transactions"')
        && str_contains($sql, '"external_id"'));

    expect($replayCheck)->toContain('/* for update */');
    expect($queries)->not->toBeEmpty();
});

it('opens the click prepare claim transaction with the claim lock and re-reads the existing transaction under lock', function (): void {
    [, $plan] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'BOUND-CLICK-CLAIM',
        'transaction_param' => 'BOUND-CLICK-CLAIM',
        'order_id' => 'BOUND-CLICK-CLAIM',
    ], 'BOUND-CLICK-CLAIM');

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $payload = [
        'click_trans_id' => 30111,
        'service_id' => 'service-1',
        'click_paydoc_id' => 20111,
        'merchant_trans_id' => 'BOUND-CLICK-CLAIM',
        'merchant_prepare_id' => 0,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'error' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret');

    $log = [];
    Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$log): void {
        $log[] = 'BEGIN';
    });

    captureLockQueries(function () use ($payload, &$log): void {
        DB::listen(function (QueryExecuted $query) use (&$log): void {
            $log[] = $query->sql;
        });

        postJson('/payments/click/webhook', $payload)
            ->assertOk()
            ->assertJsonPath('error', 0);
    });

    $claim = collect($log)->search(fn (string $sql): bool => str_contains($sql, 'from "webhook_events"')
        && str_contains($sql, '"external_event_id"')
        && str_contains($sql, '/* for update */'));

    expect($claim)->not->toBeFalse()
        ->and($log[$claim - 1])->toBe('BEGIN');

    $existingCheck = collect($log)->slice($claim + 1)->first(fn (string $sql): bool => str_contains($sql, 'from "payment_transactions"')
        && str_contains($sql, '"external_id"'));

    expect($existingCheck)->toContain('/* for update */');

    $firstIntentStatement = collect($log)->search(fn (string $sql): bool => str_contains($sql, '"payment_intents"'));
    expect($firstIntentStatement)->not->toBeFalse()
        ->and($firstIntentStatement)->toBeGreaterThan($claim);
});

it('answers a click prepare that loses a deadlock with a click error, not a 500', function (): void {
    [, $plan, , $intent] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'BOUND-CLICK-DL',
        'transaction_param' => 'BOUND-CLICK-DL',
        'order_id' => 'BOUND-CLICK-DL',
    ], 'BOUND-CLICK-DL');

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);

    $payload = [
        'click_trans_id' => 30112,
        'service_id' => 'service-1',
        'click_paydoc_id' => 20112,
        'merchant_trans_id' => 'BOUND-CLICK-DL',
        'merchant_prepare_id' => 0,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'error' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret');

    DB::beforeExecuting(function (string $sql): void {
        if (str_contains($sql, 'from "webhook_events"') && str_contains($sql, '"external_event_id"') && str_starts_with(strtolower($sql), 'select "id"')) {
            throw new \Illuminate\Database\QueryException('sqlite', $sql, [], new \PDOException('Deadlock found when trying to get lock; try restarting transaction'));
        }
    });

    postJson('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', -7);

    expect(PaymentTransaction::query()->where('external_id', '30112')->exists())->toBeFalse();
    expect($intent->fresh()->status)->toBe('pending');
});
