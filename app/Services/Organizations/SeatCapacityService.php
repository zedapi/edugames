<?php

namespace App\Services\Organizations;

use App\Models\OrganizationInvite;
use App\Models\OrganizationSubscription;

class SeatCapacityService
{
    /**
     * @return array<int, OrganizationInvite>
     */
    public function withdrawBeyondCapacity(OrganizationSubscription $licence): array
    {
        return [];
    }
}
