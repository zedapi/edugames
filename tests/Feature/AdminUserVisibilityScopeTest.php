<?php

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('hides admin-access records from the users resource for non-superadmin admins', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();
    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));
    $directStaff = User::factory()->create();
    $directStaff->givePermissionTo(config('admin.permissions.admin_access'));
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $regularUser = User::factory()->create();

    $this->actingAs($admin, 'admin');

    expect($admin->can('view', $regularUser))->toBeTrue()
        ->and($admin->can('view', $operator))->toBeFalse()
        ->and($admin->can('view', $directStaff))->toBeFalse()
        ->and($admin->can('view', $superadmin))->toBeFalse()
        ->and($admin->can('update', $operator))->toBeFalse()
        ->and(UserResource::canView($regularUser))->toBeTrue()
        ->and(UserResource::canView($operator))->toBeFalse()
        ->and(UserResource::canEdit($regularUser))->toBeTrue()
        ->and(UserResource::canEdit($operator))->toBeFalse()
        ->and(UserResource::getEloquentQuery()->whereKey($regularUser->getKey())->exists())->toBeTrue()
        ->and(UserResource::getEloquentQuery()->whereKey($operator->getKey())->exists())->toBeFalse()
        ->and(UserResource::getEloquentQuery()->whereKey($directStaff->getKey())->exists())->toBeFalse()
        ->and(UserResource::getEloquentQuery()->whereKey($superadmin->getKey())->exists())->toBeFalse();
});
