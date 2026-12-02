<?php

namespace App\Policies;

use App\Models\SupportCannedReply;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class SupportCannedReplyPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, (string) config('admin.permissions.support_reply'));
    }

    public function view(User $user, SupportCannedReply $reply): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, SupportCannedReply $reply): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, SupportCannedReply $reply): bool
    {
        return $this->viewAny($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }
}
