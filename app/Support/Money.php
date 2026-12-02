<?php

namespace App\Support;

final class Money
{
    public const SCALE = 100;

    /**
     * Soum keeps its own rule — whole amounts print without decimals — while every other
     * currency always prints its cents: a dollar figure rendered as "5" is a different
     * amount to a reader than "5.00".
     */
    public static function fromMinor(int $minor, string $currency = 'UZS'): string
    {
        $decimals = strtoupper(trim($currency)) === 'UZS'
            ? ($minor % self::SCALE === 0 ? 0 : 2)
            : 2;

        return number_format($minor / self::SCALE, $decimals, '.', ' ');
    }

    public static function format(int $minor, string $currency = 'UZS'): string
    {
        return self::fromMinor($minor, $currency).' '.strtoupper(trim($currency));
    }

    /**
     * Soum keeps the word each locale uses for it; every other currency reads as its ISO
     * code, so a reader can never mistake one unit for another. This is the one decision
     * for every buyer-facing surface.
     */
    public static function currencyLabel(?string $currency, ?string $locale = null): string
    {
        $code = strtoupper(trim((string) $currency));

        return $code === '' || $code === 'UZS'
            ? (string) __('pricing.currency_label', [], $locale)
            : $code;
    }

    public static function formatLocalized(int $minor, ?string $currency = 'UZS', ?string $locale = null): string
    {
        return self::fromMinor($minor, (string) ($currency ?: 'UZS')).' '.self::currencyLabel($currency, $locale);
    }

    public static function nonBreaking(string $formatted): string
    {
        return str_replace(' ', "\u{00A0}", $formatted);
    }

    public static function major(int $minor): int|float
    {
        return $minor % self::SCALE === 0
            ? intdiv($minor, self::SCALE)
            : round($minor / self::SCALE, 2);
    }

    public static function toMinor(int|float|string|null $major): int
    {
        if ($major === null) {
            return 0;
        }

        $normalized = str_replace([' ', ','], ['', '.'], trim((string) $major));
        if ($normalized === '' || ! is_numeric($normalized)) {
            return 0;
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');
        $fraction = substr(str_pad($fraction, 2, '0'), 0, 2);

        return max(0, ((int) $whole * self::SCALE) + (int) $fraction);
    }
}
