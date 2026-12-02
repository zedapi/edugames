<?php

use App\Models\Plan;
use App\Models\PlanProviderPrice;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::configureUsdStore();
});

function providerPriceRow(string $planCode = 'premium'): PlanProviderPrice
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();

    return PlanProviderPrice::query()
        ->where('plan_id', $plan->getKey())
        ->where('provider_code', LemonSqueezyTestSupport::PROVIDER_CODE)
        ->firstOrFail();
}

it('writes the absolute price, its currency, its store and the live variant together', function (): void {
    $this->artisan('billing:set-provider-price', [
        'plan' => 'premium',
        'provider' => LemonSqueezyTestSupport::PROVIDER_CODE,
        '--price-minor' => 1199,
        '--currency' => 'USD',
        '--store-key' => LemonSqueezyTestSupport::USD_STORE_KEY,
        '--variant-id' => 'variant-usd-1',
        '--confirm' => true,
    ])->assertExitCode(0);

    $row = providerPriceRow();

    expect($row->price_minor)->toBe(1199)
        ->and($row->currency)->toBe('USD')
        ->and($row->store_key)->toBe(LemonSqueezyTestSupport::USD_STORE_KEY)
        ->and($row->provider_variant_id)->toBe('variant-usd-1');
});

it('writes nothing without --confirm', function (): void {
    $this->artisan('billing:set-provider-price', [
        'plan' => 'premium',
        'provider' => LemonSqueezyTestSupport::PROVIDER_CODE,
        '--price-minor' => 1199,
        '--currency' => 'USD',
        '--store-key' => LemonSqueezyTestSupport::USD_STORE_KEY,
    ])->assertExitCode(0);

    expect(providerPriceRow()->price_minor)->toBeNull();
});

it('refuses a half-written price, an unknown currency and an unconfigured store', function (array $options): void {
    $this->artisan('billing:set-provider-price', array_merge([
        'plan' => 'premium',
        'provider' => LemonSqueezyTestSupport::PROVIDER_CODE,
        '--confirm' => true,
    ], $options))->assertExitCode(1);

    expect(providerPriceRow()->price_minor)->toBeNull()
        ->and(providerPriceRow()->currency)->toBeNull();
})->with([
    'an amount with no currency' => [['--price-minor' => 1199]],
    'a currency with no amount' => [['--currency' => 'USD']],
    'a currency the platform does not hold' => [['--price-minor' => 1199, '--currency' => 'EUR']],
    'a store nothing is configured for' => [['--price-minor' => 1199, '--currency' => 'USD', '--store-key' => 'nowhere']],
]);

/**
 * A dry run validates by the same rule a write would, so an operator never learns about a
 * half-written pair only after saving it.
 */
it('refuses a half-written price in a dry run too', function (): void {
    $this->artisan('billing:set-provider-price', [
        'plan' => 'premium',
        'provider' => LemonSqueezyTestSupport::PROVIDER_CODE,
        '--price-minor' => 1199,
    ])->assertExitCode(1);

    expect(providerPriceRow()->price_minor)->toBeNull();
});

/**
 * The configured currency is the unit `custom_price` is read in, so `--check` proves it
 * against the provider's own store record rather than trusting the local value.
 */
it('reports a store whose configured currency the provider contradicts', function (): void {
    Http::fake([
        'api.lemonsqueezy.com/v1/stores/*' => Http::response([
            'data' => ['attributes' => ['currency' => 'UZS']],
        ], 200),
    ]);

    $this->artisan('billing:open-rail', ['--check' => true])->assertExitCode(1);
});

it('reports a store whose configured currency the provider confirms', function (): void {
    Http::fake([
        'api.lemonsqueezy.com/v1/stores/'.LemonSqueezyTestSupport::USD_STORE_ID => Http::response([
            'data' => ['attributes' => ['currency' => 'USD']],
        ], 200),
        'api.lemonsqueezy.com/v1/stores/*' => Http::response([
            'data' => ['attributes' => ['currency' => 'UZS']],
        ], 200),
    ]);

    $this->artisan('billing:open-rail', ['--check' => true])->assertExitCode(0);
});
