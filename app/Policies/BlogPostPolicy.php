<?php

namespace App\Policies;

use App\Models\BlogPost;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class BlogPostPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.content_manage'));
    }

    public function view(User $user, BlogPost $post): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, BlogPost $post): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, BlogPost $post): bool
    {
        return $this->viewAny($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function restore(User $user, BlogPost $post): bool
    {
        return $this->viewAny($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function forceDelete(User $user, BlogPost $post): bool
    {
        return $this->viewAny($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }
}
