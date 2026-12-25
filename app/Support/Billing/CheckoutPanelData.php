<?php

namespace App\Support\Billing;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PremiumOffer;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PremiumOfferCheckoutContext;
use App\Support\DateLocale;
use App\Support\Money;

final readonly class CheckoutPanelData
{
    public function __construct(
        private CheckoutService $checkout,
        private PremiumOfferCheckoutContext $offerContext,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forUser(User $user, ?string $planCode = null, ?string $providerCode = null, ?PremiumOffer $offer = null): array
    {
        $plans = $this->checkout->paidPlans();
        $providers = $this->checkout->checkoutProviderOptions();
        $session = request()->hasSession() ? request()->session() : null;
        // The offer's own dialog renders this panel before the click that binds the offer, so it
        // names the offer rather than waiting for the session to carry it. The binding still
        // happens on that click, and it is the binding the charge reads.
        $offer ??= $this->offerContext->activeOffer($user, $session);
        // An offer fixes both the plan and the rail. Leaving either to the request would let a
        // discounted quote be rendered against a plan the offer was never granted for.
        $selectedPlan = $offer === null
            ? $this->checkout->defaultPlan((string) $planCode)
            : $plans->firstWhere('code', (string) $offer->plan->code);
        $offerProviders = $offer === null
            ? []
            : array_intersect_key($providers, array_flip(PremiumOfferCheckoutContext::RAILS));
        $requestedProvider = (string) $providerCode;
        $selectedProvider = $offer === null
            ? $this->checkout->checkoutDefaultProvider($user, $requestedProvider)
            : (array_key_exists($requestedProvider, $offerProviders)
                ? $requestedProvider
                : (array_key_exists(PremiumOfferCheckoutContext::RAIL, $offerProviders)
                    ? PremiumOfferCheckoutContext::RAIL
                    : (string) array_key_first($offerProviders)));
        $offerPromoCode = $offer === null
            ? null
            : (($code = (string) $offer->promoCode?->code) === '' ? null : $code);
        $pendingPayment = $this->pendingPayment($user, $providers);
        $openCharge = $this->openCharge($user, $providers);

        return [
            'plans' => $offer === null ? $plans : $plans->where('code', (string) $offer->plan->code)->values(),
            'selectedPlan' => $selectedPlan,
            'providers' => $offer === null ? $providers : $offerProviders,
            'selectedProvider' => $selectedProvider,
            'premiumOffer' => $offer === null ? null : [
                'public_id' => (string) $offer->public_id,
                'stage' => (int) $offer->stage,
                'discount_percent' => $offer->discountPercent(),
            ],
            // The campaign block renders from this quote and from nothing else. Rendering a
            // page never opens a window, so this reports the one the buyer already holds and
            // reads as the list price when they hold none (R-B.7).
            'serverQuote' => $selectedPlan === null
                ? null
                : CheckoutQuotePayload::fromQuote(
                    $this->checkout->quote($selectedPlan, $user, $offerPromoCode, $selectedProvider, true, $offer !== null),
                    (string) $selectedPlan->code,
                    $offerPromoCode !== null,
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
            'pendingPayment' => $pendingPayment,
            'openCharge' => $openCharge,
            'lastPayment' => $pendingPayment === null && $openCharge === null ? $this->lastPayment($user) : null,
            'accountMarker' => CheckoutAccountMarker::for($user),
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

    /**
     * @param  array<string, array<string, mixed>>  $providers
     * @return array{summary: string, url: string}|null
     */
    private function openCharge(User $user, array $providers): ?array
    {
        $intent = $this->checkout->openChargeIntentFor($user);

        if ($intent === null) {
            return null;
        }

        $provider = (string) $intent->provider?->code;

        return [
            'summary' => implode(' · ', array_filter([
                (string) ($intent->plan->name ?? ''),
                Money::nonBreaking(Money::formatLocalized((int) $intent->amount_minor, $intent->currency)),
                (string) ($providers[$provider]['title'] ?? ''),
            ])),
            'url' => route('payments.return', [
                'locale' => app()->getLocale(),
                'provider' => $provider,
                'intent' => $intent->public_id,
            ]),
        ];
    }

    private function lastPayment(User $user): ?string
    {
        $payment = Payment::query()
            ->withAggregate('plan', 'name')
            ->withdrawalBalanceEligible()
            ->where('user_id', $user->getKey())
            ->whereNull('organization_subscription_id')
            ->where('status', PaymentStatus::Paid->value)
            ->where('paid_at', '>=', now()->subDay())
            ->latest('paid_at')
            ->latest('id')
            ->first();

        if ($payment === null) {
            return null;
        }

        return implode(' · ', array_filter([
            (string) $payment->getAttribute('plan_name'),
            Money::nonBreaking(Money::formatLocalized((int) $payment->amount_minor, $payment->currency)),
            DateLocale::format($payment->paid_at, __('billing.history_item.date_format')),
        ]));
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
