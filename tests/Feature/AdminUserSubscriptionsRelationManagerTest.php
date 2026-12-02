<?php

use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\SubscriptionsRelationManager;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('renders the user subscriptions tab without lazy loading the subscription owner', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlansSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($superadmin, 'admin');
    Filament::setCurrentPanel('admin');

    $owner = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $subscriptions = collect(range(1, 3))->map(fn (int $index): Subscription => Subscription::query()->create([
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => now()->subMonths($index),
        'ends_at' => now()->addMonths($index),
        'current_period_starts_at' => now()->subMonths($index),
        'current_period_ends_at' => now()->addMonths($index),
    ]));

    Livewire::test(SubscriptionsRelationManager::class, [
        'ownerRecord' => $owner,
        'pageClass' => EditUser::class,
    ])
        ->assertSuccessful()
        ->assertCanSeeTableRecords($subscriptions);
});
