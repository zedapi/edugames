<?php

namespace App\Policies;

use App\Models\ReadingPassage;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class ReadingPassagePolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.content_manage'));
    }

    public function view(User $user, ReadingPassage $passage): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, ReadingPassage $passage): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, ReadingPassage $passage): bool
    {
        return $this->viewAny($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function restore(User $user, ReadingPassage $passage): bool
    {
        return $this->viewAny($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function forceDelete(User $user, ReadingPassage $passage): bool
    {
        return $this->viewAny($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }
}
