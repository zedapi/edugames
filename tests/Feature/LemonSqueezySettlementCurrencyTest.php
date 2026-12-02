<?php

use App\Services\Billing\PaymentSettlementCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function lemonSqueezySettlement(array $attributes): array
{
    return app(PaymentSettlementCalculator::class)->settle(
        'lemon_squeezy',
        (int) ($attributes['total'] ?? 0),
        ['data' => ['attributes' => $attributes]],
    );
}

/**
 * A dollar store reports `currency_rate = 1.0` and `total_usd === total`. The soum-store
 * guard read that as a missing figure, so every dollar payment would have carried a null
 * fee and net, counted as zero net revenue and sat in the admin "unsettled" tile with no
 * command able to repair it.
 */
it('settles a payment taken on a same-currency store', function (): void {
    $settled = lemonSqueezySettlement([
        'total' => 499,
        'tax' => 0,
        'total_usd' => 499,
        'tax_usd' => 0,
        'currency_rate' => '1.0',
    ]);

    expect($settled['settlement']['source'])->toBe('provider_figures')
        ->and($settled['fee_minor'])->toBeGreaterThan(0)
        ->and($settled['net_minor'])->toBe(499 - $settled['fee_minor'])
        ->and($settled['gross_minor'])->toBe(499);
});

it('keeps settling a soum payment through the provider rate', function (): void {
    $settled = lemonSqueezySettlement([
        'total' => 6_900_000,
        'tax' => 0,
        'total_usd' => 57_700,
        'tax_usd' => 0,
        'currency_rate' => '0.00836',
    ]);

    expect($settled['settlement']['source'])->toBe('provider_figures')
        ->and($settled['fee_minor'])->toBeGreaterThan(0);
});

it('still refuses a rate above one that is not a same-currency store', function (): void {
    $settled = lemonSqueezySettlement([
        'total' => 499,
        'tax' => 0,
        'total_usd' => 620,
        'tax_usd' => 0,
        'currency_rate' => '1.24',
    ]);

    expect($settled['settlement']['source'])->toBe('missing_provider_figures')
        ->and($settled['fee_minor'])->toBeNull()
        ->and($settled['net_minor'])->toBeNull();
});
