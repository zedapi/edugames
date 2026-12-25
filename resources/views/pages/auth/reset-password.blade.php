@extends('layouts.fullscreen-layout', ['loadRecaptcha' => true])

@section('content')
    <div class="relative z-1 bg-white p-6 sm:p-0 dark:bg-gray-900">
        <div class="relative flex min-h-dvh w-full flex-col justify-center sm:p-0 lg:flex-row dark:bg-gray-900">
            <div class="flex w-full flex-1 flex-col lg:w-1/2">
                <x-auth.header class="max-w-md" />

                <div class="mx-auto flex w-full max-w-md flex-1 flex-col justify-center py-3">
                    <div>
                        <div class="mb-3 sm:mb-5">
                            <h1 class="text-title-sm sm:text-title-md mb-2 font-semibold text-gray-800 dark:text-white/90">
                                {{ __('auth.reset_password') }}
                            </h1>
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                {{ __('auth.reset_password_subtitle') }}
                            </p>
                        </div>

                        @include('partials.form-feedback')

                        <form method="post" action="{{ \App\Support\Localization::path('/forgot-password/reset') }}" data-recaptcha-action="{{ config('edugames.recaptcha.actions.password_reset', 'auth_password_reset') }}">
                            @csrf
                            @include('partials.auth.recaptcha-field')

                            @if (filled($resetToken ?? null) && filled($resetEmail ?? null))
                                <input type="hidden" name="token" value="{{ $resetToken }}" />
                                <input type="hidden" name="email" value="{{ $resetEmail }}" />
                            @endif

                            <div class="space-y-4">
                                <div>
                                    <label for="password" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
                                        {{ __('auth.new_password') }}<span class="text-error-500">*</span>
                                    </label>
                                    <div x-data="{ showPassword: false }" class="relative">
                                        <input :type="showPassword ? 'text' : 'password'" id="password" name="password" required minlength="8" autocomplete="new-password"
                                            placeholder="{{ __('auth.enter_password') }}"
                                            @error('password') aria-invalid="true" aria-describedby="password-error" @enderror
                                            class="dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 dark:focus:border-brand-800 h-11 w-full rounded-lg border border-gray-300 bg-transparent py-2.5 pr-11 pl-4 text-sm text-gray-800 placeholder:text-gray-400 focus:ring-3 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30" />
                                        @include('partials.auth.password-toggle')
                                    </div>
                                    @error('password')
                                        <p id="password-error" class="mt-1.5 text-xs text-error-600 dark:text-error-400">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    <label for="password2" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
                                        {{ __('auth.confirm_password') }}<span class="text-error-500">*</span>
                                    </label>
                                    <div x-data="{ showPassword: false }" class="relative">
                                        <input :type="showPassword ? 'text' : 'password'" id="password2" name="password2" required minlength="8" autocomplete="new-password"
                                            placeholder="{{ __('auth.enter_confirm_password') }}"
                                            @error('password2') aria-invalid="true" aria-describedby="password2-error" @enderror
                                            class="dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 dark:focus:border-brand-800 h-11 w-full rounded-lg border border-gray-300 bg-transparent py-2.5 pr-11 pl-4 text-sm text-gray-800 placeholder:text-gray-400 focus:ring-3 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30" />
                                        @include('partials.auth.password-toggle')
                                    </div>
                                    @error('password2')
                                        <p id="password2-error" class="mt-1.5 text-xs text-error-600 dark:text-error-400">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    <button type="submit"
                                        class="bg-brand-500 shadow-theme-xs hover:bg-brand-600 flex w-full items-center justify-center rounded-lg px-4 py-3 text-sm font-medium text-white transition">
                                        {{ __('auth.update_password') }}
                                    </button>
                                </div>
                            </div>
                        </form>

                        <div class="mt-5">
                            <x-auth.back-link :href="$backUrl ?? \App\Support\Localization::path('/forgot-password/verify')" :label="__('auth.back')" />
                        </div>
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
                            {{ __('auth.choose_secure_password') }}
                        </p>
                    </div>
                </div>
            </div>

            @include('partials.auth.theme-toggle')
        </div>
    </div>
@endsection
