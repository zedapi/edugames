<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;
use Spatie\Permission\Models\Role;

class RolePolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->canManageRoles($user);
    }

    public function view(User $user, Role $role): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Role $role): bool
    {
        return $this->viewAny($user)
            && ! $this->isProtectedRole($role);
    }

    public function delete(User $user, Role $role): bool
    {
        return $this->viewAny($user)
            && ! $this->isProtectedRole($role);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    protected function canManageRoles(User $user): bool
    {
        return $user->isSuperAdmin()
            && $this->hasPermission($user, config('admin.permissions.roles_manage'));
    }

    private function isProtectedRole(Role $role): bool
    {
        return in_array($role->name, config('admin.protected_roles', []), true);
    }
}
