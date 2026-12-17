<?php

namespace App\Policies;

use App\Models\ChessReport;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class ChessReportPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.games_manage'));
    }

    public function view(User $user, ChessReport $report): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ChessReport $report): bool
    {
        return false;
    }

    public function delete(User $user, ChessReport $report): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, ChessReport $report): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, ChessReport $report): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }
}
