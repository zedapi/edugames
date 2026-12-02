<?php

namespace App\Policies;

use App\Models\BlogCategory;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class BlogCategoryPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.content_manage'));
    }

    public function view(User $user, BlogCategory $category): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, BlogCategory $category): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, BlogCategory $category): bool
    {
        return $this->viewAny($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function restore(User $user, BlogCategory $category): bool
    {
        return $this->viewAny($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function forceDelete(User $user, BlogCategory $category): bool
    {
        return $this->viewAny($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }
}
