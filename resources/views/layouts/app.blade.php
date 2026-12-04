@php
    // An allowlist and not a blocklist: a route added later must not inherit this modal, and
    // three games bind keydown on document or window, so an overlay reaching one of them
    // would let the game play on underneath.
    $premiumOfferRoutes = ['dashboard', 'profile', 'games.index', 'materials.index', 'library.index'];
    // The dashboard country prompt renders on the same page and lives inside the shell this
    // modal marks inert, so only one of them can be alive. This one is ranked above it and the
    // prompt goes live the moment this closes and the seal lifts. The exception is a prompt the
    // dashboard declares required: that one may not be deferred, so the offer stands down and is
    // granted on a later visit. Closing the prompt is client-side only, so a gate on its mere
    // presence would hide the offer for good from everyone who never saves a country.
    $premiumOfferBlockedByDialog = (bool) data_get($dashboardCountryPrompt ?? null, 'required', false);
    $premiumOfferAllowed = auth()->check()
        && ! $premiumOfferBlockedByDialog
        && in_array((string) request()->route()?->getName(), $premiumOfferRoutes, true);

    // The offer is an addition to every page it appears on, never the page itself: one failure
    // inside the programme must not take the dashboard, the profile, the games hub, the
    // materials index and the library down with it.
    try {
        $offerService = app(\App\Services\Billing\PremiumOfferService::class);
        $premiumOffer = $premiumOfferAllowed ? $offerService->offerFor(auth()->user()) : null;
        $premiumAmounts = $premiumOffer === null ? null : $offerService->displayAmounts(auth()->user(), $premiumOffer);

        if ($premiumOffer && $premiumAmounts) {
            $offerService->markShown($premiumOffer);
        }
    } catch (\Throwable $premiumOfferFailure) {
        // Never getMessage(): a QueryException interpolates its bindings, one of which is the code.
        \Illuminate\Support\Facades\Log::error(
            'offer.render_failed',
            \App\Support\SafeExternalFailure::context($premiumOfferFailure),
        );

        $premiumOffer = null;
        $premiumAmounts = null;
    }
@endphp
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
    @if ($premiumOffer && $premiumAmounts && ! request()->routeIs('checkout.*') && ! request()->routeIs('pricing.index'))
        {{-- The offer's payment dialog is the same panel, so it needs the same stylesheet on
             every page the offer may appear on. --}}
        @vite('resources/css/materials.css')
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
