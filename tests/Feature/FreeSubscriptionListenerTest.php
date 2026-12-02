<?php

use App\Enums\SubscriptionStatus;
use App\Listeners\EnsureFreeSubscription;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use Database\Seeders\PlansSeeder;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Log;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function paidSubForListenerTest(User $user, string $planCode = 'premium'): Subscription
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $now = now();

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths(3),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth(),
    ]);
}

it('does not provision the free tier for a login on a non-web guard', function (): void {
    $user = User::factory()->create();

    app(EnsureFreeSubscription::class)->handle(new Login('api', $user, false));

    expect($user->subscriptions()->count())->toBe(0);
});

it('never lets a free-tier provisioning failure bubble up from the login listener', function (): void {
    $user = User::factory()->create();

    $failing = Mockery::mock(FreeSubscriptionService::class);
    $failing->shouldReceive('ensure')->once()->andThrow(new RuntimeException('provisioning boom'));

    Log::spy();

    $listener = new EnsureFreeSubscription($failing);
    $listener->handle(new Login('web', $user, false));

    Log::shouldHaveReceived('warning')->once();
    expect($user->subscriptions()->count())->toBe(0);
});

it('is idempotent when the ensure-free command is applied repeatedly', function (): void {
    $withoutSubscription = User::factory()->create();
    $withPaid = User::factory()->create();
    paidSubForListenerTest($withPaid);

    $this->artisan('subscriptions:ensure-free', ['--apply' => true])->assertSuccessful();
    $this->artisan('subscriptions:ensure-free', ['--apply' => true])->assertSuccessful();

    expect($withoutSubscription->subscriptions()->count())->toBe(1)
        ->and($withoutSubscription->activeSubscription()->with('plan')->first()?->plan?->code)->toBe('free')
        ->and($withPaid->subscriptions()->count())->toBe(1)
        ->and($withPaid->activeSubscription()->with('plan')->first()?->plan?->code)->toBe('premium');
});

it('previews without persisting when the ensure-free command runs without --apply', function (): void {
    $user = User::factory()->create();

    $this->artisan('subscriptions:ensure-free')
        ->expectsOutputToContain('DRY RUN')
        ->assertSuccessful();

    expect($user->subscriptions()->count())->toBe(0);
});
