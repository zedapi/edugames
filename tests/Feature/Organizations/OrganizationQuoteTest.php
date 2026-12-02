<?php

use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Support\VatSplit;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
});

// 1. Ladder boundaries.
it('prices every ladder boundary at the published gross unit price', function (int $seats, int $expectedUnitMajor): void {
    $quote = app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), $seats);

    expect($quote['unit_price_minor'])->toBe($expectedUnitMajor * 100)
        ->and($quote['total_gross_minor'])->toBe($expectedUnitMajor * 100 * $seats);
})->with([
    [3, 199_000],
    [9, 199_000],
    [10, 179_100],
    [29, 179_100],
    [30, 159_200],
    [99, 159_200],
]);

it('refuses a seat count below the minimum and above the online maximum', function (int $seats): void {
    app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), $seats);
})->with([2, 100])->throws(ValidationException::class);

// 3 and 21. VAT is extracted, never appended.
it('splits VAT out of the gross total so net plus VAT equals the charged amount', function (int $seats): void {
    $quote = app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), $seats);

    expect($quote['net_minor'] + $quote['vat_minor'])->toBe($quote['total_gross_minor'])
        ->and($quote['total_gross_minor'])->toBe($quote['unit_price_minor'] * $seats)
        ->and($quote['vat_rate_bp'])->toBe(1200);
})->with([3, 10, 25, 50, 99]);

it('extracts VAT with intdiv on a fractional gross amount without throwing', function (): void {
    $split = VatSplit::extract(199_001, 1200);

    expect($split['net_minor'] + $split['vat_minor'])->toBe(199_001)
        ->and($split['net_minor'])->toBeLessThan(199_001);
});

// 22. The badge never overstates the discount.
it('never renders a discount percentage above the real discount', function (int $seats, int $expectedPercent): void {
    $service = app(OrganizationQuoteService::class);
    $quote = $service->quote(OrganizationTestSupport::teamPlan(), $seats);

    $trueDiscount = ($quote['list_unit_price_minor'] - $quote['unit_price_minor']) / $quote['list_unit_price_minor'] * 100;

    expect($quote['discount_percent'])->toBe($expectedPercent)
        ->and($quote['discount_percent'])->toBeLessThanOrEqual((int) floor($trueDiscount));
})->with([
    [3, 0],
    [10, 10],
    [29, 10],
    [30, 20],
    [99, 20],
]);

// 13. Prorated seat addition.
it('charges a prorated amount for seats added mid period', function (): void {
    $plan = OrganizationTestSupport::teamPlan();
    $start = now()->subDays(100);
    $end = now()->addDays(265);

    $quote = app(OrganizationQuoteService::class)->addSeatsQuote($plan, 9, 1, $start, $end);

    $expected = intdiv(
        1 * $quote['unit_price_minor'] * $quote['remaining_days'] + $quote['period_days'] - 1,
        $quote['period_days'],
    );

    expect($quote['unit_price_minor'])->toBe(179_100 * 100)
        ->and($quote['total_gross_minor'])->toBe($expected)
        ->and($quote['net_minor'] + $quote['vat_minor'])->toBe($quote['total_gross_minor']);
});

// O-13. An early renewal stretches the live period past one plan duration.
it('prorates seats added after an early renewal against one plan period, not the extended span', function (): void {
    $plan = OrganizationTestSupport::teamPlan();
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 10, [
        'current_period_starts_at' => now()->subDays(30),
        'current_period_ends_at' => now()->addDays(335),
    ]);

    $renewed = app(OrganizationLicenceService::class)->renew($licence, [
        'seats' => 10,
        'unit_price_minor' => 179_100 * 100,
        'total_gross_minor' => 10 * 179_100 * 100,
    ]);

    $start = $renewed->current_period_starts_at;
    $end = $renewed->current_period_ends_at;
    $planDays = (int) ceil(($start->copy()->addMonthsNoOverflow((int) $plan->duration_months)->getTimestamp() - $start->getTimestamp()) / 86400);
    $remainingDays = (int) ceil(($end->getTimestamp() - now()->getTimestamp()) / 86400);

    expect($remainingDays)->toBeGreaterThan($planDays + 300);

    $quote = app(OrganizationQuoteService::class)->addSeatsQuote($plan, 10, 1, $start, $end);

    expect($quote['period_days'])->toBe($planDays)
        ->and($quote['remaining_days'])->toBe($remainingDays)
        ->and($quote['total_gross_minor'])->toBe(intdiv($quote['unit_price_minor'] * $remainingDays + $planDays - 1, $planDays))
        ->and($quote['total_gross_minor'])->toBeGreaterThan($quote['unit_price_minor']);
});
