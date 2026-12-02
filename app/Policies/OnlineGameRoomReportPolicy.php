<?php

namespace App\Policies;

use App\Models\OnlineGameRoomReport;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

/**
 * Append-only public-room abuse reports (O-92): operators may list and view them,
 * never create or rewrite them from the panel.
 */
class OnlineGameRoomReportPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.support_view'))
            || $this->hasPermission($user, config('admin.permissions.support_reply'));
    }

    public function view(User $user, OnlineGameRoomReport $report): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, OnlineGameRoomReport $report): bool
    {
        return false;
    }

    public function delete(User $user, OnlineGameRoomReport $report): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, OnlineGameRoomReport $report): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, OnlineGameRoomReport $report): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }
}
