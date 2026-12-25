@php
    // A single-use credential in the URL would travel to both properties: Metrika is handed
    // `location.href` and gtag sends the same URL as `page_location`.
    $urlCarriesCredential = \App\Support\CredentialPages::requestCarriesCredential();
    $analyticsEnabled = ! $urlCarriesCredential && (bool) config('edugames.analytics.enabled', false);
    $googleMeasurementId = (string) config('edugames.analytics.google_measurement_id', '');
    $yandexMetrikaId = (string) config('edugames.analytics.yandex_metrika_id', '');

    if (! preg_match('/^G-[A-Z0-9]+$/', $googleMeasurementId)) {
        $googleMeasurementId = '';
    }

    if (! ctype_digit($yandexMetrikaId)) {
        $yandexMetrikaId = '';
    }
@endphp

<script nonce="{{ $cspNonce }}">
    window.__EDUGAMES_ANALYTICS_CONFIG__ = {
        enabled: @json($analyticsEnabled),
        googleMeasurementId: @json($googleMeasurementId),
        yandexMetrikaId: @json($yandexMetrikaId),
        yandex: {
            webvisor: @json((bool) config('edugames.analytics.yandex.webvisor', false)),
            clickmap: @json((bool) config('edugames.analytics.yandex.clickmap', true)),
        },
        goals: @json($urlCarriesCredential ? [] : \App\Support\AnalyticsGoals::pull(), \App\Support\Json::SCRIPT),
    };
</script>
