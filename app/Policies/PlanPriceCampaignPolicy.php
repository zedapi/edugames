<?php

namespace App\Policies;

use App\Models\PlanPriceCampaign;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;
use Illuminate\Auth\Access\Response;

class PlanPriceCampaignPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function view(User $user, PlanPriceCampaign $campaign): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, PlanPriceCampaign $campaign): bool
    {
        return $this->viewAny($user);
    }

    /**
     * A campaign a buyer has already been quoted at is evidence of the price they were shown,
     * so it is withdrawn by deactivating it; only one nobody ever held is deleted.
     */
    public function delete(User $user, PlanPriceCampaign $campaign): Response|bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        return $campaign->holds()->exists()
            ? Response::deny(__('admin.plan_price_campaigns.errors.delete_has_holds'))
            : Response::allow();
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }
}
