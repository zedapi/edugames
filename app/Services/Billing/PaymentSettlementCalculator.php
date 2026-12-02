<?php

namespace App\Services\Billing;

use App\Models\Payment;

class PaymentSettlementCalculator
{
    public const SOURCE_PROVIDER_FIGURES = 'provider_figures';

    public const SOURCE_CONTRACT_RATE = 'contract_rate';

    public const SOURCE_RATE_UNKNOWN = 'rate_unknown';

    public const SOURCE_MISSING_PROVIDER_FIGURES = 'missing_provider_figures';

    public const SOURCE_NO_RATE = 'no_rate';

    private const LEMON_SQUEEZY = 'lemon_squeezy';

    /**
     * @param  array<string, mixed>  $providerPayload
     * @return array{gross_minor:int|null,tax_minor:int|null,fee_minor:int|null,net_minor:int|null,settlement:array<string, mixed>}
     */
    public function settle(string $providerCode, int $amountMinor, array $providerPayload = []): array
    {
        if ($providerCode === self::LEMON_SQUEEZY) {
            return $this->lemonSqueezy($amountMinor, $providerPayload);
        }

        $amountMinor = max(0, $amountMinor);
        $bps = config('edugames.payments.settlement.fee_bps.'.$providerCode);

        if (! is_int($bps) || $bps < 0) {
            if (in_array($providerCode, (array) config('edugames.payments.settlement.no_fee_codes', []), true)) {
                return $this->result($amountMinor, 0, 0, [
                    'source' => self::SOURCE_RATE_UNKNOWN,
                    'provider' => $providerCode,
                ]);
            }

            return [
                'gross_minor' => $amountMinor,
                'tax_minor' => 0,
                'fee_minor' => null,
                'net_minor' => null,
                'settlement' => [
                    'source' => self::SOURCE_NO_RATE,
                    'provider' => $providerCode,
                ],
            ];
        }

        $fee = $this->share($amountMinor, $bps);

        return $this->result($amountMinor, 0, $fee, [
            'source' => self::SOURCE_CONTRACT_RATE,
            'provider' => $providerCode,
            'fee_bps' => $bps,
        ]);
    }

    /**
     * @param  array<string, mixed>  $providerPayload
     * @return array{gross_minor:int|null,tax_minor:int|null,fee_minor:int|null,net_minor:int|null,settlement:array<string, mixed>}
     */
    public function settlePayment(Payment $payment, array $providerPayload = []): array
    {
        $payment->loadMissing(['provider', 'intent']);

        if ($providerPayload === []) {
            $stored = $payment->intent?->metadata['provider_payload'] ?? [];
            $providerPayload = is_array($stored) ? $stored : [];
        }

        return $this->settle((string) $payment->provider?->code, (int) $payment->amount_minor, $providerPayload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{gross_minor:int|null,tax_minor:int|null,fee_minor:int|null,net_minor:int|null,settlement:array<string, mixed>}
     */
    private function lemonSqueezy(int $amountMinor, array $payload): array
    {
        $attributes = data_get($payload, 'data.attributes');
        $attributes = is_array($attributes) ? $attributes : [];

        $total = $this->integer($attributes['total'] ?? null);
        $tax = $this->integer($attributes['tax'] ?? null) ?? 0;
        $totalUsdCents = $this->integer($attributes['total_usd'] ?? null);
        $taxUsdCents = $this->integer($attributes['tax_usd'] ?? null) ?? 0;
        $rate = is_numeric($attributes['currency_rate'] ?? null) ? (float) $attributes['currency_rate'] : 0.0;

        // A dollar store reports `currency_rate = 1.0` and `total_usd === total`, which the
        // soum-store guard below reads as a missing figure: every dollar payment would then
        // carry a null fee and net, count as zero net revenue and sit in the admin
        // "unsettled" tile with no command able to repair it.
        $sameCurrency = $rate === 1.0 && $total !== null && $totalUsdCents === $total;

        if ($total === null || $totalUsdCents === null || $rate <= 0.0 || ($rate >= 1.0 && ! $sameCurrency) || $tax < 0 || $tax > $total) {
            return [
                'gross_minor' => null,
                'tax_minor' => null,
                'fee_minor' => null,
                'net_minor' => null,
                'settlement' => [
                    'source' => self::SOURCE_MISSING_PROVIDER_FIGURES,
                    'provider' => self::LEMON_SQUEEZY,
                    'amount_minor' => $amountMinor,
                ],
            ];
        }

        $rates = (array) config('edugames.payments.settlement.lemon_squeezy');
        $fixedCents = (int) ($rates['fixed_usd_cents'] ?? 0);
        $percentBps = (int) ($rates['platform_bps'] ?? 0)
            + (int) ($rates['international_bps'] ?? 0)
            + (int) ($rates['subscription_bps'] ?? 0);
        $payoutBps = (int) ($rates['payout_bps'] ?? 0);

        $platformCents = $fixedCents + $this->share($totalUsdCents, $percentBps);
        $payoutCents = $this->share(max(0, $totalUsdCents - $taxUsdCents - $platformCents), $payoutBps);

        $platformMinor = (int) round($platformCents / $rate);
        $payoutMinor = (int) round($payoutCents / $rate);

        return $this->result($total, $tax, $platformMinor + $payoutMinor, [
            'source' => self::SOURCE_PROVIDER_FIGURES,
            'provider' => self::LEMON_SQUEEZY,
            'currency_rate' => (string) $attributes['currency_rate'],
            'tax_rate' => $attributes['tax_rate'] ?? null,
            'tax_inclusive' => ($attributes['tax_inclusive'] ?? null) === true,
            'total_usd_cents' => $totalUsdCents,
            'tax_usd_cents' => $taxUsdCents,
            'platform_fee_usd_cents' => $platformCents,
            'payout_fee_usd_cents' => $payoutCents,
            'platform_fee_minor' => $platformMinor,
            'payout_fee_minor' => $payoutMinor,
            'rates' => $rates,
        ]);
    }

    /**
     * @param  array<string, mixed>  $settlement
     * @return array{gross_minor:int,tax_minor:int,fee_minor:int,net_minor:int,settlement:array<string, mixed>}
     */
    private function result(int $gross, int $tax, int $fee, array $settlement): array
    {
        return [
            'gross_minor' => $gross,
            'tax_minor' => $tax,
            'fee_minor' => $fee,
            'net_minor' => $gross - $tax - $fee,
            'settlement' => $settlement,
        ];
    }

    private function share(int $amount, int $bps): int
    {
        return intdiv($amount * $bps + 5000, 10000);
    }

    private function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            return (int) $value;
        }

        return null;
    }
}
