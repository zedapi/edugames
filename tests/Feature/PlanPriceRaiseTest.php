<?php

use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\PlanSeatPrice;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PlanPriceCampaignService;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
});

function raiseMigration(string $file): object
{
    return require database_path('migrations/'.$file.'.php');
}

it('publishes the raised catalog price on every personal plan', function (string $code, int $expectedMinor): void {
    expect((int) Plan::query()->where('code', $code)->value('price_minor'))->toBe($expectedMinor);
})->with([
    'plus' => ['plus', 4_800_000],
    'premium' => ['premium', 9_600_000],
    'vip' => ['vip', 25_900_000],
]);

it('quotes each raised plan at its new base on a local rail', function (string $code, int $expectedMinor): void {
    $quote = app(CheckoutService::class)->quote(
        Plan::query()->where('code', $code)->firstOrFail(),
        User::factory()->create(),
        null,
        'click',
    );

    expect((int) $quote['base_amount_minor'])->toBe($expectedMinor)
        ->and((int) $quote['amount_after_minor'])->toBe($expectedMinor);
})->with([
    'plus' => ['plus', 4_800_000],
    'premium' => ['premium', 9_600_000],
    'vip' => ['vip', 25_900_000],
]);

it('drops the cached catalog so the raise cannot be quoted at the old price', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $plan->forceFill(['price_minor' => 2_900_000])->save();

    app(CheckoutService::class)->paidPlans();

    expect(Cache::has(Plan::PAID_PLANS_CACHE_KEY))->toBeTrue();

    raiseMigration('2026_11_20_100000_raise_personal_plan_prices')->up();

    expect(Cache::has(Plan::PAID_PLANS_CACHE_KEY))->toBeFalse()
        ->and((int) Plan::query()->where('code', 'plus')->value('price_minor'))->toBe(4_800_000);
});

it('leaves an existing frozen renewal amount where the subscription opened it', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $plan->forceFill(['price_minor' => 2_900_000])->save();

    $subscription = Subscription::query()->create([
        'user_id' => User::factory()->create()->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => true,
        'renewal_amount_minor' => 2_900_000,
    ]);

    raiseMigration('2026_11_20_100000_raise_personal_plan_prices')->up();

    expect((int) $subscription->fresh()->renewal_amount_minor)->toBe(2_900_000)
        ->and((int) Plan::query()->where('code', 'plus')->value('price_minor'))->toBe(4_800_000);
});

/**
 * A campaign stores a reduction against the raised price, so the rollback has to take the
 * campaign with it: plus would otherwise be charged 2 900 000 − 1 900 000 = 1 000 000, which no
 * guard refuses because the reduction is still below the base.
 */
it('withdraws the launch campaign when the price rollback restores the old catalog', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $campaign = PlanPriceCampaign::query()->create([
        'plan_id' => $plan->getKey(),
        'name' => 'Launch',
        'amount_minor' => 1_900_000,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDay(),
        'hold_minutes' => 10,
        'is_active' => true,
    ]);

    raiseMigration('2026_11_20_100000_raise_personal_plan_prices')->down();

    expect((int) $plan->refresh()->price_minor)->toBe(2_900_000)
        ->and((bool) $campaign->refresh()->is_active)->toBeFalse()
        ->and(app(PlanPriceCampaignService::class)->resolvableCampaigns())->toBeEmpty();
});

/**
 * Order, not only outcome: while the restored price is being written there must be no live
 * reduction calibrated against the raised one, not even for the interval between two writes.
 */
it('withdraws the campaign before it restores the price, never the other way round', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    PlanPriceCampaign::query()->create([
        'plan_id' => $plan->getKey(),
        'name' => 'Launch',
        'amount_minor' => 1_900_000,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDay(),
        'hold_minutes' => 10,
        'is_active' => true,
    ]);

    $activeWhenPriceWritten = [];

    Plan::updated(function (Plan $saved) use (&$activeWhenPriceWritten): void {
        $activeWhenPriceWritten[(string) $saved->code] = PlanPriceCampaign::query()->where('is_active', true)->count();
    });

    raiseMigration('2026_11_20_100000_raise_personal_plan_prices')->down();

    expect($activeWhenPriceWritten)->not->toBeEmpty()
        ->and(array_unique(array_values($activeWhenPriceWritten)))->toBe([0])
        ->and((int) $plan->refresh()->price_minor)->toBe(2_900_000);
});

/**
 * Atomicity, not only order: a failure part way through the rollback must leave the catalog
 * whole — the raise standing and the campaign still live — rather than a half-restored price
 * list with the reduction already withdrawn.
 */
it('leaves the catalog whole when the price rollback fails part way through', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $campaign = PlanPriceCampaign::query()->create([
        'plan_id' => $plan->getKey(),
        'name' => 'Launch',
        'amount_minor' => 1_900_000,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDay(),
        'hold_minutes' => 10,
        'is_active' => true,
    ]);

    Plan::updating(function (Plan $saved): void {
        if ((string) $saved->code === 'premium') {
            throw new RuntimeException('the rollback failed part way through');
        }
    });

    expect(fn () => raiseMigration('2026_11_20_100000_raise_personal_plan_prices')->down())
        ->toThrow(RuntimeException::class);

    expect((int) $plan->refresh()->price_minor)->toBe(4_800_000)
        ->and((bool) $campaign->refresh()->is_active)->toBeTrue();
});

it('leaves the three-band ladder reachable at its top band', function (): void {
    $plan = Plan::query()->where('code', 'team')->firstOrFail();

    expect($plan->seatPrices()->pluck('min_seats')->all())->toBe([3, 10, 30])
        ->and((int) app(OrganizationQuoteService::class)->resolveBand($plan, 99)?->min_seats)->toBe(30);
});

it('removes the superseded seat bands when the ladder migration runs over them', function (): void {
    $plan = Plan::query()->where('code', 'team')->firstOrFail();

    PlanSeatPrice::query()->create([
        'plan_id' => $plan->getKey(),
        'min_seats' => 50,
        'max_seats' => 99,
        'unit_price_minor' => 15_900_000,
    ]);

    expect((int) app(OrganizationQuoteService::class)->resolveBand($plan->refresh(), 99)?->min_seats)->toBe(50);

    raiseMigration('2026_11_20_100100_apply_three_band_team_seat_ladder')->up();

    expect($plan->refresh()->seatPrices()->pluck('min_seats')->all())->toBe([3, 10, 30])
        ->and((int) app(OrganizationQuoteService::class)->quote($plan, 99)['unit_price_minor'])->toBe(15_920_000);
});

it('quotes the same gross on the card and the invoice channel, with VAT extracted', function (int $seats): void {
    $plan = Plan::query()->where('code', 'team')->firstOrFail();
    $quotes = app(OrganizationQuoteService::class);

    $card = $quotes->quote($plan, $seats, OrganizationQuoteService::CHANNEL_CARD);
    $invoice = $quotes->quote($plan, $seats, OrganizationQuoteService::CHANNEL_INVOICE);

    expect((int) $card['total_gross_minor'])->toBe((int) $invoice['total_gross_minor'])
        ->and((int) $card['provider_markup_minor'])->toBe(0)
        ->and((int) $invoice['net_minor'] + (int) $invoice['vat_minor'])->toBe((int) $invoice['total_gross_minor']);
})->with([3, 9, 10, 29, 30, 99]);
