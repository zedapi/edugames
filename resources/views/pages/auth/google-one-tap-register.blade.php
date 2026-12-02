@extends('layouts.fullscreen-layout')

@section('content')
    <div class="relative z-1 bg-white p-6 pb-[calc(1.5rem+var(--app-bottom-nav-height,0px)+var(--app-cookie-consent-reserve,0px)+env(safe-area-inset-bottom))] sm:px-0 sm:pt-0 dark:bg-gray-900">
        <div class="relative flex min-h-dvh w-full flex-col justify-center sm:p-0 lg:flex-row dark:bg-gray-900">
            <div class="flex w-full flex-1 flex-col lg:w-1/2">
                <x-auth.header class="max-w-md" />
                <div class="mx-auto flex w-full max-w-md flex-1 flex-col justify-center py-3">
                    <div>
                        <div class="mb-3 sm:mb-5">
                            <h1 class="text-title-sm sm:text-title-md mb-2 font-semibold text-gray-800 dark:text-white/90">
                                {{ __('auth.one_tap_register_title') }}
                            </h1>
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                {{ __('auth.one_tap_register_intro', ['email' => $googleEmail]) }}
                            </p>
                        </div>

                        @include('partials.form-feedback')

                        <form method="post" action="{{ \App\Support\Localization::path('/register/google-one-tap') }}">
                            @csrf
                            <input type="hidden" name="claim" value="{{ $claimId }}">
                            <p id="one-tap-legal-consent" class="mb-4 text-xs leading-5 text-gray-500 dark:text-gray-400">
                                @include('partials.auth.legal-consent-text', ['textKey' => 'auth.legal_consent'])
                            </p>
                            <button type="submit" aria-describedby="one-tap-legal-consent"
                                class="flex min-h-11 w-full items-center justify-center gap-2 rounded-[10px] bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900">
                                {{ __('auth.one_tap_register_submit') }}
                            </button>
                        </form>

                        <div class="mt-4">
                            <x-auth.back-link :href="\App\Support\Localization::path('/register')" :label="__('auth.back_to_signup')" />
                        </div>
                    </div>
                </div>
            </div>
            @include('partials.auth.theme-toggle')
        </div>
    </div>
@endsection
