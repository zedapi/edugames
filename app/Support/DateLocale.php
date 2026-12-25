<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

class DateLocale
{
    public static function carbon(?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return $locale === 'uz' ? 'uz_Latn' : $locale;
    }

    public static function format(DateTimeInterface $moment, string $format, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $text = CarbonImmutable::instance($moment)->locale(self::carbon($locale))->translatedFormat($format);

        return $locale === 'uz' ? mb_strtolower($text) : $text;
    }
}
