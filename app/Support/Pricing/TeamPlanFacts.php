<?php

namespace App\Support\Pricing;

final readonly class TeamPlanFacts
{
    /**
     * @param  list<array{min_seats: int, max_seats: int|null, unit_price_minor: int}>  $ladder
     * @param  array{seats: int, unit_price_minor: int, list_unit_price_minor: int, discount_percent: int, total_gross_minor: int, total_gross: string, unit_price: string, vat_rate_bp: int, currency: string}  $quote
     * @param  list<PlanFeatureFact>  $features
     */
    public function __construct(
        public string $code,
        public string $name,
        public string $periodLabel,
        public int $seatMin,
        public int $seatMax,
        public array $ladder,
        public array $quote,
        public array $features,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'period_label' => $this->periodLabel,
            'seat_min' => $this->seatMin,
            'seat_max' => $this->seatMax,
            'ladder' => $this->ladder,
            'quote' => $this->quote,
            'features' => array_map(fn (PlanFeatureFact $feature): array => $feature->toArray(), $this->features),
        ];
    }
}
