<?php

namespace App\Filament\Widgets\Dashboard\Concerns;

use Locale;

trait LabelsCountries
{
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
