<?php

namespace App\Services\Billing\Webhooks;

final class LegacyAmountNormalizer
{
    private const MAX_MINOR = 2147483647;

    public function parseClickMajorToMinor(mixed $value): ?int
    {
        $normalized = $this->normalizeDecimalString($value);
        if ($normalized === null || ! preg_match('/^\d+(?:\.\d{1,2})?$/', $normalized)) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');
        $fraction = substr(str_pad($fraction, 2, '0'), 0, 2);

        return $this->guardMinor((((int) $whole) * 100) + (int) $fraction);
    }

    public function parsePaynetMinor(mixed $value): ?int
    {
        $normalized = trim((string) $value);
        if ($normalized === '' || ! preg_match('/^\d+$/', $normalized)) {
            return null;
        }

        return $this->guardMinor((int) $normalized);
    }

    public function parseGlobalPayMajorToMinor(mixed $value): ?int
    {
        $normalized = trim((string) $value);
        if ($normalized === '' || ! preg_match('/^\d+$/', $normalized)) {
            return null;
        }

        return $this->guardMinor(((int) $normalized) * 100);
    }

    public function clickMajorValue(int $amountMinor): int|string
    {
        if ($amountMinor % 100 === 0) {
            return intdiv($amountMinor, 100);
        }

        return number_format($amountMinor / 100, 2, '.', '');
    }

    public function globalPayMajorValue(int $amountMinor): int
    {
        return (int) round($amountMinor / 100);
    }

    private function normalizeDecimalString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim(str_replace(',', '.', (string) $value));

        return $normalized !== '' ? $normalized : null;
    }

    private function guardMinor(int $amountMinor): ?int
    {
        if ($amountMinor <= 0 || $amountMinor > self::MAX_MINOR) {
            return null;
        }

        return $amountMinor;
    }
}
