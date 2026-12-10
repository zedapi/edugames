<?php

namespace App\Filament\Widgets\Dashboard\Concerns;

use App\Support\FlagIcon;
use Locale;

trait LabelsCountries
{
    /** Null for a non-region code: `FlagIcon` falls back to `uz`, so "unknown" would fly the wrong flag. */
    public function countryFlagUrl(string $code): ?string
    {
        return preg_match('/^[A-Za-z]{2}$/', $code) === 1
            ? FlagIcon::url(code: $code)
            : null;
    }

    /**
     * The country's name in the panel locale, falling back to English and then to the code
     * itself: an unknown region must read as its code rather than as the "unknown region"
     * label every unresolved code would share.
     */
    public function countryLabel(string $code): string
    {
        if ($code === '') {
            return __('admin.country_activity.unknown');
        }

        foreach ([app()->getLocale(), 'en'] as $locale) {
            $name = Locale::getDisplayRegion('-'.$code, $locale);

            if ($name !== '' && $name !== $code && $name !== Locale::getDisplayRegion('-ZZ', $locale)) {
                return $locale === 'uz' ? str_replace(['ʻ', '‘', '’'], "'", $name) : $name;
            }
        }

        return $code;
    }
}
