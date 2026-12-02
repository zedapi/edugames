<?php

namespace App\Policies;

use App\Models\PaymentEvent;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

/**
 * Evidence in a money dispute: read by the same operators who read payments, and never
 * written, corrected or removed from the panel. Every mutating ability is refused
 * explicitly rather than left undefined, because Filament reads a missing ability as an
 * error rather than as a refusal.
 */
class PaymentEventPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_view'))
            || $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function view(User $user, PaymentEvent $event): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, PaymentEvent $event): bool
    {
        return false;
    }

    public function delete(User $user, PaymentEvent $event): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, PaymentEvent $event): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, PaymentEvent $event): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }
}
