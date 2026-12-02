<?php

use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
});

/**
 * @return array{0: User, 1: Subscription}
 */
function proratableSubscription(string $paidCurrency): array
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subDays(5),
        'ends_at' => now()->addDays(25),
        'current_period_starts_at' => now()->subDays(5),
        'current_period_ends_at' => now()->addDays(25),
        'price_currency' => $paidCurrency,
    ]);

    Payment::query()->create([
        'public_id' => 'pay-proration-'.strtolower($paidCurrency),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'subscription_id' => $subscription->getKey(),
        'provider_id' => App\Models\PaymentProvider::query()->where('code', 'paynet')->firstOrFail()->getKey(),
        'amount_minor' => (int) $plan->price_minor,
        'currency' => $paidCurrency,
        'status' => 'paid',
        'paid_at' => now()->subDays(5),
    ]);

    return [$user, $subscription];
}

it('credits an upgrade paid in the same currency as the new plan', function (): void {
    [$user] = proratableSubscription('UZS');
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $proration = app(CheckoutService::class)->prorationCredit($user, $premium);

    expect($proration['change_type'])->toBe('upgrade')
        ->and($proration['credit_minor'])->toBeGreaterThan(0);
});

/**
 * Tiyin may never be subtracted from cents. A period paid in another currency earns no
 * credit rather than a credit computed across two units — the direction is unfavourable to
 * the buyer, which is why it is reported as `upgrade_uncredited` rather than silently zero.
 */
it('pays no credit when the running period was paid in another currency', function (): void {
    [$user] = proratableSubscription('USD');
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $proration = app(CheckoutService::class)->prorationCredit($user, $premium);

    expect($proration['change_type'])->toBe('upgrade_uncredited')
        ->and($proration['credit_minor'])->toBe(0);
});
