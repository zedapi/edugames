<?php

namespace App\Policies;

use App\Models\Payment;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class PaymentPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_view'))
            || $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function view(User $user, Payment $payment): bool
    {
        return $this->viewAny($user)
            && $this->canViewTarget($user, $payment->user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Payment $payment): bool
    {
        return false;
    }

    public function refund(User $user, Payment $payment): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_manage'))
            && $this->canRefundTarget($user, $payment->user);
    }

    public function delete(User $user, Payment $payment): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, Payment $payment): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, Payment $payment): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }

    private function canViewTarget(User $user, ?User $target): bool
    {
        if (! $target instanceof User) {
            return false;
        }

        return $user->isSuperAdmin() || ! $target->hasAdminAccess();
    }

    private function canRefundTarget(User $user, ?User $target): bool
    {
        if (! $target instanceof User) {
            return false;
        }

        return $user->isNot($target)
            && ($user->isSuperAdmin() || ! $target->hasAdminAccess());
    }
}
