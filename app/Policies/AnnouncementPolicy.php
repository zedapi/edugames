<?php

namespace App\Policies;

use App\Models\Announcement;
use App\Models\User;
use App\Support\AdminSupport;

class AnnouncementPolicy
{
    public function viewAny(User $user): bool
    {
        return AdminSupport::isReady() && $user->isSuperAdmin();
    }

    public function view(User $user, Announcement $announcement): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Announcement $announcement): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, Announcement $announcement): bool
    {
        return $this->viewAny($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }
}
