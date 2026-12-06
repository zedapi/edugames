<?php

namespace App\Support;

class LibrarySupport
{
    /**
     * The flag is resolved before the readiness read, never after: a gate that ships
     * disabled must cost nothing per request, and `DatabaseReadiness` caches forever.
     */
    public static function isEnabled(): bool
    {
        return ! self::isFrozen()
            && (bool) config('edugames.library.enabled', false)
            && self::isReady();
    }

    public static function isFrozen(): bool
    {
        return (bool) config('edugames.library.frozen', true);
    }

    public static function paidAccessEnabled(): bool
    {
        return (bool) config('edugames.library.paid_access_enabled', false);
    }

    /**
     * The ceiling the admin form may advertise. The library config key tracks the CDN's
     * document cap, which is far above what a single HTTP request to this application
     * accepts: `public/.user.ini` caps an upload at 10M and `deploy/nginx/limits.conf`
     * the body at 16m, so a bigger file dies as a 413 with no form error. Bulk ingest
     * goes through `library:import-books` / `library:import-book-dirs`, which talk to the
     * CDN directly and are not bounded by this.
     */
    public static function panelPdfMaxKb(): int
    {
        return self::boundedPdfMaxKb(
            (int) config('edugames.library.pdf_max_kb', 51200),
            self::iniBytes((string) ini_get('upload_max_filesize')),
            self::iniBytes((string) ini_get('post_max_size')),
        );
    }

    /**
     * Pure so a test can state both rails instead of inheriting the runner's php.ini:
     * `upload_max_filesize` is PHP_INI_PERDIR and cannot be moved at runtime.
     */
    public static function boundedPdfMaxKb(int $ceilingKb, int ...$limitBytes): int
    {
        $ceilingKb = max(1, $ceilingKb);
        $limits = array_filter($limitBytes, static fn (int $bytes): bool => $bytes > 0);

        if ($limits === []) {
            return $ceilingKb;
        }

        return max(1, min($ceilingKb, intdiv(min($limits), 1024)));
    }

    private static function iniBytes(string $value): int
    {
        if (! preg_match('/^\s*(\d+(?:\.\d+)?)\s*([KMGTP]?)(?:B)?\s*$/i', trim($value), $matches)) {
            return (int) trim($value);
        }

        $multipliers = ['' => 1, 'K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3, 'T' => 1024 ** 4, 'P' => 1024 ** 5];

        return (int) round((float) $matches[1] * ($multipliers[strtoupper($matches[2])] ?? 1));
    }

    public static function isReady(): bool
    {
        return DatabaseReadiness::tables([
            'library_books',
            'library_book_grades',
            'library_book_events',
            'library_book_saves',
            'library_reading_progress',
        ], 'library');
    }
}
