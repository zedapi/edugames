<?php

namespace App\Policies;

use App\Models\Subscription;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class SubscriptionPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->canViewSubscriptions($user);
    }

    public function view(User $user, Subscription $subscription): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageSubscriptions($user);
    }

    /**
     * Owner decision, 2026-08-20: a superadmin may provision their own account.
     *
     * Scoped to granting only. `update` and `cancel` keep the self-exclusion, so
     * a superadmin can create their own subscription but still cannot quietly
     * edit or cancel it afterwards — the grant stays a single attributable act
     * rather than an account an administrator can steer without a second party.
     */
    public function createForUser(User $user, User $target): bool
    {
        if (! $this->canManageSubscriptions($user)) {
            return false;
        }

        if ($user->is($target)) {
            return $user->isSuperAdmin();
        }

        return $this->canManageTarget($user, $target);
    }

    public function update(User $user, Subscription $subscription): bool
    {
        return $this->canManageSubscriptions($user)
            && $this->canManageTarget($user, $subscription->user);
    }

    public function cancel(User $user, Subscription $subscription): bool
    {
        return $this->canManageSubscriptions($user)
            && $this->canManageTarget($user, $subscription->user);
    }

    public function delete(User $user, Subscription $subscription): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    protected function canViewSubscriptions(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_view'))
            || $this->canManageSubscriptions($user);
    }

    protected function canManageSubscriptions(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.subscriptions_manage'));
    }

    private function canManageTarget(User $user, ?User $target): bool
    {
        if (! $target instanceof User) {
            return false;
        }

        return $user->isNot($target)
            && ($user->isSuperAdmin() || ! $target->hasAdminAccess());
    }
}
