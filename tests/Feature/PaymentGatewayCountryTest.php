<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\User;
use App\Services\Auth\IpLocationService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\Webhooks\WebhookSourceGate;
use App\Support\RequestCountry;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    config(['edugames.payments.click.allowed_ips' => ['198.51.100.0/24']]);
    config(['edugames.payments.paynet.allowed_ips' => ['192.0.2.5']]);
});

function pgcLookupReturns(array $byIp): void
{
    app()->instance(IpLocationService::class, new class($byIp) extends IpLocationService
    {
        public function __construct(private readonly array $byIp) {}

        public function details(string $ipAddress): array
        {
            return $this->byIp[$ipAddress] ?? [];
        }
    });

    app()->forgetInstance(RequestCountry::class);
}

function pgcClearingMigration(): object
{
    return require base_path('database/migrations/2026_10_25_220000_clear_gateway_purchase_country.php');
}

it('recognises an address inside any configured callback allowlist', function (): void {
    $gate = app(WebhookSourceGate::class);

    expect($gate->isProviderAddress('198.51.100.40'))->toBeTrue()
        ->and($gate->isProviderAddress('192.0.2.5'))->toBeTrue()
        ->and($gate->isProviderAddress('203.0.113.7'))->toBeFalse()
        ->and($gate->isProviderAddress(null))->toBeFalse()
        ->and($gate->isProviderAddress(''))->toBeFalse()
        ->and($gate->isProviderAddress('not-an-address'))->toBeFalse();
});

it('answers false for every address when no rail is configured', function (): void {
    config(['edugames.payments.click.allowed_ips' => []]);
    config(['edugames.payments.paynet.allowed_ips' => []]);

    expect(app(WebhookSourceGate::class)->isProviderAddress('198.51.100.40'))->toBeFalse();
});

it('withholds the purchase country when the address is the gateway\'s own', function (): void {
    pgcLookupReturns(['198.51.100.40' => ['country_code' => 'uz']]);
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $intent = app(CheckoutService::class)->createProviderOriginIntent(
        $user,
        $plan,
        'click',
        (int) $plan->price_minor,
        ['merchant_trans_id' => 'probe-'.Str::lower((string) Str::ulid())],
        null,
        '198.51.100.40',
        currency: 'UZS',
    );

    $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();

    expect($intent->country_code)->toBeNull()
        ->and($payment->country_code)->toBeNull()
        ->and($intent->client_ip)->toBe('198.51.100.40')
        ->and($intent->geoip_context['gateway_source'] ?? null)->toBeTrue()
        ->and($intent->geoip_context['country_code'] ?? null)->toBe('uz');
});

it('still stamps the country when the address is the payer\'s own', function (): void {
    pgcLookupReturns(['203.0.113.7' => ['country_code' => 'us']]);
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $intent = app(CheckoutService::class)->createProviderOriginIntent(
        $user,
        $plan,
        'click',
        (int) $plan->price_minor,
        ['merchant_trans_id' => 'probe-'.Str::lower((string) Str::ulid())],
        null,
        '203.0.113.7',
        currency: 'UZS',
    );

    expect($intent->country_code)->toBe('US')
        ->and($intent->geoip_context['gateway_source'] ?? null)->toBeNull();
});

it('clears a country already stamped from a gateway address and keeps a real one', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $rows = [];

    foreach ([['198.51.100.40', 'UZ'], ['203.0.113.7', 'US'], [null, 'KZ']] as [$ip, $code]) {
        $intent = PaymentIntent::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'amount_minor' => 2900000,
            'currency' => 'UZS',
            'status' => 'pending',
            'client_ip' => $ip,
        ]);

        $intent->newQuery()->whereKey($intent->getKey())->update(['country_code' => $code]);
        $rows[] = $intent;
    }

    pgcClearingMigration()->up();

    expect($rows[0]->fresh()->country_code)->toBeNull()
        ->and($rows[0]->fresh()->client_ip)->toBe('198.51.100.40')
        ->and($rows[1]->fresh()->country_code)->toBe('US')
        ->and($rows[2]->fresh()->country_code)->toBe('KZ');
});

it('ignores an allowlist entry that would match every address', function (): void {
    $gate = app(WebhookSourceGate::class);

    config(['edugames.payments.click.allowed_ips' => ['0.0.0.0/0'], 'edugames.payments.paynet.allowed_ips' => []]);
    expect($gate->isProviderAddress('203.0.113.9'))->toBeFalse();

    config(['edugames.payments.click.allowed_ips' => ['::/0']]);
    expect($gate->isProviderAddress('2001:db8::1'))->toBeFalse();

    config(['edugames.payments.click.allowed_ips' => ['0.0.0.0/0', '198.51.100.0/24']]);
    expect($gate->isProviderAddress('203.0.113.9'))->toBeFalse()
        ->and($gate->isProviderAddress('198.51.100.40'))->toBeTrue();
});

it('marks the cleared row so a replayed backfill cannot re-stamp it', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'amount_minor' => 2900000,
        'currency' => 'UZS',
        'status' => 'pending',
        'client_ip' => '198.51.100.40',
        'geoip_context' => ['country_code' => 'uz'],
    ]);

    $intent->newQuery()->whereKey($intent->getKey())->update(['country_code' => 'UZ']);

    pgcClearingMigration()->up();

    expect($intent->fresh()->country_code)->toBeNull()
        ->and($intent->fresh()->geoip_context['gateway_source'] ?? null)->toBeTrue();

    $backfill = require base_path('database/migrations/2026_10_24_120000_add_country_code_to_payment_tables.php');
    $backfill->up();

    expect($intent->fresh()->country_code)->toBeNull();
});

it('refuses to roll the gateway clearing back', function (): void {
    expect(fn () => pgcClearingMigration()->down())
        ->toThrow(RuntimeException::class, 'forward-only');
});
