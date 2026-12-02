<?php

namespace App\Policies;

use App\Models\ContactMessage;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

/**
 * Inbound messages from visitors who are not signed in: read by the operators who
 * answer support, marked handled by the same, and never created from the panel.
 * Every ability is answered explicitly, because Filament reads a missing one as an
 * error rather than as a refusal. Bulk deletion stays refused so a mis-selected
 * filter cannot empty the only copy the platform holds of an inbound message.
 */
class ContactMessagePolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.support_view'))
            || $this->hasPermission($user, config('admin.permissions.support_reply'));
    }

    public function view(User $user, ContactMessage $message): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ContactMessage $message): bool
    {
        return $this->hasPermission($user, config('admin.permissions.support_reply'));
    }

    public function delete(User $user, ContactMessage $message): bool
    {
        return $this->update($user, $message);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, ContactMessage $message): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, ContactMessage $message): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }
}
