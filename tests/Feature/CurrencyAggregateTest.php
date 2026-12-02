<?php

use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
});

function aggregatePayment(User $user, string $currency, int $amountMinor, string $providerCode = 'paynet'): Payment
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    return Payment::query()->create([
        'public_id' => 'pay-aggregate-'.strtolower($currency).'-'.$amountMinor,
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => PaymentProvider::query()->where('code', $providerCode)->firstOrFail()->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => $currency,
        'status' => 'paid',
        'paid_at' => now(),
    ]);
}

/**
 * Withdrawals settle in soum, so a dollar payment may never enter the withdrawable
 * balance — and that filter is only safe because the row carries its true currency, which
 * is what the quote authority now guarantees.
 */
it('keeps a dollar payment out of the withdrawable balance', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    aggregatePayment($user, 'UZS', 6_900_000);
    aggregatePayment($user, 'USD', 1199, 'lemon_squeezy');

    $balanceMinor = (int) Payment::query()->capturedForWithdrawalBalance()->sum('amount_minor');

    expect($balanceMinor)->toBe(6_900_000);
});

it('reports revenue per currency rather than summing two', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    aggregatePayment($user, 'UZS', 6_900_000);
    aggregatePayment($user, 'USD', 1199, 'lemon_squeezy');

    $perCurrency = Payment::query()
        ->where('status', 'paid')
        ->selectRaw('currency, SUM(amount_minor) as total_minor')
        ->groupBy('currency')
        ->pluck('total_minor', 'currency')
        ->map(fn ($total): int => (int) $total)
        ->all();

    expect($perCurrency)->toBe(['USD' => 1199, 'UZS' => 6_900_000]);
});
