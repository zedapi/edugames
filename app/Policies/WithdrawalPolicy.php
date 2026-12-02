<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Withdrawal;
use App\Policies\Concerns\ChecksAdminAccess;

class WithdrawalPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.withdrawals_view'))
            || $this->hasPermission($user, config('admin.permissions.withdrawals_manage'));
    }

    public function view(User $user, Withdrawal $withdrawal): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.withdrawals_manage'));
    }

    public function update(User $user, Withdrawal $withdrawal): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, Withdrawal $withdrawal): bool
    {
        return $this->create($user);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, Withdrawal $withdrawal): bool
    {
        return $this->create($user) && $withdrawal->status !== Withdrawal::STATUS_PAID;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, Withdrawal $withdrawal): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }
}
