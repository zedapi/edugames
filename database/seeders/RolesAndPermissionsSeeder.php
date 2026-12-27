<?php

namespace Database\Seeders;

use App\Support\AdminSupport;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        if (! AdminSupport::isReady()) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = collect(config('admin.permissions', []))
            ->values()
            ->unique()
            ->map(fn (string $name) => Permission::query()->firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ]))
            ->keyBy('name');

        $superadmin = Role::query()->firstOrCreate([
            'name' => config('admin.roles.superadmin'),
            'guard_name' => 'web',
        ]);
        $admin = Role::query()->firstOrCreate([
            'name' => config('admin.roles.admin'),
            'guard_name' => 'web',
        ]);
        $operator = Role::query()->firstOrCreate([
            'name' => config('admin.roles.operator'),
            'guard_name' => 'web',
        ]);
        $user = Role::query()->firstOrCreate([
            'name' => config('admin.roles.user'),
            'guard_name' => 'web',
        ]);

        $superadmin->syncPermissions($permissions->all());

        $admin->syncPermissions($permissions->except([
            config('admin.permissions.roles_manage'),
            config('admin.permissions.settings_manage'),
            config('admin.permissions.live_manage'),
        ])->all());

        $operator->syncPermissions($permissions->only([
            config('admin.permissions.admin_access'),
            config('admin.permissions.users_view'),
            config('admin.permissions.payments_view'),
            config('admin.permissions.subscriptions_manage'),
            config('admin.permissions.withdrawals_view'),
            config('admin.permissions.content_moderate'),
            config('admin.permissions.content_manage'),
            config('admin.permissions.support_view'),
            config('admin.permissions.support_reply'),
            config('admin.permissions.support_assign'),
            config('admin.permissions.notifications_send'),
            config('admin.permissions.library_manage'),
            config('admin.permissions.audit_view'),
        ])->all());

        $user->syncPermissions([]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
