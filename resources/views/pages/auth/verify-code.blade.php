@extends('layouts.fullscreen-layout', ['loadRecaptcha' => true])

@section('content')
    <div class="relative z-1 bg-white p-6 pb-[calc(1.5rem+var(--app-bottom-nav-height,0px)+var(--app-cookie-consent-reserve,0px)+env(safe-area-inset-bottom))] sm:px-0 sm:pt-0 dark:bg-gray-900">
        <div class="relative flex min-h-dvh w-full flex-col justify-center sm:p-0 lg:flex-row dark:bg-gray-900">
            <div class="flex w-full flex-1 flex-col lg:w-1/2">
                <x-auth.header class="max-w-md" />

                <div class="mx-auto flex w-full max-w-md flex-1 flex-col justify-center py-3">
                    <div>
                        <div class="mb-3 sm:mb-5">
                            <h1 class="text-title-sm sm:text-title-md mb-2 font-semibold text-gray-800 dark:text-white/90">
                                {{ __('auth.verify_code') }}
                            </h1>
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                {{ __('auth.verify_code_subtitle') }}
                            </p>
                        </div>

                        @include('partials.form-feedback')

                        <form method="post" action="{{ \App\Support\Localization::path('/forgot-password/verify') }}" data-recaptcha-action="{{ config('edugames.recaptcha.actions.password_verify', 'auth_password_verify') }}">
                            @csrf
                            @include('partials.auth.recaptcha-field')

                            <div class="space-y-4">
                                <div>
                                    <label for="code" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
                                        {{ __('auth.code') }}<span class="text-error-500">*</span>
                                    </label>
                                    <input type="text" id="code" name="code" required minlength="6" maxlength="6" pattern="\d{6}" inputmode="numeric" placeholder="" autocomplete="one-time-code"
                                        @error('code') aria-invalid="true" aria-describedby="code-error" @enderror
                                        class="dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 dark:focus:border-brand-800 h-12 w-full rounded-lg border border-gray-300 bg-transparent px-4 py-2.5 text-center text-lg font-semibold tracking-[0.35em] text-gray-800 placeholder:text-gray-400 focus:ring-3 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30" />
                                    @error('code')
                                        <p id="code-error" class="mt-1.5 text-xs text-error-600 dark:text-error-400">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    <button type="submit"
                                        class="bg-brand-500 shadow-theme-xs hover:bg-brand-600 flex w-full items-center justify-center rounded-lg px-4 py-3 text-sm font-medium text-white transition">
                                        {{ __('auth.verify') }}
                                    </button>
                                </div>
                            </div>
                        </form>

                        <div class="mt-5 flex flex-wrap items-center justify-center gap-4 text-sm sm:justify-start">
                            @include('partials.auth.resend-button', [
                                'resendAction' => $resendUrl ?? \App\Support\Localization::path('/forgot-password/resend'),
                                'resendAvailableAt' => $resendAvailableAt ?? 0,
                                'recaptchaAction' => config('edugames.recaptcha.actions.password_request', 'auth_password_request'),
                            ])
                        </div>

                        <div class="mt-2">
                            <x-auth.back-link :href="\App\Support\Localization::path('/forgot-password')" :label="__('auth.back')" />
                        </div>

                        @include('partials.auth.code-help')
                    </div>
                </div>
            </div>

            <div class="bg-brand-950 relative hidden w-full items-center self-stretch lg:grid lg:w-1/2 dark:bg-white/5">
                <div class="z-1 flex items-center justify-center">
                    <x-common.common-grid-shape/>
                    <div class="flex max-w-xs flex-col items-center">
                        <a href="{{ \App\Support\Localization::path('/') }}" class="mb-4 block">
                            <img src="{{ asset('images/logo/logo-w.svg') }}" alt="EduGames.uz" />
                        </a>
                        <p class="text-center text-gray-400 dark:text-white/60">
                            {{ __('auth.six_digit_code') }}
                        </p>
                    </div>
                </div>
            </div>

            @include('partials.auth.theme-toggle')
        </div>
    </div>
@endsection
