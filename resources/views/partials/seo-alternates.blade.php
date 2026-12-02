@php
    $seoAlternatesCanonical = \App\Support\Localization::configuredAbsoluteUrl((string) (\App\Support\Localization::contentSetCanonicalUrl() ?? url()->current()));
    $seoAlternatesLinks = [];
    foreach (array_keys(config('localization.enabled', [])) as $alternateLocale) {
        $alternateUrl = \App\Support\Localization::alternateUrlFor((string) $alternateLocale);

        if ($alternateUrl !== null) {
            $seoAlternatesLinks[$alternateLocale] = \App\Support\Localization::configuredAbsoluteUrl($alternateUrl);
        }
    }
@endphp
<link rel="canonical" href="{{ $seoAlternatesCanonical }}">
@foreach ($seoAlternatesLinks as $alternateLocale => $alternateHref)
    <link rel="alternate" hreflang="{{ $alternateLocale }}" href="{{ $alternateHref }}">
@endforeach
<link rel="alternate" hreflang="x-default" href="{{ $seoAlternatesLinks[\App\Support\Localization::siteDefaultLocale()] ?? $seoAlternatesCanonical }}">
