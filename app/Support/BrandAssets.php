<?php

namespace App\Support;

class BrandAssets
{
    public static function logoBlackUrl(): string
    {
        return self::resolve('edugames.branding.logo_black_url', 'logo-b.png');
    }

    public static function logoWhiteUrl(): string
    {
        return self::resolve('edugames.branding.logo_white_url', 'logo-w.png');
    }

    private static function resolve(string $configKey, string $mailAsset): string
    {
        $configured = config($configKey);

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return Localization::configuredAbsoluteUrl('/images/logo/'.$mailAsset);
    }
}
