<?php

namespace App\Policies;

use App\Models\PremiumOfferCampaign;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;

class PremiumOfferCampaignPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function view(User $user, PremiumOfferCampaign $campaign): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, PremiumOfferCampaign $campaign): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Never: the offers a campaign owns are what a paid purchase is attributed to, and the
     * cooldowns it set are held on the buyer. Closing it is the kill switch.
     */
    public function delete(User $user, PremiumOfferCampaign $campaign): bool
    {
        return false;
    }
}
