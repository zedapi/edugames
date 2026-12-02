<?php

namespace App\Policies;

use App\Models\OrganizationLead;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

/**
 * Leads hold a named individual's phone, e-mail and employer, so they never leave the
 * admin panel and are only readable by staff who manage billing.
 */
class OrganizationLeadPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_view'))
            || $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function view(User $user, OrganizationLead $lead): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, OrganizationLead $lead): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function delete(User $user, OrganizationLead $lead): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, OrganizationLead $lead): bool
    {
        return false;
    }

    public function forceDelete(User $user, OrganizationLead $lead): bool
    {
        return false;
    }
}
