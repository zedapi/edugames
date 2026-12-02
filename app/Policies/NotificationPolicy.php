<?php

namespace App\Policies;

use App\Models\Notification;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class NotificationPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.notifications_send'));
    }

    public function view(User $user, Notification $notification): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Notification $notification): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, Notification $notification): bool
    {
        return $user->isSuperAdmin() && $this->viewAny($user);
    }
}
