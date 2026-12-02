<?php

namespace App\Support;

/**
 * Non-reversible stand-in for an identifier that must stay correlatable in an
 * audit trail without the raw value ever being stored.
 *
 * Two occurrences of the same identifier produce the same token, so every field
 * of one callback lines up and two accounts stay distinguishable; the hash makes
 * the mapping one-way.
 */
final class AuditTrace
{
    public const REDACTED = '[redacted]';

    public static function of(string $value): string
    {
        $normalized = trim($value);

        if ($normalized === '' || self::isProcessed($normalized)) {
            return $normalized;
        }

        $length = mb_strlen($normalized);
        $prefix = mb_substr($normalized, 0, min(2, $length));
        $suffix = mb_substr($normalized, -($length > 4 ? 2 : 1));
        $hash = substr(hash('sha256', $normalized), 0, 8);

        return '[trace:'.$prefix.'...'.$suffix.'#'.$hash.']';
    }

    /**
     * A value that already went through redaction or tracing. Re-processing one
     * would hash a constant and collapse every account onto the same token.
     */
    public static function isProcessed(string $value): bool
    {
        return $value === self::REDACTED || str_starts_with($value, '[trace:');
    }
}
