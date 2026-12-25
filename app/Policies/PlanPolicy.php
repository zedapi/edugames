<?php

namespace App\Policies;

use App\Models\Plan;
use App\Models\PromoCodeRedemption;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;
use Closure;
use Illuminate\Auth\Access\Response;

class PlanPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.plans_manage'));
    }

    public function view(User $user, Plan $plan): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Plan $plan): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, Plan $plan): Response|bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        if ($this->hasSubscriptions($plan)) {
            return Response::deny(__('admin.plans.errors.delete_has_subscriptions'));
        }

        if ($this->hasFinancialHistory($plan)) {
            return Response::deny(__('admin.plans.errors.delete_has_financial_history'));
        }

        return $this->hasCampaigns($plan)
            ? Response::deny(__('admin.plans.errors.delete_has_campaigns'))
            : Response::allow();
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    private function hasSubscriptions(Plan $plan): bool
    {
        return $this->hasRelatedRows($plan, 'subscriptions_count', fn (): bool => $plan->subscriptions()->exists());
    }

    private function hasFinancialHistory(Plan $plan): bool
    {
        return $this->hasRelatedRows($plan, 'payments_count', fn (): bool => $plan->payments()->exists())
            || $this->hasRelatedRows($plan, 'payment_intents_count', fn (): bool => $plan->paymentIntents()->exists())
            || $this->hasRelatedRows(
                $plan,
                'promo_code_redemptions_count',
                fn (): bool => PromoCodeRedemption::query()->where('plan_id', $plan->getKey())->exists(),
            );
    }

    private function hasCampaigns(Plan $plan): bool
    {
        return $this->hasRelatedRows($plan, 'price_campaigns_count', fn (): bool => $plan->priceCampaigns()->exists())
            || $this->hasRelatedRows($plan, 'premium_offer_campaigns_count', fn (): bool => $plan->premiumOfferCampaigns()->exists())
            || $this->hasRelatedRows($plan, 'premium_offers_count', fn (): bool => $plan->premiumOffers()->exists());
    }

    private function hasRelatedRows(Plan $plan, string $countAttribute, Closure $fallback): bool
    {
        $loadedCount = $plan->getAttribute($countAttribute);

        return $loadedCount === null
            ? (bool) $fallback()
            : (int) $loadedCount > 0;
    }
}
