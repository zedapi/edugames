<?php

namespace App\Support;

class DateLocale
{
    public static function carbon(?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return $locale === 'uz' ? 'uz_Latn' : $locale;
    }
}
