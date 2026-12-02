<?php

namespace App\Support\Pricing;

final readonly class PlanFeatureFact
{
    public function __construct(
        public string $key,
        public string $label,
        public ?string $detail,
        public bool $access,
        public bool $unlimited,
        public ?int $limit,
        public ?string $period,
    ) {}

    /**
     * @return array{key: string, label: string, detail: string|null, access: bool, unlimited: bool, limit: int|null, period: string|null}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'detail' => $this->detail,
            'access' => $this->access,
            'unlimited' => $this->unlimited,
            'limit' => $this->limit,
            'period' => $this->period,
        ];
    }
}
