<?php

namespace App\Services\Billing;

use App\Models\Plan;
use Illuminate\Support\Collection;

class PublicPricingCatalogService
{
    /**
     * @return Collection<int, Plan>
     */
    public function plans(): Collection
    {
        return Plan::query()
            ->where('is_active', true)
            ->where('is_public', true)
            // The team plan is priced per seat and lives on its own pricing tab.
            ->where('is_team', false)
            ->with('features')
            ->orderBy('sort_order')
            ->orderBy('price_minor')
            ->get();
    }

    public function teamPlan(): ?Plan
    {
        return Plan::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->where('is_team', true)
            ->with(['features', 'seatPrices'])
            ->orderBy('sort_order')
            ->first();
    }

    /**
     * @param  Collection<int, Plan>  $plans
     * @return array<string, array{amount: int, percent: int}>
     */
    public function savings(Collection $plans): array
    {
        $monthlyPlan = $plans
            ->first(fn (Plan $plan): bool => $plan->duration_months === 1 && (int) $plan->price_minor > 0);

        if (! $monthlyPlan) {
            return [];
        }

        $monthlyPrice = (int) $monthlyPlan->price_minor;

        return $plans
            ->filter(fn (Plan $plan): bool => $plan->duration_months > 1 && (int) $plan->price_minor > 0)
            ->mapWithKeys(function (Plan $plan) use ($monthlyPrice): array {
                $expected = $monthlyPrice * $plan->duration_months;
                $amount = max(0, $expected - (int) $plan->price_minor);

                if ($amount <= 0 || $expected <= 0) {
                    return [$plan->code => null];
                }

                return [
                    $plan->code => [
                        'amount' => $amount,
                        'percent' => (int) round(($amount / $expected) * 100),
                    ],
                ];
            })
            ->filter()
            ->all();
    }
}
