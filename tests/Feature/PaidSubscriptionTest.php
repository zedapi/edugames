<?php

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\PaidSubscription;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function subscribeOn(User $user, string $planCode): void
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $start = now()->subDays(10);
    $end = now()->addDays(20);

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => $start,
        'ends_at' => $end,
        'current_period_starts_at' => $start,
        'current_period_ends_at' => $end,
    ]);

    $user->unsetRelation('activeSubscription');
}

it('reads a guest as unpaid', function (): void {
    expect(PaidSubscription::held(null))->toBeFalse();
});

it('reads an account without any subscription as unpaid', function (): void {
    expect(PaidSubscription::held(User::factory()->create()))->toBeFalse();
});

it('reads the free tier as unpaid', function (): void {
    $user = User::factory()->create();
    subscribeOn($user, 'free');

    expect(PaidSubscription::held($user))->toBeFalse();
});

it('reads a gift plan as paid, because its holder is a customer', function (): void {
    $user = User::factory()->create();
    subscribeOn($user, 'gift');

    expect(PaidSubscription::held($user))->toBeTrue();
});

it('reads a priced plan as paid', function (): void {
    $user = User::factory()->create();
    subscribeOn($user, 'premium');

    expect(PaidSubscription::held($user))->toBeTrue();
});

it('reads an expired paid subscription as unpaid', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Expired->value,
        'source' => 'payment',
        'starts_at' => now()->subDays(60),
        'ends_at' => now()->subDays(30),
        'current_period_starts_at' => now()->subDays(60),
        'current_period_ends_at' => now()->subDays(30),
    ]);

    $user->unsetRelation('activeSubscription');

    expect(PaidSubscription::held($user))->toBeFalse();
});
