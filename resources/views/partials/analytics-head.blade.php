@php
    $analyticsEnabled = (bool) config('edugames.analytics.enabled', false);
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
            webvisor: @json((bool) config('edugames.analytics.yandex.webvisor', true)),
            clickmap: @json((bool) config('edugames.analytics.yandex.clickmap', true)),
        },
        goals: @json(\App\Support\AnalyticsGoals::pull(), \App\Support\Json::SCRIPT),
    };
</script>
