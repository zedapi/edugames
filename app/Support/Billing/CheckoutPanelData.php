<?php

namespace App\Support\Billing;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;

final readonly class CheckoutPanelData
{
    public function __construct(private CheckoutService $checkout) {}

    /**
     * @return array<string, mixed>
     */
    public function forUser(User $user, ?string $planCode = null, ?string $providerCode = null): array
    {
        $plans = $this->checkout->paidPlans();
        $providers = $this->checkout->checkoutProviderOptions();
        $selectedPlan = $this->checkout->defaultPlan((string) $planCode);
        $selectedProvider = $this->checkout->checkoutDefaultProvider($user, (string) $providerCode);

        return [
            'plans' => $plans,
            'selectedPlan' => $selectedPlan,
            'providers' => $providers,
            'selectedProvider' => $selectedProvider,
            // The campaign block renders from this quote and from nothing else. Rendering a
            // page never opens a window, so this reports the one the buyer already holds and
            // reads as the list price when they hold none (R-B.7).
            'serverQuote' => $selectedPlan === null
                ? null
                : CheckoutQuotePayload::fromQuote(
                    $this->checkout->quote($selectedPlan, $user, null, $selectedProvider, true),
                    (string) $selectedPlan->code,
                ),
            'prorationByPlan' => $plans
                ->mapWithKeys(fn ($plan): array => [
                    $plan->code => (int) $this->checkout->prorationCredit($user, $plan)['credit_minor'],
                ])
                ->all(),
            'providerMarkupByPlan' => $this->checkout->providerMarkupsByPlan($plans, array_keys($providers)),
            'railPricesByPlan' => $this->checkout->resolvedRailPricesByPlan($plans, array_keys($providers)),
            'recurringEnabled' => $this->checkout->cardTokenGateway()->recurringEnabledFor($user),
            'providerSubscriptionRenewing' => $this->renewingWithProvider($user),
            'pendingPayment' => $this->pendingPayment($user, $providers),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $providers
     * @return array<string, mixed>|null
     */
    private function pendingPayment(User $user, array $providers): ?array
    {
        $intent = $this->checkout->resumableIntentFor($user);

        if ($intent === null) {
            return null;
        }

        return [
            'public_id' => (string) $intent->public_id,
            'plan_name' => (string) ($intent->plan->name ?? ''),
            'provider_title' => (string) ($providers[(string) $intent->provider?->code]['title'] ?? ''),
            'amount_minor' => (int) $intent->amount_minor,
            'currency' => strtoupper((string) $intent->currency),
            'expires_at' => $intent->expires_at?->toIso8601String(),
        ];
    }

    private function renewingWithProvider(User $user): bool
    {
        return Subscription::query()
            ->renewingWithProvider()
            ->where('user_id', $user->getKey())
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->exists();
    }
}
