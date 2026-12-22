<?php

namespace App\Services\Billing;

use App\Models\User;

final class PaidSubscription
{
    /**
     * The free plan is the only priced-at-zero plan a buyer may hold here. `gift` is also priced
     * at zero and is a plan somebody was given, so its holder is a customer and not a target.
     * An absent, unreadable or guest subscription fails closed to the free tier.
     */
    public static function held(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        $subscription = $user->loadMissing('activeSubscription.plan')->activeSubscription;

        return $subscription !== null
            && $subscription->plan !== null
            && strtolower((string) $subscription->plan->code) !== FreeSubscriptionService::PLAN_CODE;
    }
}
