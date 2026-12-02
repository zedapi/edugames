<?php

namespace App\Services\Billing;

use App\Models\Plan;

/**
 * Paynet's own tariff buttons, as configured on their side. The terminal never asks what the
 * buyer owes: it offers one button per plan and `PerformTransaction` resolves the buyer's
 * pending intent by the amount pressed, so an order priced anywhere other than a button cannot
 * be paid at all. The rail therefore charges the button, whatever the list price does, and this
 * is the one place that figure lives (owner decision 2026-11-25, O-287).
 */
class PaynetTariffService
{
    public const PROVIDER = 'paynet';

    public function appliesToProvider(?string $providerCode): bool
    {
        return strtolower(trim((string) $providerCode)) === self::PROVIDER;
    }

    public function amountMinorFor(Plan $plan, ?string $providerCode = self::PROVIDER): ?int
    {
        if (! $this->appliesToProvider($providerCode)) {
            return null;
        }

        $amount = $this->tariffs()[strtolower(trim((string) $plan->code))] ?? null;

        return is_int($amount) && $amount > 0 ? $amount : null;
    }

    /**
     * @return array<int, string>
     */
    public function planCodesAtAmountMinor(int $amountMinor): array
    {
        if ($amountMinor <= 0) {
            return [];
        }

        return array_keys(array_filter(
            $this->tariffs(),
            fn (int $tariffMinor): bool => $tariffMinor === $amountMinor,
        ));
    }

    public function isTariffAmount(int $amountMinor): bool
    {
        return $this->planCodesAtAmountMinor($amountMinor) !== [];
    }

    /**
     * @return array<string, int>
     */
    private function tariffs(): array
    {
        $configured = config('edugames.payments.paynet.tariffs', []);
        $tariffs = [];

        foreach (is_array($configured) ? $configured : [] as $code => $amountMinor) {
            $code = strtolower(trim((string) $code));
            $amountMinor = (int) $amountMinor;

            if ($code !== '' && $amountMinor > 0) {
                $tariffs[$code] = $amountMinor;
            }
        }

        return $tariffs;
    }
}
