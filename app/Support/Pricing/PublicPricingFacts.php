<?php

namespace App\Support\Pricing;

final readonly class PublicPricingFacts
{
    public const SCHEMA_VERSION = 1;

    public const RENDER_BOTH = 'both';

    public const RENDER_LOCAL = 'local';

    public const RENDER_INTERNATIONAL = 'international';

    /**
     * @param  list<PlanFacts>  $plans
     * @param  array<string, mixed>  $limits
     * @param  array<string, mixed>  $legal
     */
    public function __construct(
        public string $locale,
        public array $plans,
        public bool $organizationsEnabled,
        public ?TeamPlanFacts $team,
        public bool $internationalRailAvailable,
        public array $limits,
        public array $legal,
        // Kept out of `toCanonicalArray()` so the hash stays country-free.
        public string $priceRendering,
        // Same exclusion, same reason: it is read from the rail this visitor's request
        // resolves to. False while the country-priced rendering is off, because that page
        // must not consult the country resolver at all.
        public bool $preselectedRailQuotesForeignCurrency = false,
    ) {}

    /**
     * @return list<PlanFacts>
     */
    public function paidPlans(): array
    {
        return array_values(array_filter($this->plans, fn (PlanFacts $plan): bool => ! $plan->isFree));
    }

    /**
     * @return array<string, mixed>
     */
    public function toCanonicalArray(): array
    {
        return self::sortKeys([
            'schema_version' => self::SCHEMA_VERSION,
            'locale' => $this->locale,
            'plans' => array_map(fn (PlanFacts $plan): array => $plan->toArray(), $this->plans),
            'organizations_enabled' => $this->organizationsEnabled,
            'team' => $this->team?->toArray(),
            'international_rail_available' => $this->internationalRailAvailable,
            'limits' => $this->limits,
            'legal' => $this->legal,
        ]);
    }

    public function hash(): string
    {
        return hash('sha256', json_encode($this->toCanonicalArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sortKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortKeys($item);
            }
        }

        return $value;
    }
}
