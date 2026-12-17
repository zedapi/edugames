<?php

namespace App\Policies;

use App\Models\ChessArena;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class ChessArenaPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.games_manage'));
    }

    public function view(User $user, ChessArena $arena): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, ChessArena $arena): bool
    {
        return $this->viewAny($user) && $arena->cancelled_at === null && ! $arena->hasStarted();
    }

    public function cancel(User $user, ChessArena $arena): bool
    {
        return $this->viewAny($user) && $arena->status() !== ChessArena::STATUS_CANCELLED && $arena->status() !== ChessArena::STATUS_FINISHED;
    }

    public function delete(User $user, ChessArena $arena): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, ChessArena $arena): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, ChessArena $arena): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }
}
