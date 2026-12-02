<?php

namespace App\Policies;

use App\Models\OrganizationInvoice;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class OrganizationInvoicePolicy
{
    use ChecksAdminAccess;

    /**
     * The list carries school legal identities and charged totals, so it follows the
     * billing permissions like every other revenue resource — panel access alone is
     * not enough.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_view'))
            || $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    /**
     * Invoices carry the organization's bank requisites, so only an organization
     * admin — never an ordinary seated teacher — may read or download one.
     */
    public function view(User $user, OrganizationInvoice $invoice): bool
    {
        return $this->manages($user, $invoice)
            || $this->hasPermission($user, config('admin.permissions.payments_view'));
    }

    public function download(User $user, OrganizationInvoice $invoice): bool
    {
        return $this->view($user, $invoice);
    }

    public function markPaid(User $user, OrganizationInvoice $invoice): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function create(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function update(User $user, OrganizationInvoice $invoice): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function delete(User $user, OrganizationInvoice $invoice): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function manages(User $user, OrganizationInvoice $invoice): bool
    {
        return OrganizationMember::query()
            ->where('organization_id', $invoice->organization_id)
            ->where('user_id', $user->getKey())
            ->get()
            ->contains(fn (OrganizationMember $member): bool => $member->managesOrganization());
    }
}
