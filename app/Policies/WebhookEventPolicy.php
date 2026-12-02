<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WebhookEvent;
use App\Policies\Concerns\ChecksAdminAccess;

/**
 * The audit trail is evidence: it is read by the same operators who read payments and
 * is never written, corrected or removed from the panel. Every mutating ability is
 * refused explicitly rather than left undefined, because Filament reads a missing
 * ability as an error rather than as a refusal.
 */
class WebhookEventPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_view'))
            || $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function view(User $user, WebhookEvent $event): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, WebhookEvent $event): bool
    {
        return false;
    }

    public function delete(User $user, WebhookEvent $event): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, WebhookEvent $event): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, WebhookEvent $event): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }
}
