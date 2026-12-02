<?php

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function adminGuardProviderSubscription(User $user, array $overrides = []): Subscription
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = Subscription::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => true,
    ], $overrides));

    return LemonSqueezyTestSupport::linkProviderSubscription($subscription);
}

it('refuses to edit a provider-managed subscription from the admin form', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $subscription = adminGuardProviderSubscription($user);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $this->actingAs($admin);

    expect(fn (): Subscription => app(AdminSubscriptionManagementService::class)->update($subscription, [
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Expired->value,
        'starts_at' => now()->subMonth()->format('Y-m-d H:i:s'),
        'ends_at' => now()->addMonth()->format('Y-m-d H:i:s'),
        'payment_amount' => Money::major((int) $plan->price_minor),
    ]))->toThrow(ValidationException::class);

    $fresh = $subscription->fresh();

    expect($fresh->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($fresh->renewsWithProvider())->toBeTrue();
});

it('keeps the double-charge guard closed after an admin edit attempt', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $subscription = adminGuardProviderSubscription($user);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $this->actingAs($admin);

    try {
        app(AdminSubscriptionManagementService::class)->update($subscription, [
            'plan_id' => $plan->getKey(),
            'status' => SubscriptionStatus::Expired->value,
            'starts_at' => now()->subMonth()->format('Y-m-d H:i:s'),
            'ends_at' => now()->addMonth()->format('Y-m-d H:i:s'),
            'payment_amount' => Money::major((int) $plan->price_minor),
        ]);
    } catch (ValidationException) {
        // The refusal is the subject of the sibling case; this one asserts the consequence.
    }

    $stillGuarded = Subscription::query()
        ->renewingWithProvider()
        ->where('user_id', $user->getKey())
        ->whereIn('status', SubscriptionStatus::accessGrantingValues())
        ->exists();

    expect($stillGuarded)->toBeTrue();
});

it('refuses to cancel a provider-managed subscription from the admin panel', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $subscription = adminGuardProviderSubscription($user);
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);

    expect(fn (): Subscription => $service->cancelImmediately($subscription, 'Support asked for it.'))
        ->toThrow(ValidationException::class);

    expect(fn (): Subscription => $service->cancelAtPeriodEnd($subscription->fresh(), 'Support asked for it.'))
        ->toThrow(ValidationException::class);

    expect($subscription->fresh()->renewsWithProvider())->toBeTrue();
});

it('refuses every access-revoking status through the admin edit form', function (string $status): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);

    $subscription = $service->createForUser($user, [
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin',
        'payment_amount' => Money::major((int) $plan->price_minor),
    ]);

    expect(fn (): Subscription => $service->update($subscription, [
        'plan_id' => $plan->getKey(),
        'status' => $status,
        'starts_at' => now()->format('Y-m-d H:i:s'),
        'ends_at' => now()->addMonth()->format('Y-m-d H:i:s'),
        'payment_amount' => Money::major((int) $plan->price_minor),
    ]))->toThrow(ValidationException::class);

    expect($subscription->fresh()->grantsAccess())->toBeTrue();
})->with([
    SubscriptionStatus::Cancelled->value,
    SubscriptionStatus::Expired->value,
    SubscriptionStatus::Refunded->value,
]);
