<?php

namespace App\Policies;

use App\Models\LibraryBook;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class LibraryBookPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.library_manage'));
    }

    public function view(User $user, LibraryBook $book): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, LibraryBook $book): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, LibraryBook $book): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Filament reads the *Any variants for its bulk actions and the trashed filter; a
     * missing deleteAny() makes the admin list answer 500 rather than hide a button.
     */
    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function restore(User $user, LibraryBook $book): bool
    {
        return $this->viewAny($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function forceDelete(User $user, LibraryBook $book): bool
    {
        return $this->viewAny($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }
}
