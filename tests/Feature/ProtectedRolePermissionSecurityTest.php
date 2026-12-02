<?php

use App\Filament\Resources\Permissions\Schemas\PermissionForm;
use App\Filament\Resources\Roles\Schemas\RoleForm;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function adminRoute(string $path): string
{
    return '/'.trim((string) config('admin.panel.path', 'admin'), '/').$path;
}

it('returns 403 when a protected role edit is attempted', function (): void {
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    $protectedRole = Role::query()
        ->where('name', config('admin.roles.superadmin'))
        ->firstOrFail();

    expect(Gate::forUser($superadmin)->allows('update', $protectedRole))->toBeFalse();

    $this->actingAs($superadmin, 'admin')
        ->get(adminRoute('/roles/'.$protectedRole->getKey().'/edit'))
        ->assertForbidden();
});

it('returns 403 when a protected permission edit is attempted', function (): void {
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    $protectedPermission = Permission::query()
        ->where('name', config('admin.permissions.roles_manage'))
        ->firstOrFail();

    expect(Gate::forUser($superadmin)->allows('update', $protectedPermission))->toBeFalse();

    $this->actingAs($superadmin, 'admin')
        ->get(adminRoute('/permissions/'.$protectedPermission->getKey().'/edit'))
        ->assertForbidden();
});

it('keeps protected role and permission forms read only', function (): void {
    $roleFormSource = file_get_contents((new ReflectionClass(RoleForm::class))->getFileName());
    $permissionFormSource = file_get_contents((new ReflectionClass(PermissionForm::class))->getFileName());

    expect($roleFormSource)
        ->toContain('->disabled(fn (?Role $record): bool => self::isProtectedRole($record))')
        ->and($permissionFormSource)
        ->toContain('->disabled(fn (?Permission $record): bool => self::isProtectedPermission($record))');
});
