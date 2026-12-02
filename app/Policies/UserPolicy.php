<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class UserPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.users_view'));
    }

    public function view(User $user, User $record): bool
    {
        return $this->viewAny($user)
            && ($user->isSuperAdmin() || ! $record->hasAdminAccess());
    }

    public function create(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.users_create'));
    }

    public function update(User $user, User $record): bool
    {
        return $this->hasPermission($user, config('admin.permissions.users_update'))
            && ($user->isSuperAdmin() || ! $record->hasAdminAccess());
    }

    public function delete(User $user, User $record): bool
    {
        return $user->isNot($record)
            && ($user->isSuperAdmin() || ! $record->hasAdminAccess())
            && $this->hasPermission($user, config('admin.permissions.users_delete'));
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.users_delete'));
    }

    public function restore(User $user, User $record): bool
    {
        return ($user->isSuperAdmin() || ! $record->hasAdminAccess())
            && $this->hasPermission($user, config('admin.permissions.users_delete'));
    }
}
