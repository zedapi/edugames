<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;
use Spatie\Permission\Models\Permission;

class PermissionPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->canManagePermissions($user);
    }

    public function view(User $user, Permission $permission): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Permission $permission): bool
    {
        return $this->viewAny($user)
            && ! $this->isProtectedPermission($permission);
    }

    public function delete(User $user, Permission $permission): bool
    {
        return $this->viewAny($user)
            && ! $this->isProtectedPermission($permission);
    }

    public function deleteAny(User $_user): bool
    {
        return false;
    }

    protected function canManagePermissions(User $user): bool
    {
        return $user->isSuperAdmin()
            && $this->hasPermission($user, config('admin.permissions.roles_manage'));
    }

    private function isProtectedPermission(Permission $permission): bool
    {
        return in_array($permission->name, config('admin.protected_permissions', []), true);
    }
}
