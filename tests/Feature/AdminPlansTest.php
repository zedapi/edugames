<?php

use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('allows admins to open the plans resource', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();

    $admin = User::factory()->admin()->create();

    $this->actingAs($admin, 'admin')
        ->get('/admin/plans')
        ->assertOk()
        ->assertSee('PLUS')
        ->assertSee('PREMIUM');
});

it('forbids non admin users from the plans resource', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $user = User::factory()->create();

    $this->actingAs($user, 'admin')
        ->get('/admin/plans')
        ->assertForbidden();
});

it('refuses to delete a plan that still has subscriptions instead of failing with a database error', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();

    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    Subscription::query()->create([
        'user_id' => User::factory()->create()->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    $response = Gate::forUser($admin)->inspect('delete', $plan);

    expect($response->denied())->toBeTrue()
        ->and($response->message())->toBe(__('admin.plans.errors.delete_has_subscriptions'));

    Livewire::test(ListPlans::class)
        ->assertActionDisabled(TestAction::make('delete')->table($plan))
        ->callAction(TestAction::make('delete')->table($plan));

    expect(Plan::query()->whereKey($plan->getKey())->exists())->toBeTrue();
});

it('still deletes a plan that has no subscriptions', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();

    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListPlans::class)
        ->callAction(TestAction::make('delete')->table($plan));

    expect(Plan::query()->whereKey($plan->getKey())->exists())->toBeFalse();
});

it('clears the limit on any write that marks a plan feature unlimited', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();

    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $feature = App\Models\PlanFeature::query()
        ->where('plan_id', $plan->getKey())
        ->where('feature_key', 'worksheet')
        ->firstOrFail();

    $feature->forceFill(['unlimited' => true, 'limit_value' => 500])->save();

    expect($feature->fresh()->limit_value)->toBeNull();

    $feature->forceFill(['unlimited' => false, 'limit_value' => 40])->save();

    expect($feature->fresh()->limit_value)->toBe(40);
});
