<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSION = 'live.manage';

    private const GUARD = 'web';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::query()->firstOrCreate(['name' => self::PERMISSION, 'guard_name' => self::GUARD]);
        $superadmin = $this->superadmin();

        if ($superadmin === null) {
            Log::warning('The superadmin role is absent; live.manage is granted to nobody.');
        }

        $superadmin?->givePermissionTo($permission);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permission = Permission::query()->where(['name' => self::PERMISSION, 'guard_name' => self::GUARD])->first();

        if ($permission === null) {
            return;
        }

        $others = $permission->roles()->whereKeyNot($this->superadmin()?->getKey() ?? 0)->exists();

        if ($others || $permission->users()->exists()) {
            Log::warning('live.manage was granted by hand; leaving it as it is.');

            return;
        }

        $permission->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function superadmin(): ?Role
    {
        return Role::query()->where(['name' => config('admin.roles.superadmin'), 'guard_name' => self::GUARD])->first();
    }
};
