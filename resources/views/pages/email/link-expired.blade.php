@extends('layouts.fullscreen-layout')

@section('content')
    <div class="relative z-1 flex min-h-dvh w-full items-center justify-center bg-white p-6 pb-[calc(1.5rem+var(--app-cookie-consent-reserve,0px)+env(safe-area-inset-bottom))] dark:bg-gray-900">
        <main class="w-full max-w-md">
            <div class="mb-5 inline-flex h-14 w-14 items-center justify-center rounded-[10px] bg-warning-50 text-warning-600 ring-1 ring-warning-100 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20">
                <x-menu.icon name="mail" class="h-7 w-7" aria-hidden="true" />
            </div>

            <h1 class="text-title-sm sm:text-title-md mb-3 font-semibold text-gray-800 dark:text-white/90">
                {{ __('notifications.email.link_expired_title') }}
            </h1>

            <p class="text-sm leading-6 text-gray-500 dark:text-gray-400">
                {{ __('notifications.email.link_expired_description') }}
            </p>

            <div class="mt-7 grid gap-3 sm:grid-cols-2">
                <a href="{{ \App\Support\Localization::path('/profile').'#email-preferences' }}"
                    class="bg-brand-500 shadow-theme-xs hover:bg-brand-600 inline-flex w-full min-h-11 items-center justify-center gap-2 rounded-lg px-4 py-3 text-sm font-medium text-white transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900">
                    <x-menu.icon name="settings" class="h-4 w-4" aria-hidden="true" />
                    {{ __('notifications.email.all_preferences') }}
                </a>

                <a href="{{ \App\Support\Localization::path('/') }}"
                    class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-3 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:border-gray-300 hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:bg-white/[0.08] dark:focus-visible:ring-offset-gray-900">
                    <x-menu.icon name="home" class="h-4 w-4" aria-hidden="true" />
                    {{ __('notifications.email.back_home') }}
                </a>
            </div>

            <p class="mt-6 text-xs leading-5 text-gray-400 dark:text-gray-500">
                {{ __('notifications.email.transactional_note') }}
            </p>
        </main>
    </div>

    @include('partials.auth.theme-toggle')
@endsection
