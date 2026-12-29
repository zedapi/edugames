<?php

namespace App\Services\Organizations;

use App\Models\Plan;
use App\Models\PlanProviderPrice;
use App\Models\PlanSeatPrice;
use App\Support\Money;
use App\Support\VatSplit;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrganizationQuoteService
{
    public const CHANNEL_CARD = 'card';

    public const CHANNEL_INVOICE = 'invoice';

    /**
     * Server-side seat quote. The client submits `seats` only; price, discount, VAT
     * and total are always recomputed here and the gross total is the only figure
     * ever written to payment_intents.amount_minor.
     *
     * @return array<string, mixed>
     */
    public function quote(Plan $plan, int $seats, string $channel = self::CHANNEL_CARD): array
    {
        $this->assertPurchasablePlan($plan);

        $seats = $this->assertSeatsInRange($plan, $seats);
        $channel = $this->normalizeChannel($channel);

        $band = $this->resolveBand($plan, $seats);
        $unitPriceMinor = $band->unit_price_minor ?? (int) $plan->price_minor;

        if ($band === null) {
            Log::warning('billing.ladder_gap', [
                'plan_code' => $plan->code,
                'seats' => $seats,
            ]);
        }

        $listUnitPriceMinor = (int) $plan->price_minor;
        $subtotalGrossMinor = $unitPriceMinor * $seats;
        $providerMarkupMinor = $channel === self::CHANNEL_CARD
            ? $this->providerMarkupMinor($subtotalGrossMinor)
            : 0;
        $totalGrossMinor = $subtotalGrossMinor + $providerMarkupMinor;

        $vat = VatSplit::extract($totalGrossMinor, $this->vatRateBp());

        return [
            'plan_code' => (string) $plan->code,
            'plan_id' => (int) $plan->getKey(),
            'seats' => $seats,
            'unit_price_minor' => $unitPriceMinor,
            'list_unit_price_minor' => $listUnitPriceMinor,
            'discount_bp' => $this->discountBp($listUnitPriceMinor, $unitPriceMinor),
            'discount_percent' => $this->discountPercent($listUnitPriceMinor, $unitPriceMinor),
            'subtotal_gross_minor' => $subtotalGrossMinor,
            'provider_markup_minor' => $providerMarkupMinor,
            'total_gross_minor' => $totalGrossMinor,
            'vat_rate_bp' => $vat['rate_bp'],
            'net_minor' => $vat['net_minor'],
            'vat_minor' => $vat['vat_minor'],
            'currency' => (string) ($plan->currency ?: 'UZS'),
            'channel' => $channel,
            'ladder_band' => $band === null ? null : [
                'min_seats' => (int) $band->min_seats,
                'max_seats' => $band->max_seats === null ? null : (int) $band->max_seats,
            ],
            'unit_price' => Money::major($unitPriceMinor),
            'list_unit_price' => Money::major($listUnitPriceMinor),
            'subtotal_gross' => Money::major($subtotalGrossMinor),
            'total_gross' => Money::major($totalGrossMinor),
            'net' => Money::major($vat['net_minor']),
            'vat' => Money::major($vat['vat_minor']),
        ];
    }

    /**
     * Prorated charge for seats added mid-period. The new unit price applies only to
     * the added seats for the remainder of the period; existing seats keep their
     * snapshot until renewal, and no retroactive credit is issued. When the next period
     * is already paid with more seats, the added seats it covers are charged only until
     * it begins. The divisor is one plan period whatever the term's own length. Every
     * payment method can carry a whole so'm, so the sum is rounded once, down to that.
     *
     * @return array<string, mixed>
     */
    public function addSeatsQuote(
        Plan $plan,
        int $seatsPaid,
        int $addedSeats,
        \Illuminate\Support\Carbon $periodStartsAt,
        \Illuminate\Support\Carbon $periodEndsAt,
        ?\Illuminate\Support\Carbon $nextPeriodStartsAt = null,
        int $nextPeriodSeats = 0,
    ): array {
        $this->assertPurchasablePlan($plan);

        if ($addedSeats < 1) {
            throw ValidationException::withMessages([
                'seats' => __('organization.errors.seats_out_of_range'),
            ]);
        }

        $newTotalSeats = $this->assertSeatsInRange($plan, $seatsPaid + $addedSeats);

        $band = $this->resolveBand($plan, $newTotalSeats);
        $newUnitMinor = $band->unit_price_minor ?? (int) $plan->price_minor;

        $now = now();
        $spanDays = max(1, (int) ceil(max(1, $periodEndsAt->getTimestamp() - $periodStartsAt->getTimestamp()) / 86400));
        $planPeriodEndsAt = $periodStartsAt->copy()->addMonthsNoOverflow(max(1, (int) $plan->duration_months));
        $periodDays = max(1, (int) ceil(max(1, $planPeriodEndsAt->getTimestamp() - $periodStartsAt->getTimestamp()) / 86400));
        $daysUntil = static fn (\Illuminate\Support\Carbon $end): int => min(
            $spanDays,
            max(1, (int) ceil(max(0, $end->getTimestamp() - $now->getTimestamp()) / 86400)),
        );
        $remainingDays = $daysUntil($periodEndsAt);

        $untilNextPeriod = $nextPeriodStartsAt === null ? 0 : min($addedSeats, max(0, $nextPeriodSeats - $seatsPaid));
        $seatParts = array_values(array_filter([
            ['seats' => $untilNextPeriod, 'ends_at' => $nextPeriodStartsAt],
            ['seats' => $addedSeats - $untilNextPeriod, 'ends_at' => $periodEndsAt],
        ], static fn (array $part): bool => $part['seats'] > 0));

        $seatDays = array_map(static fn (array $part): int => $part['seats'] * $daysUntil($part['ends_at'] ?? $periodEndsAt), $seatParts);
        $chargeMinor = intdiv(array_sum($seatDays) * $newUnitMinor, $periodDays * 100) * 100;
        $assignedMinor = 0;

        foreach ($seatParts as $index => $part) {
            $partMinor = $index === array_key_last($seatParts)
                ? $chargeMinor - $assignedMinor
                : intdiv($seatDays[$index] * $newUnitMinor, $periodDays);
            $assignedMinor += $partMinor;
            $seatParts[$index]['total_minor'] = $partMinor;
        }

        $vat = VatSplit::extract($chargeMinor, $this->vatRateBp());

        return [
            'plan_code' => (string) $plan->code,
            'plan_id' => (int) $plan->getKey(),
            'seats' => $newTotalSeats,
            'added_seats' => $addedSeats,
            'seat_parts' => $seatParts,
            'unit_price_minor' => $newUnitMinor,
            'list_unit_price_minor' => (int) $plan->price_minor,
            'discount_bp' => $this->discountBp((int) $plan->price_minor, $newUnitMinor),
            'discount_percent' => $this->discountPercent((int) $plan->price_minor, $newUnitMinor),
            'remaining_days' => $remainingDays,
            'period_days' => $periodDays,
            'subtotal_gross_minor' => $chargeMinor,
            'provider_markup_minor' => 0,
            'total_gross_minor' => $chargeMinor,
            'vat_rate_bp' => $vat['rate_bp'],
            'net_minor' => $vat['net_minor'],
            'vat_minor' => $vat['vat_minor'],
            'currency' => (string) ($plan->currency ?: 'UZS'),
            'channel' => self::CHANNEL_CARD,
            'total_gross' => Money::major($chargeMinor),
            'unit_price' => Money::major($newUnitMinor),
        ];
    }

    public function resolveBand(Plan $plan, int $seats): ?PlanSeatPrice
    {
        // reorder(), not orderByDesc(): the relation carries an ascending min_seats
        // order that would otherwise win and resolve an overlapping ladder to the
        // cheapest-numbered band instead of the one the seat count reaches.
        $band = $plan->seatPrices()
            ->where('min_seats', '<=', $seats)
            ->where(function ($query) use ($seats): void {
                $query->whereNull('max_seats')
                    ->orWhere('max_seats', '>=', $seats);
            })
            ->reorder('min_seats', 'desc')
            ->first();

        return $band instanceof PlanSeatPrice ? $band : null;
    }

    /**
     * Floored twice, so the badge is always at or below the real discount and the
     * page can never claim a saving the buyer does not get.
     */
    public function discountBp(int $listMinor, int $unitMinor): int
    {
        if ($listMinor <= 0 || $unitMinor >= $listMinor) {
            return 0;
        }

        return intdiv(($listMinor - $unitMinor) * 10000, $listMinor);
    }

    public function discountPercent(int $listMinor, int $unitMinor): int
    {
        return intdiv($this->discountBp($listMinor, $unitMinor), 100);
    }

    public function maxOnlineSeats(Plan $plan): int
    {
        return (int) ($plan->seat_max ?? config('organizations.seats_max_online', 99));
    }

    public function vatRateBp(): int
    {
        if (config('organizations.prices_include_vat') !== true) {
            // The whole pricing surface is built on extraction. Adding VAT on top
            // would make the charged amount differ from the displayed amount.
            throw new \RuntimeException('organizations.prices_include_vat must stay true; VAT is extracted, never appended.');
        }

        return max(0, (int) config('organizations.vat_rate_bp', 0));
    }

    private function assertPurchasablePlan(Plan $plan): void
    {
        if (! $plan->is_team || ! $plan->is_active) {
            throw ValidationException::withMessages([
                'plan' => __('organization.errors.plan_not_available'),
            ]);
        }

        // A licence is quoted in soum with a VAT split and a zero provider markup, and the
        // renewing international rail is refused for it elsewhere. A team plan carrying an
        // absolute non-soum provider price has no quote here rather than a soum figure
        // computed from a dollar list price.
        $currency = strtoupper(trim((string) ($plan->currency ?: 'UZS')));

        $foreignProviderPrice = PlanProviderPrice::query()
            ->where('plan_id', $plan->getKey())
            ->whereNotNull('price_minor')
            ->whereNotNull('currency')
            ->where('currency', '!=', 'UZS')
            ->exists();

        if ($currency !== 'UZS' || $foreignProviderPrice) {
            throw ValidationException::withMessages([
                'plan' => __('organization.errors.plan_not_available'),
            ]);
        }
    }

    private function assertSeatsInRange(Plan $plan, int $seats): int
    {
        $min = max(1, (int) $plan->seat_min);
        $max = $this->maxOnlineSeats($plan);

        if ($seats < $min || $seats > $max) {
            throw ValidationException::withMessages([
                'seats' => __('organization.errors.seats_out_of_range', ['min' => $min, 'max' => $max]),
            ]);
        }

        return $seats;
    }

    private function normalizeChannel(string $channel): string
    {
        $channel = strtolower(trim($channel));

        return $channel === self::CHANNEL_INVOICE ? self::CHANNEL_INVOICE : self::CHANNEL_CARD;
    }

    /**
     * Mirrors CheckoutService's provider markup semantics: no markup is configured
     * today, and the markup is part of the gross amount when one is.
     */
    private function providerMarkupMinor(int $amountMinor): int
    {
        return 0;
    }
}
