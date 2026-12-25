@extends('layouts.fullscreen-layout', ['loadRecaptcha' => true])

@section('content')
    <div class="relative z-1 min-h-dvh bg-gray-50 p-3 dark:bg-gray-950 sm:p-4 lg:p-0">
        <div class="grid min-h-[calc(100dvh-2rem)] w-full overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-sm dark:border-gray-800 dark:bg-gray-900 sm:min-h-[calc(100dvh-3rem)] lg:h-dvh lg:min-h-0 lg:grid-cols-[minmax(0,1fr)_minmax(0,0.92fr)] lg:rounded-none lg:border-0 lg:shadow-none">
            <div class="flex w-full min-w-0 flex-col lg:h-dvh lg:overflow-y-auto">
                <x-auth.header class="max-w-[560px] px-4 sm:px-0" />

                <div class="mx-auto flex w-full max-w-[560px] flex-1 flex-col justify-center px-4 pt-2 pb-4 sm:px-0 sm:pb-5 lg:pt-2">
                    <div class="rounded-[10px] border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                        <div class="mb-3">
                            <h1 class="mb-1.5 text-3xl font-bold tracking-tight text-gray-900 dark:text-white sm:text-title-md">
                                {{ __('auth.sign_up') }}
                            </h1>
                            <p class="text-sm leading-6 text-gray-500 dark:text-gray-400">
                                {{ __('auth.sign_up_subtitle') }}
                            </p>
                        </div>

                        @include('partials.form-feedback')

                        @php
                            $signupServerErrors = collect(['name', 'username', 'email', 'password', 'password2'])
                                ->mapWithKeys(fn (string $field) => [$field => $errors->first($field)])
                                ->filter()
                                ->all();
                        @endphp

                        <p id="signup-legal-consent" class="mb-4 text-xs leading-5 text-gray-500 dark:text-gray-400">
                            @include('partials.auth.legal-consent-text', ['textKey' => 'auth.legal_consent'])
                        </p>

                        @include('partials.auth.google-one-tap', ['context' => 'signup'])

                        <form method="post" action="{{ \App\Support\Localization::path('/register') }}"
                            data-recaptcha-action="{{ config('edugames.recaptcha.actions.register', 'auth_register') }}"
                            x-data="signupForm(@js(__('auth.validation')), {
                                submitLabel: @js(__('auth.sign_up')),
                                submittingLabel: @js(__('auth.creating_account')),
                                emailDomains: @js(\App\Support\EmailTypoSuggester::DOMAINS),
                                singleTldDomains: @js(\App\Support\EmailTypoSuggester::SINGLE_TLD_LABELS),
                                realEmailLabels: @js(\App\Support\EmailTypoSuggester::REAL_LABELS),
                            })"
                            x-init="Object.assign(errors, @js($signupServerErrors))"
                            @submit="validate" novalidate>
                            @csrf
                            @include('partials.auth.recaptcha-field')

                            <button
                                type="button"
                                data-google-redirect
                                data-google-redirect-url="{{ route('auth.google.redirect', ['action' => 'register']) }}"
                                aria-describedby="signup-legal-consent"
                                class="inline-flex min-h-11 w-full items-center justify-center gap-3 rounded-[10px] border border-gray-200 bg-white px-5 py-2.5 text-sm font-semibold text-gray-800 shadow-theme-xs transition hover:border-gray-300 hover:bg-gray-50 focus:outline-none focus:ring-4 focus:ring-brand-500/12 dark:border-gray-700 dark:bg-white/[0.04] dark:text-white/90 dark:hover:bg-white/[0.08]"
                                aria-label="{{ __('auth.sign_up_with_google') }}"
                            >
                                @include('partials.auth.google-mark')
                                <span>{{ __('auth.sign_up_with_google') }}</span>
                            </button>

                            <div class="relative py-2.5">
                                <div class="absolute inset-0 flex items-center">
                                    <div class="w-full border-t border-gray-200 dark:border-gray-800"></div>
                                </div>
                                <div class="relative flex justify-center text-sm">
                                    <span class="bg-white p-2 text-gray-400 sm:px-5 sm:py-2 dark:bg-gray-900">{{ __('auth.or') }}</span>
                                </div>
                            </div>

                            <div class="space-y-3">
                                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <div class="sm:col-span-1">
                                        <label for="name" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
                                            {{ __('auth.name') }}<span class="text-error-500">*</span>
                                        </label>
                                        <input type="text" id="name" name="name" value="{{ old('name') }}" required placeholder="{{ __('auth.enter_name') }}"
                                            x-model="form.name"
                                            @input="onNameInput" @blur="onNameInput"
                                            :aria-invalid="errors.name ? 'true' : null"
                                            :aria-describedby="errors.name ? 'name-error' : null"
                                            :class="errors.name ? 'border-error-300 dark:border-error-600' : 'border-gray-300 dark:border-gray-700'"
                                            class="dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 dark:focus:border-brand-800 h-11 w-full rounded-[10px] border bg-transparent px-4 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:ring-3 focus:outline-hidden dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30" />
                                        <p id="name-error" x-show="errors.name" x-text="errors.name" class="mt-1.5 text-xs text-error-600 dark:text-error-400"></p>
                                    </div>
                                    <div class="sm:col-span-1">
                                        <label for="username" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
                                            {{ __('auth.username') }}<span class="text-error-500">*</span>
                                        </label>
                                        <input type="text" id="username" name="username" value="{{ old('username') }}" required autocomplete="username" autocapitalize="off" spellcheck="false" data-lowercase placeholder="{{ __('auth.enter_username') }}"
                                            x-model="form.username"
                                            @input="onUsernameInput" @blur="onUsernameInput"
                                            :aria-invalid="errors.username ? 'true' : null"
                                            :aria-describedby="errors.username ? 'username-error' : null"
                                            :class="errors.username ? 'border-error-300 dark:border-error-600' : 'border-gray-300 dark:border-gray-700'"
                                            class="dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 dark:focus:border-brand-800 h-11 w-full rounded-[10px] border bg-transparent px-4 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:ring-3 focus:outline-hidden dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30" />
                                        <p id="username-error" x-show="errors.username" x-text="errors.username" class="mt-1.5 text-xs text-error-600 dark:text-error-400"></p>
                                    </div>
                                </div>

                                <div>
                                    <label for="email" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
                                        {{ __('auth.email') }}<span class="text-error-500">*</span>
                                    </label>
                                    <input type="email" id="email" name="email" value="{{ old('email') }}" required autocomplete="email" placeholder="{{ __('auth.enter_email') }}"
                                        x-model="form.email"
                                        @input="onEmailInput" @blur="onEmailInput"
                                        :aria-invalid="errors.email ? 'true' : null"
                                        :aria-describedby="errors.email ? 'email-error' : null"
                                        :class="errors.email ? 'border-error-300 dark:border-error-600' : 'border-gray-300 dark:border-gray-700'"
                                        class="dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 dark:focus:border-brand-800 h-11 w-full rounded-[10px] border bg-transparent px-4 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:ring-3 focus:outline-hidden dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30" />
                                    <p id="email-error" x-show="errors.email" x-text="errors.email" class="mt-1.5 text-xs text-error-600 dark:text-error-400"></p>
                                    <a href="{{ \App\Support\Localization::path('/login') }}" x-show="errors.email === @js(__('auth.validation.email_registered'))" x-cloak class="mt-1 inline-flex min-h-11 items-center text-xs font-semibold text-brand-600 underline underline-offset-2 hover:text-brand-700 dark:text-brand-400">{{ __('auth.email_registered_sign_in') }}</a>
                                    <input type="hidden" name="email_suggestion_shown" :value="suggestionShownFor">
                                    <p x-show="emailSuggestion" x-cloak class="mt-1.5 text-xs text-gray-600 dark:text-gray-400">
                                        {{ __('auth.email_suggestion_prompt') }}
                                        <button type="button" @click="applyEmailSuggestion" x-text="emailSuggestion" class="min-h-11 font-semibold text-brand-600 underline underline-offset-2 hover:text-brand-700 dark:text-brand-400"></button>
                                    </p>
                                </div>

                                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <div>
                                        <label for="password" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
                                            {{ __('auth.password') }}<span class="text-error-500">*</span>
                                        </label>
                                        <div class="relative">
                                            <input :type="showPassword ? 'text' : 'password'" id="password" name="password" required autocomplete="new-password" placeholder="{{ __('auth.enter_password') }}"
                                                x-model="form.password"
                                                @input="onPasswordInput" @blur="onPasswordInput"
                                                :aria-invalid="errors.password ? 'true' : null"
                                                :aria-describedby="errors.password ? 'password-error' : null"
                                                :class="errors.password ? 'border-error-300 dark:border-error-600' : 'border-gray-300 dark:border-gray-700'"
                                                class="dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 dark:focus:border-brand-800 h-11 w-full rounded-[10px] border bg-transparent py-2.5 pr-11 pl-4 text-sm text-gray-800 placeholder:text-gray-400 focus:ring-3 focus:outline-hidden dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30" />
                                            @include('partials.auth.password-toggle')
                                        </div>
                                        <p id="password-error" x-show="errors.password" x-text="errors.password" class="mt-1.5 text-xs text-error-600 dark:text-error-400"></p>
                                    </div>
                                    <div>
                                        <label for="password2" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
                                            {{ __('auth.confirm_password') }}<span class="text-error-500">*</span>
                                        </label>
                                        <div class="relative">
                                            <input :type="showPassword2 ? 'text' : 'password'" id="password2" name="password2" required autocomplete="new-password" placeholder="{{ __('auth.enter_confirm_password') }}"
                                                x-model="form.password2"
                                                @input="onPassword2Input" @blur="onPassword2Input"
                                                :aria-invalid="errors.password2 ? 'true' : null"
                                                :aria-describedby="errors.password2 ? 'password2-error' : null"
                                                :class="errors.password2 ? 'border-error-300 dark:border-error-600' : 'border-gray-300 dark:border-gray-700'"
                                                class="dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 dark:focus:border-brand-800 h-11 w-full rounded-[10px] border bg-transparent py-2.5 pr-11 pl-4 text-sm text-gray-800 placeholder:text-gray-400 focus:ring-3 focus:outline-hidden dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30" />
                                            @include('partials.auth.password-toggle', ['field' => 'showPassword2'])
                                        </div>
                                        <p id="password2-error" x-show="errors.password2" x-text="errors.password2" class="mt-1.5 text-xs text-error-600 dark:text-error-400"></p>
                                    </div>
                                </div>

                                <div>
                                    <button type="submit"
                                        :disabled="!canSubmit()"
                                        :aria-disabled="(!canSubmit()).toString()"
                                        aria-describedby="signup-legal-consent"
                                        class="flex min-h-11 w-full items-center justify-center gap-2 rounded-[10px] bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60 disabled:hover:bg-brand-500">
                                        <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                                        <span x-text="submitting ? submittingLabel : submitLabel">{{ __('auth.sign_up') }}</span>
                                    </button>
                                </div>
                            </div>
                        </form>

                        <div class="mt-4">
                            <p class="text-center text-sm font-normal text-gray-700 sm:text-start dark:text-gray-400">
                                {{ __('auth.have_account') }}
                                <a href="{{ \App\Support\Localization::path('/login') }}" class="text-brand-500 hover:text-brand-600 dark:text-brand-400">{{ __('auth.sign_in') }}</a>
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            @include('partials.auth.side-panel')

            @include('partials.auth.theme-toggle')
        </div>
    </div>
@endsection
