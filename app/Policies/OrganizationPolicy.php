<?php

namespace App\Policies;

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

/**
 * Two audiences share this policy. On the platform side, membership and role always
 * come from `organization_members` and a request never declares its own
 * organization or role. In the admin panel the same abilities are granted by the
 * billing permissions instead, so staff can service a school they are not a member
 * of.
 */
class OrganizationPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->staffCanRead($user);
    }

    public function view(User $user, Organization $organization): bool
    {
        return $this->membership($user, $organization) !== null
            || $this->staffCanRead($user);
    }

    /**
     * A suspended school is frozen for its own managers: staff keep their abilities
     * through the billing permissions, which is how a suspension is lifted.
     */
    public function manage(User $user, Organization $organization): bool
    {
        if ($organization->isSuspended()) {
            return false;
        }

        return $this->membership($user, $organization)?->managesOrganization() === true;
    }

    public function manageBilling(User $user, Organization $organization): bool
    {
        return $this->manage($user, $organization);
    }

    /**
     * Granting or suspending a licence is staff-only: it moves paid seats without a
     * payment, so it never follows from organization membership.
     */
    public function manageLicence(User $user, Organization $organization): bool
    {
        return $this->staffCanManage($user);
    }

    /**
     * Money taken outside the site is entered by whoever may also see it and return it.
     */
    public function enterLicencePayment(User $user, Organization $organization): bool
    {
        return $this->manageLicence($user, $organization)
            && $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function transferOwnership(User $user, Organization $organization): bool
    {
        return OrganizationRole::normalize($this->membership($user, $organization)?->role) === OrganizationRole::Owner;
    }

    public function create(User $user): bool
    {
        return $this->staffCanManage($user);
    }

    /**
     * Staff-only. The membership branch this used to carry had no platform-side
     * caller, so it only ever reached the admin panel — where the organization form
     * exposes `owner_user_id`, turning "an org admin with panel access" into an
     * ownership transfer `transferOwnership()` reserves for the owner.
     */
    public function update(User $user, Organization $organization): bool
    {
        return $this->staffCanManage($user);
    }

    public function delete(User $user, Organization $organization): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, Organization $organization): bool
    {
        return false;
    }

    public function forceDelete(User $user, Organization $organization): bool
    {
        return false;
    }

    private function staffCanRead(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_view'))
            || $this->staffCanManage($user);
    }

    private function staffCanManage(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.subscriptions_manage'))
            || $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    private function membership(User $user, Organization $organization): ?OrganizationMember
    {
        if ($organization->isClosed()) {
            return null;
        }

        return OrganizationMember::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $user->getKey())
            ->first();
    }
}
