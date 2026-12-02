@extends('layouts.app')

@section('content')
    <div class="checkout-shell">
        <section class="dashboard-surface">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="lock" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('billing.checkout_heading') }}</h1>
                            <p class="dashboard-page-subtitle">{{ __('billing.checkout_tagline') }}</p>
                        </div>
                    </div>
                </div>

                <div class="dashboard-page-actions">
                    <a href="{{ \App\Support\Localization::path('/pricing') }}" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]">
                        <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                        {{ __('billing.back_to_pricing') }}
                    </a>
                </div>
            </div>
        </section>

        @include('pages.billing.partials.checkout-panel', ['context' => 'page'])
    </div>
@endsection
