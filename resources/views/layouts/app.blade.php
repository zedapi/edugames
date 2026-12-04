<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ in_array(app()->getLocale(), config('localization.rtl', []), true) ? 'rtl' : 'ltr' }}" class="h-full">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @include('partials.reverb-meta')
    @include('partials.asset-base-meta')
    <meta name="color-scheme" content="light dark">

    @include('partials.seo')
    @include('partials.analytics-head')
    @include('partials.adsense-head')

    <script nonce="{{ $cspNonce }}">
        window.__EDUGAMES_SECURITY__ = {
            enabled: @json((bool) config('edugames.security.frontend_enabled', true)),
            threshold: 160,
        };
    </script>

    <!-- Scripts -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if (request()->routeIs('materials.*'))
        @vite('resources/js/materials/runtime.js')
    @elseif (request()->routeIs('checkout.*') || (request()->routeIs('pricing.index') && auth()->check()))
        {{-- Checkout layout styles (.checkout-*, .material-switch) live in materials.css,
             and the pricing page carries the same panel inside its checkout modal. --}}
        @vite('resources/css/materials.css')
    @elseif (request()->routeIs('library.*'))
        @vite('resources/css/library.css')
    @endif
    @stack('head')

    <!-- Alpine.js -->
    {{-- <script defer src="https://unpkg.com/alpinejs@3.x.x/dist/cdn.min.js"></script> --}}

    @include('partials.theme-boot')
</head>

<body
    x-data="{ 'loaded': true}"
    x-init="$store.sidebar.init(); window.__syncAppChromeMetrics?.();">

    <a href="#main-content"
        class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[100200] focus:inline-flex focus:items-center focus:rounded-lg focus:bg-brand-500 focus:px-4 focus:py-2.5 focus:text-sm focus:font-medium focus:text-white focus:shadow-theme-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70">
        {{ __('navigation.skip_to_content') }}
    </a>

    @include('partials.analytics-noscript')
    @include('partials.cookie-consent')

    {{-- preloader --}}
    <x-common.preloader/>
    {{-- preloader end --}}

    <div class="app-shell min-h-screen" data-app-shell>
        @include('layouts.backdrop')
        @include('layouts.sidebar')

        <div
            class="app-shell-main transition-[margin-inline-start] duration-300 ease-in-out"
            :inert="$store.sidebar.isMobileOpen && !$store.sidebar.isDesktop"
            :style="{ '--app-sidebar-current-width': $store.sidebar.currentWidth() }">
            <!-- app header start -->
            @include('layouts.app-header')
            <!-- app header end -->
            <div id="main-content" tabindex="-1" class="app-shell-content">
                @include('layouts.partials.impersonation-banner')
                @include('layouts.partials.placeholder-email-banner')
                @yield('content')
            </div>
        </div>

        @include('layouts.mobile-bottom-nav')

    </div>

    @include('partials.premium-offer-modal')
    <x-common.keyboard-shortcuts />
    <x-common.toast-container />
    @include('partials.pwa')

</body>

@stack('scripts')

</html>
