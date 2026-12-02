<?php

namespace App\Support;

/**
 * Every listed price on this platform is gross (VAT-inclusive). VAT is extracted
 * from the charged amount for documents and is never added on top, so the charged
 * amount always equals the displayed amount.
 */
final class VatSplit
{
    /**
     * @return array{gross_minor:int, net_minor:int, vat_minor:int, rate_bp:int}
     */
    public static function extract(int $grossMinor, int $rateBp): array
    {
        $grossMinor = max(0, $grossMinor);
        $rateBp = max(0, $rateBp);

        if ($rateBp === 0 || $grossMinor === 0) {
            return [
                'gross_minor' => $grossMinor,
                'net_minor' => $grossMinor,
                'vat_minor' => 0,
                'rate_bp' => $rateBp,
            ];
        }

        $divisor = 10000 + $rateBp;
        // intdiv($divisor, 2), never $divisor / 2 — the latter is a float and intdiv() rejects it.
        $netMinor = intdiv($grossMinor * 10000 + intdiv($divisor, 2), $divisor);

        return [
            'gross_minor' => $grossMinor,
            'net_minor' => $netMinor,
            // Derived by subtraction so net + vat === gross with no rounding drift.
            'vat_minor' => $grossMinor - $netMinor,
            'rate_bp' => $rateBp,
        ];
    }
}
