<?php

namespace App\Support;

class FlagIcon
{
    private const LOCALE_MAP = [
        'uz' => 'uz',
        'ru' => 'ru',
        'en' => 'gb',
        'de' => 'de',
        'es' => 'es',
        'fr' => 'fr',
        'ar' => 'sa',
        'zh' => 'cn',
        'pt' => 'pt',
    ];

    private const LOCAL_BASE = 'assets/free-games/flags/flags';

    private const MINIMAL_BASE = 'assets/free-games/flags/flags-min';

    private static array $existsCache = [];

    public static function code(?string $locale = null, ?string $code = null): string
    {
        $safeCode = strtolower(trim((string) $code));
        if ($safeCode !== '') {
            return $safeCode;
        }

        $safeLocale = strtolower(trim((string) $locale));

        return self::LOCALE_MAP[$safeLocale] ?? 'uz';
    }

    public static function url(?string $locale = null, ?string $code = null): string
    {
        $flagCode = self::code($locale, $code);

        foreach ([self::MINIMAL_BASE, self::LOCAL_BASE] as $base) {
            if (self::hasLocal($base, $flagCode)) {
                return asset($base.'/'.$flagCode.'.svg');
            }
        }

        return 'https://flagcdn.com/w40/'.$flagCode.'.png';
    }

    private static function hasLocal(string $base, string $flagCode): bool
    {
        return self::$existsCache[$base.'/'.$flagCode] ??= is_file(
            public_path($base.'/'.$flagCode.'.svg')
        );
    }
}
