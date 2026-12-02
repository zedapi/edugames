<?php

use App\Models\Plan;
use App\Models\PlanProviderPrice;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
});

function planProviderRow(string $planCode = 'premium'): PlanProviderPrice
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();

    return PlanProviderPrice::query()
        ->where('plan_id', $plan->getKey())
        ->where('provider_code', LemonSqueezyTestSupport::PROVIDER_CODE)
        ->firstOrFail();
}

it('quotes the plan price plus the delta while the row carries no absolute price', function (): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $resolved = app(CheckoutService::class)->resolvedPrice($plan, LemonSqueezyTestSupport::PROVIDER_CODE);

    expect($resolved['amount_minor'])->toBe((int) $plan->price_minor + LemonSqueezyTestSupport::PLAN_PRICES['premium']['markup'])
        ->and($resolved['currency'])->toBe('UZS')
        ->and($resolved['store_key'])->toBe('default')
        ->and($resolved['absolute'])->toBeFalse();
});

it('quotes the absolute price in its own currency and ignores the delta', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);

    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $resolved = app(CheckoutService::class)->resolvedPrice($plan, LemonSqueezyTestSupport::PROVIDER_CODE);

    expect($resolved['amount_minor'])->toBe(1199)
        ->and($resolved['currency'])->toBe('USD')
        ->and($resolved['store_key'])->toBe(LemonSqueezyTestSupport::USD_STORE_KEY)
        ->and($resolved['absolute'])->toBeTrue();
});

it('refuses a half-written price on write, in both directions', function (array $attributes): void {
    $row = planProviderRow();

    expect(fn () => $row->forceFill($attributes)->save())->toThrow(InvalidArgumentException::class);
})->with([
    'an amount with no currency' => [['price_minor' => 499, 'currency' => null]],
    'a currency with no amount' => [['price_minor' => null, 'currency' => 'USD']],
]);

it('refuses a currency the platform does not hold', function (): void {
    $row = planProviderRow();

    expect(fn () => $row->forceFill(['price_minor' => 499, 'currency' => 'EUR'])->save())
        ->toThrow(InvalidArgumentException::class);
});

/**
 * A raw insert reaches past the model, so the resolver treats a half-written row as no
 * absolute price at all — the rail that owns it refuses its own checkout, and the quote
 * stays total so the pricing page still renders.
 */
it('reads a half-written row as no absolute price rather than throwing in the quote', function (): void {
    $row = planProviderRow();
    DB::table('plan_provider_prices')->where('id', $row->getKey())->update(['price_minor' => 499, 'currency' => null]);

    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $resolved = app(CheckoutService::class)->resolvedPrice($plan, LemonSqueezyTestSupport::PROVIDER_CODE);

    expect($resolved['absolute'])->toBeFalse()
        ->and($resolved['currency'])->toBe('UZS');
});

/**
 * Only the international rail's adapter asserts the intent's currency against the store it
 * sends `custom_price` to. Every other rail bills soum from the same integer, so a dollar
 * figure there would be charged as tiyin: 4.99 soum for a $4.99 plan.
 */
it('refuses a non-soum price on a rail that bills soum', function (): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $row = PlanProviderPrice::query()->create([
        'plan_id' => $plan->getKey(),
        'provider_code' => 'click',
        'markup_minor' => 0,
        'provider_variant_id' => '',
    ]);

    expect(fn () => $row->forceFill(['price_minor' => 499, 'currency' => 'USD'])->save())
        ->toThrow(InvalidArgumentException::class);
});

it('reads a raw-inserted dollar row on a soum rail as no absolute price', function (): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    DB::table('plan_provider_prices')->insert([
        'plan_id' => $plan->getKey(),
        'provider_code' => 'click',
        'markup_minor' => 0,
        'price_minor' => 499,
        'currency' => 'USD',
        'store_key' => 'default',
        'provider_variant_id' => '',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $resolved = app(CheckoutService::class)->resolvedPrice($plan, 'click');

    expect($resolved['absolute'])->toBeFalse()
        ->and($resolved['currency'])->toBe('UZS')
        ->and($resolved['amount_minor'])->toBe((int) $plan->price_minor);
});

/**
 * SEC-22: the comment above the reader claims it applies the model's whole rule; it applied only
 * the rail half, so a currency the model refuses was honoured on the international rail.
 */
it('reads a raw-written currency the model refuses as no absolute price', function (): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $row = planProviderRow();

    DB::table('plan_provider_prices')
        ->where('id', $row->getKey())
        ->update(['price_minor' => 499, 'currency' => 'EUR', 'store_key' => LemonSqueezyTestSupport::USD_STORE_KEY]);

    $resolved = app(CheckoutService::class)->resolvedPrice($plan, LemonSqueezyTestSupport::PROVIDER_CODE);

    expect($resolved['absolute'])->toBeFalse()
        ->and($resolved['currency'])->toBe('UZS');
});

it('keeps an absolute soum price readable on a local rail', function (): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    PlanProviderPrice::query()->create([
        'plan_id' => $plan->getKey(),
        'provider_code' => 'click',
        'markup_minor' => 0,
        'price_minor' => 7_000_000,
        'currency' => 'UZS',
        'provider_variant_id' => '',
    ]);

    $resolved = app(CheckoutService::class)->resolvedPrice($plan, 'click');

    expect($resolved['absolute'])->toBeTrue()
        ->and($resolved['amount_minor'])->toBe(7_000_000)
        ->and($resolved['currency'])->toBe('UZS');
});

it('reads every plan and rail of a page in one query', function (): void {
    $plans = app(CheckoutService::class)->paidPlans();

    DB::enableQueryLog();
    $map = app(CheckoutService::class)->resolvedRailPricesByPlan($plans, ['paynet', LemonSqueezyTestSupport::PROVIDER_CODE]);
    $queries = collect(DB::getRawQueryLog())
        ->filter(fn (array $entry): bool => str_contains((string) $entry['raw_query'], 'plan_provider_prices'))
        ->count();
    DB::disableQueryLog();

    expect($queries)->toBe(1)
        ->and($map)->toHaveCount($plans->count());
});

it('defaults the store key of every row the migration carried over', function (): void {
    expect(planProviderRow()->store_key)->toBe('default');
});
