<?php

namespace App\Policies\Concerns;

use App\Models\User;
use App\Support\AdminSupport;

trait ChecksAdminAccess
{
    protected function hasPermission(User $user, string $permission): bool
    {
        if (! AdminSupport::isReady()) {
            return false;
        }

        return $user->hasAdminPermission($permission);
    }
}
