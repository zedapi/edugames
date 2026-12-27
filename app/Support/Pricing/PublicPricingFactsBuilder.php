<?php

namespace App\Support\Pricing;

use App\Models\Plan;
use App\Models\PlanFeature;
use App\Services\Admin\AdminSettingsService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\Providers\LemonSqueezyPaymentProvider;
use App\Services\Billing\PublicPricingCatalogService;
use App\Services\Games\GameSetQuota;
use App\Services\Organizations\OrganizationQuoteService;
use App\Support\LegalDocuments;
use App\Support\Money;
use App\Support\PlanFeatureCopy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;

class PublicPricingFactsBuilder
{
    public function __construct(
        private readonly PublicPricingCatalogService $catalog,
        private readonly OrganizationQuoteService $quotes,
        private readonly GameSetQuota $gameSetQuota,
    ) {}

    public function build(?string $locale = null, ?bool $organizationsEnabled = null, ?string $country = null): PublicPricingFacts
    {
        $previousLocale = App::getLocale();
        $locale ??= $previousLocale;
        App::setLocale($locale);

        try {
            return $this->assemble(
                $locale,
                $organizationsEnabled ?? (bool) app(AdminSettingsService::class)->currentValue('security.organizations_enabled'),
                $country,
            );
        } finally {
            App::setLocale($previousLocale);
        }
    }

    private function assemble(string $locale, bool $organizationsEnabled, ?string $country): PublicPricingFacts
    {
        $plans = $this->catalog->plans();
        $savings = $this->catalog->savings($plans);
        $teamPlan = $organizationsEnabled ? $this->catalog->teamPlan() : null;
        // One instance for the whole page: the resolver's cache lives on it, and
        // `CheckoutService` is bound neither as a singleton nor scoped, so resolving it per
        // plan would read an empty cache every time.
        $checkout = app(CheckoutService::class);
        $internationalRailAvailable = $checkout->isProviderAvailable(LemonSqueezyPaymentProvider::CODE);

        if ($internationalRailAvailable) {
            $checkout->primeResolvedPrices($plans, [LemonSqueezyPaymentProvider::CODE]);
        }

        $railCheckout = $internationalRailAvailable ? $checkout : null;
        $railCurrencies = $country === null ? [] : $this->preselectedRailCurrencies($plans, $checkout, $country);
        $internationalSavings = $this->internationalSavings($plans, $railCheckout);

        $planFacts = array_values($plans->map(fn (Plan $plan): PlanFacts => $this->planFacts(
            $plan,
            $savings[$plan->code] ?? null,
            $railCheckout,
            $internationalSavings[$plan->code] ?? null,
        ))->all());
        $team = $teamPlan instanceof Plan ? $this->teamFacts($teamPlan) : null;

        return new PublicPricingFacts(
            locale: $locale,
            plans: $planFacts,
            organizationsEnabled: $organizationsEnabled,
            team: $team,
            internationalRailAvailable: $internationalRailAvailable,
            limits: $this->limits(),
            priceRendering: $this->priceRendering($country, $planFacts, $team, $railCurrencies),
            preselectedRailQuotesForeignCurrency: $railCurrencies !== [] && $railCurrencies !== ['UZS'],
            legal: [
                'versions' => (array) config('legal.versions', []),
                'placeholders' => LegalDocuments::placeholders($locale),
            ],
        );
    }

    /**
     * Null is the switch off; an unresolved country renders as Uzbekistan. The dollar
     * rendering needs one currency across every paid plan and no team quote beside them:
     * a second currency, or a plan still in soum, states two prices on one page
     * (O-247, SEC-19, SEC-20, SEC-22).
     *
     * A single figure may only be printed in the currency the rail the checkout pre-selects
     * for this visitor will quote: a soum-quoting rail forces the soum-only card whatever
     * the country, and the dollar card is reachable only while that rail is the one priced
     * in the dollars it shows (UI-19, retro-05).
     *
     * @param  list<PlanFacts>  $plans
     * @param  list<string>  $railCurrencies
     */
    private function priceRendering(?string $country, array $plans, ?TeamPlanFacts $team, array $railCurrencies): string
    {
        if ($country === null) {
            return PublicPricingFacts::RENDER_BOTH;
        }

        if ($railCurrencies === ['UZS']) {
            return PublicPricingFacts::RENDER_LOCAL;
        }

        $code = strtoupper(trim($country));
        $paid = array_values(array_filter($plans, static fn (PlanFacts $plan): bool => ! $plan->isFree));
        $currencies = array_values(array_unique(array_map(
            static fn (PlanFacts $plan): ?string => $plan->internationalCurrency,
            $paid,
        )));

        return count($currencies) === 1
            && $currencies[0] !== null
            && $team === null
            && $code !== ''
            && $code !== 'UZ'
            ? PublicPricingFacts::RENDER_INTERNATIONAL
            : PublicPricingFacts::RENDER_BOTH;
    }

    /**
     * @param  Collection<int, Plan>  $plans
     * @return list<string>
     */
    private function preselectedRailCurrencies(Collection $plans, CheckoutService $checkout, string $country): array
    {
        // Same checkoutDefaultProvider path the checkout page uses (session remembered rail
        // included). The country argument is the page's already-resolved visitor country so
        // facts built outside a live request IP still share the one rail-order gate.
        $providerCode = $checkout->checkoutDefaultProvider(
            auth()->user(),
            (string) session('billing.selected_provider_code', ''),
            $country,
        );
        $paid = $plans->filter(static fn (Plan $plan): bool => (int) $plan->price_minor > 0);
        $checkout->primeResolvedPrices($paid, [$providerCode]);

        return array_values(array_unique($paid
            ->map(fn (Plan $plan): string => (string) $checkout->resolvedPrice($plan, $providerCode)['currency'])
            ->all()));
    }

    /**
     * The soum ladder's percent is not the dollar ladder's: 39.99 against twelve times 4.99
     * is 33 % where 199 000 against twelve times 29 000 is 43 %. A badge rendered beside a
     * dollar headline is computed over the dollar amounts or it is not rendered (UI-17).
     *
     * @param  Collection<int, Plan>  $plans
     * @return array<string, array{amount: int, percent: int}>
     */
    private function internationalSavings(Collection $plans, ?CheckoutService $checkout): array
    {
        $paid = $plans->filter(static fn (Plan $plan): bool => (int) $plan->price_minor > 0);
        $monthly = $paid->first(static fn (Plan $plan): bool => (int) $plan->duration_months === 1);
        $monthlyPrice = $monthly instanceof Plan ? $this->internationalPrice($monthly, $checkout) : null;

        if ($monthlyPrice === null) {
            return [];
        }

        return $paid
            ->filter(static fn (Plan $plan): bool => (int) $plan->duration_months > 1)
            ->mapWithKeys(function (Plan $plan) use ($checkout, $monthlyPrice): array {
                $price = $this->internationalPrice($plan, $checkout);

                if ($price === null || $price['currency'] !== $monthlyPrice['currency']) {
                    return [$plan->code => null];
                }

                $expected = (int) $monthlyPrice['amount_minor'] * (int) $plan->duration_months;
                $amount = max(0, $expected - (int) $price['amount_minor']);

                if ($amount <= 0 || $expected <= 0) {
                    return [$plan->code => null];
                }

                return [$plan->code => [
                    'amount' => $amount,
                    'percent' => (int) round(($amount / $expected) * 100),
                ]];
            })
            ->filter()
            ->all();
    }

    /**
     * The soum ladder stays this plan's price; the international rail's own amount is a
     * second pair beside it, because the price belongs to the rail and not to the reader,
     * and both are shown to every visitor (O-244). Null while that rail is unavailable or
     * still quotes the domestic amount plus its delta. UI-12: a soum price on this rail is
     * not an "international card" price — it would reprint the headline figure under a
     * second label and flip the page's dollar note.
     *
     * @return array{amount_minor:int, currency:string, store_key:string, absolute:bool}|null
     */
    private function internationalPrice(Plan $plan, ?CheckoutService $checkout): ?array
    {
        $international = $checkout?->resolvedPrice($plan, LemonSqueezyPaymentProvider::CODE);

        return $international !== null
            && $international['absolute']
            && $international['currency'] !== 'UZS'
                ? $international
                : null;
    }

    /**
     * @param  array{amount: int, percent: int}|null  $savings
     * @param  array{amount: int, percent: int}|null  $internationalSavings
     */
    private function planFacts(Plan $plan, ?array $savings, ?CheckoutService $checkout, ?array $internationalSavings): PlanFacts
    {
        $international = $this->internationalPrice($plan, $checkout);

        return new PlanFacts(
            code: (string) $plan->code,
            name: (string) $plan->name,
            priceMinor: (int) $plan->price_minor,
            price: Money::fromMinor((int) $plan->price_minor),
            isFree: (int) $plan->price_minor <= 0,
            durationMonths: (int) $plan->duration_months,
            billingPeriod: (string) $plan->billing_period,
            periodLabel: $this->periodLabel($plan),
            isRecommended: (bool) $plan->is_recommended,
            savings: $savings === null ? null : [
                'amount_minor' => (int) $savings['amount'],
                'amount' => Money::fromMinor((int) $savings['amount']),
                'percent' => (int) $savings['percent'],
            ],
            features: $this->featureFacts($plan),
            internationalPriceMinor: $international === null ? null : (int) $international['amount_minor'],
            internationalCurrency: $international === null ? null : (string) $international['currency'],
            internationalPrice: $international === null
                ? null
                : Money::fromMinor((int) $international['amount_minor'], (string) $international['currency']),
            internationalSavings: $international === null || $internationalSavings === null ? null : [
                'amount_minor' => (int) $internationalSavings['amount'],
                'amount' => Money::fromMinor((int) $internationalSavings['amount'], (string) $international['currency']),
                'percent' => (int) $internationalSavings['percent'],
            ],
        );
    }

    private function teamFacts(Plan $plan): TeamPlanFacts
    {
        $seatMin = (int) $plan->seat_min;
        $quote = $this->quotes->quote($plan, $seatMin, OrganizationQuoteService::CHANNEL_CARD);

        return new TeamPlanFacts(
            code: (string) $plan->code,
            name: (string) $plan->name,
            periodLabel: $this->periodLabel($plan),
            seatMin: $seatMin,
            seatMax: $this->quotes->maxOnlineSeats($plan),
            ladder: array_values($plan->seatPrices
                ->map(fn ($band): array => [
                    'min_seats' => (int) $band->min_seats,
                    'max_seats' => $band->max_seats === null ? null : (int) $band->max_seats,
                    'unit_price_minor' => (int) $band->unit_price_minor,
                ])
                ->all()),
            quote: [
                'seats' => (int) $quote['seats'],
                'unit_price_minor' => (int) $quote['unit_price_minor'],
                'list_unit_price_minor' => (int) $quote['list_unit_price_minor'],
                'discount_percent' => (int) $quote['discount_percent'],
                'total_gross_minor' => (int) $quote['total_gross_minor'],
                'total_gross' => Money::fromMinor((int) $quote['total_gross_minor']),
                'unit_price' => Money::fromMinor((int) $quote['unit_price_minor']),
                'vat_rate_bp' => (int) $quote['vat_rate_bp'],
                'currency' => (string) $quote['currency'],
            ],
            features: $this->featureFacts($plan),
        );
    }

    /**
     * @return list<PlanFeatureFact>
     */
    private function featureFacts(Plan $plan): array
    {
        return array_values($plan->catalogFeatures()
            ->map(fn (PlanFeature $feature): PlanFeatureFact => new PlanFeatureFact(
                key: (string) $feature->feature_key,
                label: PlanFeatureCopy::label($feature, $plan->code),
                detail: PlanFeatureCopy::detail($feature, $plan->code),
                access: PlanFeatureCopy::isAccess($feature),
                unlimited: PlanFeatureCopy::isUnlimited($feature),
                limit: $feature->unlimited ? null : max(0, (int) $feature->limit_value),
                period: $feature->period === null ? null : (string) $feature->period,
            ))
            ->all());
    }

    private function periodLabel(Plan $plan): string
    {
        $key = 'pricing.period_badges.'.$plan->billing_period;
        $translated = __($key);

        return $translated !== $key
            ? (string) $translated
            : (string) ($plan->description ?: $plan->billing_period);
    }

    /**
     * @return array<string, mixed>
     */
    private function limits(): array
    {
        $keys = Plan::catalogFeatureKeys();

        return [
            'feature_keys' => $keys,
            'access_features' => array_values(array_intersect((array) config('plans.access_features', []), $keys)),
            'scoped_features' => (array) config('plans.scoped_features', []),
            'free_fallback_limits' => (array) config('plans.free_fallback_limits', []),
            'game_set_monthly_quotas' => (array) config('plans.game_set_monthly_quotas', []),
            'game_set_fair_use' => [
                'limit' => $this->gameSetQuota->fairUseLimit(),
                'window_days' => $this->gameSetQuota->fairUseWindowDays(),
            ],
            'questions' => [
                'free_max' => (int) config('games.questions.free_max', 10),
                'paid_max' => (int) config('games.questions.paid_max', 60),
            ],
            'organization_seats_max_online' => (int) config('organizations.seats_max_online', 99),
        ];
    }
}
