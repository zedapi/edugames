<?php

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlansSeeder::class);

    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->superadmin, 'admin');
    Filament::setCurrentPanel('admin');
});

it('keeps a soft deleted user reachable and restorable from the users table', function (): void {
    $victim = User::factory()->create();
    $victim->delete();

    expect($victim->fresh()->trashed())->toBeTrue()
        ->and($this->superadmin->can('restore', $victim))->toBeTrue();

    Livewire::test(ListUsers::class)
        ->assertCanNotSeeTableRecords([$victim])
        ->filterTable('trashed', false)
        ->assertCanSeeTableRecords([$victim])
        ->callAction(TestAction::make('restore')->table($victim));

    expect($victim->fresh()->trashed())->toBeFalse();
});

it('denies restoring users to admins without the delete permission', function (): void {
    $victim = User::factory()->create();
    $victim->delete();

    $viewer = User::factory()->create();
    $viewer->givePermissionTo(config('admin.permissions.admin_access'));
    $viewer->givePermissionTo(config('admin.permissions.users_view'));

    expect($viewer->can('restore', $victim))->toBeFalse();
});
