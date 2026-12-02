<?php

namespace App\Support;

/**
 * A provider body is bytes, not text. Click's callbacks carry an operator-facing
 * `error_note` that has arrived cp1251-encoded, and an `array` cast throws rather than
 * writing those bytes, so every payload bound for a JSON column is scrubbed here first:
 * the audit trail may never be the reason a payment callback fails.
 *
 * The conversion is lossy and one-way, which is why {@see self::isMalformed()} exists
 * beside it — a row showing substituted characters must say that it is not what arrived.
 * Lossy on a value, never on a field: two keys that substitute to the same string keep
 * one entry each, because the row is read as the delivery.
 */
final class PayloadEncoding
{
    public const NOTICE_KEY = '_payload_encoding';

    public const NOTICE = 'invalid-utf8-sanitized';

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public static function sanitize(array $payload): array
    {
        $sanitized = [];
        $arrived = [];

        foreach (array_keys($payload) as $key) {
            if (! self::rewritesKey($key)) {
                $arrived[$key] = true;
            }
        }

        foreach ($payload as $key => $value) {
            $value = match (true) {
                is_array($value) => self::sanitize($value),
                is_string($value) => self::text($value),
                default => $value,
            };

            if (self::rewritesKey($key)) {
                $sanitized[self::freeKey($sanitized + $arrived, self::text((string) $key))] = $value;

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public static function isMalformed(array $payload): bool
    {
        foreach ($payload as $key => $value) {
            if (is_string($key) && ! mb_check_encoding($key, 'UTF-8')) {
                return true;
            }

            if (is_array($value) && self::isMalformed($value)) {
                return true;
            }

            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A key the platform states something about is the platform's: a delivery sending it
     * keeps its value under a free name, so the flag can be neither forged nor clobbered.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public static function reserve(array $payload, string $key): array
    {
        if (! array_key_exists($key, $payload)) {
            return $payload;
        }

        $value = $payload[$key];
        unset($payload[$key]);
        $payload[self::freeKey($payload + [$key => true], $key)] = $value;

        return $payload;
    }

    public static function text(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8')
            ? $value
            : mb_convert_encoding($value, 'UTF-8', 'UTF-8');
    }

    private static function rewritesKey(mixed $key): bool
    {
        return is_string($key) && ! mb_check_encoding($key, 'UTF-8');
    }

    /**
     * @param  array<array-key, mixed>  $taken
     */
    private static function freeKey(array $taken, string $key): string
    {
        $candidate = $key;
        $suffix = 1;

        while (array_key_exists($candidate, $taken)) {
            $candidate = $key.'#'.++$suffix;
        }

        return $candidate;
    }
}
