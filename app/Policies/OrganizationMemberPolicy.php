<?php

namespace App\Policies;

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class OrganizationMemberPolicy
{
    use ChecksAdminAccess;

    /**
     * Filament calls this without a record, so it can only answer the staff half of
     * the question; the per-organization check lives on `view` and `manage`.
     */
    public function viewAny(User $user): bool
    {
        return $this->staffCanRead($user);
    }

    public function view(User $user, OrganizationMember $member): bool
    {
        return $this->manages($user, $member)
            || (int) $member->user_id === (int) $user->getKey()
            || $this->staffCanRead($user);
    }

    public function manage(User $user, OrganizationMember $member): bool
    {
        if ($this->staffCanManage($user)) {
            return true;
        }

        if (! $this->manages($user, $member)) {
            return false;
        }

        // The owner's own seat is not an admin's to suspend or remove; ownership
        // transfer is the only path that changes it.
        return OrganizationRole::normalize($member->role) !== OrganizationRole::Owner
            || (int) $member->user_id === (int) $user->getKey();
    }

    public function changeRole(User $user, OrganizationMember $member): bool
    {
        $actor = $this->membership($user, $member);

        if (OrganizationRole::normalize($actor?->role) !== OrganizationRole::Owner) {
            return false;
        }

        return OrganizationRole::normalize($member->role) !== OrganizationRole::Owner;
    }

    public function leave(User $user, OrganizationMember $member): bool
    {
        return (int) $member->user_id === (int) $user->getKey()
            && OrganizationRole::normalize($member->role) !== OrganizationRole::Owner;
    }

    public function delete(User $user, OrganizationMember $member): bool
    {
        return $this->manage($user, $member)
            && ($this->outranks($user, $member)
                || ((int) $member->user_id === (int) $user->getKey() && ! $member->awaitsResume()));
    }

    public function suspendOrResume(User $user, OrganizationMember $member): bool
    {
        return $this->manage($user, $member) && $this->outranks($user, $member);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /**
     * An admin's seat answers to the owner and to entitled staff, never to an admin.
     */
    private function outranks(User $user, OrganizationMember $member): bool
    {
        return OrganizationRole::normalize($member->role) !== OrganizationRole::Admin
            || $this->staffCanManage($user)
            || OrganizationRole::normalize($this->membership($user, $member)?->role) === OrganizationRole::Owner;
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

    private function manages(User $user, OrganizationMember $member): bool
    {
        return $this->membership($user, $member)?->managesOrganization() === true;
    }

    private function membership(User $user, OrganizationMember $member): ?OrganizationMember
    {
        return OrganizationMember::query()
            ->where('organization_id', $member->organization_id)
            ->where('user_id', $user->getKey())
            ->whereHas('organization', fn ($organization) => $organization->where('status', '!=', Organization::STATUS_CLOSED))
            ->first();
    }
}
