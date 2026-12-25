<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ in_array(app()->getLocale(), config('localization.rtl', []), true) ? 'rtl' : 'ltr' }}" class="h-full">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @include('partials.reverb-meta')
    @include('partials.asset-base-meta')

    @include('partials.seo')
    @include('partials.analytics-head')
    @include('partials.adsense-head')

    <script nonce="{{ $cspNonce }}">
        window.__EDUGAMES_SECURITY__ = {
            enabled: @json((bool) config('edugames.security.frontend_enabled', true)),
            threshold: 160,
        };
    </script>

    @if (($loadRecaptcha ?? false) && (bool) config('edugames.recaptcha.enabled', false) && filled(config('edugames.recaptcha.site_key')))
        <script nonce="{{ $cspNonce }}">
            window.__EDUGAMES_RECAPTCHA__ = {
                enabled: true,
                siteKey: @json(config('edugames.recaptcha.site_key')),
                unavailableMessage: @json(__('auth.validation.recaptcha_failed')),
            };
        </script>
        <script src="https://www.google.com/recaptcha/api.js?render={{ rawurlencode((string) config('edugames.recaptcha.site_key')) }}" async defer></script>
    @endif

    <!-- Scripts -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if (request()->routeIs('materials.*'))
        @vite('resources/js/materials/runtime.js')
    @endif
    @stack('head')

    <!-- Alpine.js -->
    {{-- <script defer src="https://unpkg.com/alpinejs@3.x.x/dist/cdn.min.js"></script> --}}

    @include('partials.theme-boot')
</head>

<body x-data="{ 'loaded': true}" x-init="$store.sidebar.init()">

    @include('partials.analytics-noscript')
    @include('partials.cookie-consent')

    {{-- preloader --}}
    <x-common.preloader/>
    {{-- preloader end --}}

    @yield('content')

    <x-common.toast-container />
    @include('partials.pwa')

</body>

@stack('scripts')

</html>
