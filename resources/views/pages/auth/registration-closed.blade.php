@extends('layouts.fullscreen-layout')

@section('content')
    <div class="relative z-1 bg-white p-6 sm:p-0 dark:bg-gray-900">
        <div class="relative flex min-h-dvh w-full flex-col justify-center sm:p-0 lg:flex-row dark:bg-gray-900">
            <div class="flex w-full flex-1 flex-col lg:w-1/2">
                <x-auth.header class="max-w-md" />

                <main class="mx-auto flex w-full max-w-md flex-1 flex-col justify-center py-8">
                    @include('partials.form-feedback')

                    <div class="mb-5 inline-flex h-14 w-14 items-center justify-center rounded-[10px] bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                        <x-menu.icon name="lock" class="h-7 w-7" aria-hidden="true" />
                    </div>

                    <h1 class="text-title-sm sm:text-title-md mb-3 font-semibold text-gray-800 dark:text-white/90">
                        {{ __('auth.registration_closed_title') }}
                    </h1>

                    <p class="text-sm leading-6 text-gray-500 dark:text-gray-400">
                        {{ __('auth.registration_closed_description') }}
                    </p>

                    <div class="mt-7 grid gap-3 sm:grid-cols-2">
                        <a href="{{ \App\Support\Localization::path('/login') }}"
                            class="bg-brand-500 shadow-theme-xs hover:bg-brand-600 inline-flex min-h-11 items-center justify-center gap-2 rounded-lg px-4 py-3 text-sm font-medium text-white transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900">
                            <x-menu.icon name="lock" class="h-4 w-4" aria-hidden="true" />
                            {{ __('auth.registration_closed_sign_in_action') }}
                        </a>
                        <a href="{{ \App\Support\Localization::path('/') }}"
                            class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-3 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:border-gray-300 hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:bg-white/[0.08] dark:focus-visible:ring-offset-gray-900">
                            <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                            {{ __('auth.registration_closed_home_action') }}
                        </a>
                    </div>
                </main>
            </div>

            <div class="bg-brand-950 relative hidden w-full select-none items-center self-stretch lg:grid lg:w-1/2 dark:bg-white/5">
                <div class="z-1 flex items-center justify-center">
                    <x-common.common-grid-shape />
                    <div class="flex max-w-xs flex-col items-center">
                        <a href="{{ \App\Support\Localization::path('/') }}" class="mb-4 block">
                            <img src="{{ asset('images/logo/logo-w.svg') }}" alt="EduGames.uz" draggable="false" />
                        </a>
                        <p class="text-center text-gray-400 dark:text-white/60">
                            {{ __('auth.promo') }}
                        </p>
                    </div>
                </div>
            </div>

            @include('partials.auth.theme-toggle')
        </div>
    </div>
@endsection
