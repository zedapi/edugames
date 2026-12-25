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
        return $this->viewAny($user)
            && ($user->isSuperAdmin() || $this->isAuthor($user, $notification));
    }

    public function delete(User $user, Notification $notification): bool
    {
        return $user->isSuperAdmin() && $this->viewAny($user);
    }

    private function isAuthor(User $user, Notification $notification): bool
    {
        return $notification->sender_type === User::class
            && (int) $notification->sender_id === (int) $user->getKey();
    }
}
