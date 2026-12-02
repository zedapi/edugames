<?php

use App\Models\Plan;
use App\Models\PlanProviderPrice;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

it('quotes a licence in soum, exactly as today', function (): void {
    $team = Plan::query()->where('is_team', true)->firstOrFail();
    $quote = app(OrganizationQuoteService::class)->quote($team, (int) $team->seat_min);

    expect($quote['currency'])->toBe('UZS');
});

/**
 * A licence is quoted in soum with a VAT split and a zero provider markup, so a team plan
 * carrying an absolute dollar price would be quoted from a figure in the wrong unit. This
 * is a guard against a future caller: no team plan holds such a row today.
 */
it('refuses a licence quote for a plan carrying an absolute non-soum provider price', function (): void {
    $team = Plan::query()->where('is_team', true)->firstOrFail();

    PlanProviderPrice::query()->create([
        'plan_id' => $team->getKey(),
        'provider_code' => 'lemon_squeezy',
        'markup_minor' => 0,
        'price_minor' => 3999,
        'currency' => 'USD',
        'store_key' => 'usd',
        'provider_variant_id' => 'variant-team-usd',
    ]);

    expect(fn () => app(OrganizationQuoteService::class)->quote($team, (int) $team->seat_min))
        ->toThrow(ValidationException::class);
});

it('keeps the renewing rail out of the licence checkout', function (): void {
    expect(app(App\Services\Billing\CheckoutService::class)->oneTimeProviderOptions())
        ->not->toHaveKey('lemon_squeezy');
});
