<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);

    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));
});

it('denies updating a subscription whose owner was soft deleted instead of erroring', function (): void {
    $owner = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $subscription = Subscription::query()->create([
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $owner->delete();

    expect($subscription->fresh()->user)->toBeNull()
        ->and(Gate::forUser($this->superadmin)->allows('update', $subscription->fresh()))->toBeFalse();
});

/**
 * Owner decision, 2026-08-20: a superadmin may provision their own account. The
 * self-exclusion stays for every other role, because `subscriptions_manage` is
 * delegable and an operator granting themselves a paid plan would be acting with
 * no second party. Every grant is attributed to the acting administrator.
 */
it('lets a superadmin grant a subscription to their own account', function (): void {
    expect(Gate::forUser($this->superadmin)->allows('createForUser', [Subscription::class, $this->superadmin]))
        ->toBeTrue();
});

it('keeps a non-superadmin manager from granting a subscription to their own account', function (): void {
    $operator = User::factory()->create();
    $operator->givePermissionTo(config('admin.permissions.admin_access'));
    $operator->givePermissionTo(config('admin.permissions.subscriptions_manage'));
    $operator = $operator->fresh();

    $learner = User::factory()->create();

    expect(Gate::forUser($operator)->allows('createForUser', [Subscription::class, $operator]))->toBeFalse()
        ->and(Gate::forUser($operator)->allows('createForUser', [Subscription::class, $learner]))->toBeTrue();
});
