<?php

namespace App\Support\Pricing;

final readonly class PlanFacts
{
    /**
     * @param  list<PlanFeatureFact>  $features
     * @param  array{amount_minor: int, amount: string, percent: int}|null  $savings
     * @param  array{amount_minor: int, amount: string, percent: int}|null  $internationalSavings
     */
    public function __construct(
        public string $code,
        public string $name,
        public int $priceMinor,
        public string $price,
        public bool $isFree,
        public int $durationMonths,
        public string $billingPeriod,
        public string $periodLabel,
        public bool $isRecommended,
        public ?array $savings,
        public array $features,
        public ?int $internationalPriceMinor = null,
        public ?string $internationalCurrency = null,
        public ?string $internationalPrice = null,
        public ?array $internationalSavings = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'price_minor' => $this->priceMinor,
            'price' => $this->price,
            'is_free' => $this->isFree,
            'duration_months' => $this->durationMonths,
            'billing_period' => $this->billingPeriod,
            'period_label' => $this->periodLabel,
            'is_recommended' => $this->isRecommended,
            'savings' => $this->savings,
            'international_price_minor' => $this->internationalPriceMinor,
            'international_currency' => $this->internationalCurrency,
            'international_price' => $this->internationalPrice,
            'international_savings' => $this->internationalSavings,
            'features' => array_map(fn (PlanFeatureFact $feature): array => $feature->toArray(), $this->features),
        ];
    }
}
