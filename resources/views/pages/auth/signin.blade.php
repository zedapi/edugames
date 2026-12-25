@extends('layouts.fullscreen-layout', ['loadRecaptcha' => true])

@section('content')
    @php($registrationEnabled = app(\App\Services\Auth\RegistrationAvailability::class)->enabled())

    <div class="relative z-1 min-h-dvh bg-gray-50 p-3 dark:bg-gray-950 sm:p-4 lg:p-0">
        <div class="relative grid min-h-[calc(100dvh-2rem)] w-full overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-sm dark:border-gray-800 dark:bg-gray-900 sm:min-h-[calc(100dvh-3rem)] lg:h-dvh lg:min-h-0 lg:grid-cols-[minmax(0,1fr)_minmax(0,0.92fr)] lg:rounded-none lg:border-0 lg:shadow-none">
            <div class="flex w-full min-w-0 flex-col lg:h-dvh lg:overflow-y-auto">
                <x-auth.header class="max-w-[500px] px-4 sm:px-0" />

                <div class="mx-auto flex w-full max-w-[500px] flex-1 flex-col justify-center px-4 pt-2 pb-4 sm:px-0 sm:pb-5 lg:pt-2">
                    <div class="rounded-[10px] border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                        <div class="mb-3">
                            <h1 class="mb-2 text-3xl font-bold tracking-tight text-gray-900 dark:text-white sm:text-title-md">
                                {{ __('auth.sign_in') }}
                            </h1>
                            <p class="text-sm leading-6 text-gray-500 dark:text-gray-400">
                                {{ __('auth.sign_in_subtitle') }}
                            </p>
                        </div>

                        @php($identityRefusal = session('google_one_tap_paused') ? ['message' => (string) session('error'), 'label' => (string) data_get(session('error_action'), 'label'), 'url' => (string) data_get(session('error_action'), 'url')] : null)
                        @include('partials.form-feedback', ['errorShownInline' => $identityRefusal !== null])
                        @if ($identityRefusal !== null)
                            <div role="alert" data-google-identity-refusal class="mb-4 flex items-start gap-3 rounded-[10px] border border-error-200 bg-error-50 p-4 text-sm text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200">
                                <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                                <p class="min-w-0 break-words">{{ \Illuminate\Support\Str::before($identityRefusal['message'], $identityRefusal['label']) }}<a href="{{ $identityRefusal['url'] }}" class="rounded-sm font-semibold underline underline-offset-2 hover:no-underline focus:outline-none focus-visible:ring-2 focus-visible:ring-current focus-visible:ring-offset-1">{{ $identityRefusal['label'] }}</a>{{ \Illuminate\Support\Str::after($identityRefusal['message'], $identityRefusal['label']) }}</p>
                            </div>
                        @endif
                        @if (! empty($checkoutIntent))
                            <div class="mb-4 rounded-[10px] border border-brand-200 bg-brand-50 p-4 text-sm text-brand-800 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-200" role="status">
                                <p class="flex items-start gap-2"><x-menu.icon name="info" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" /><span>{{ match (true) { $checkoutIntent['payment'] => __('auth.payment_return_intent'), $checkoutIntent['plan'] !== null => __('auth.checkout_intent_plan', ['plan' => $checkoutIntent['plan']]), default => __('auth.checkout_intent_generic') } }}</span></p>
                                @if ($registrationEnabled && ! $checkoutIntent['payment'])
                                    <a href="{{ \App\Support\Localization::path('/register') }}" class="mt-3 inline-flex min-h-11 items-center justify-center rounded-[10px] bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 gap-2"><x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />{{ __('auth.create_free_account') }}</a>
                                @endif
                            </div>
                        @endif
                        <p id="signin-legal-consent" class="mb-4 text-xs leading-5 text-gray-500 dark:text-gray-400">
                            @include('partials.auth.legal-consent-text', ['textKey' => 'auth.legal_consent'])
                        </p>
                        @include('partials.auth.google-one-tap', ['context' => 'signin'])

                        <div>
                            <button
                                type="button"
                                data-google-redirect
                                data-google-redirect-url="{{ route('auth.google.redirect') }}"
                                aria-describedby="signin-legal-consent"
                                class="inline-flex min-h-11 w-full items-center justify-center gap-3 rounded-[10px] border border-gray-200 bg-white px-5 py-2.5 text-sm font-semibold text-gray-800 shadow-theme-xs transition hover:border-gray-300 hover:bg-gray-50 focus:outline-none focus:ring-4 focus:ring-brand-500/12 dark:border-gray-700 dark:bg-white/[0.04] dark:text-white/90 dark:hover:bg-white/[0.08]"
                                aria-label="{{ __('auth.sign_in_with_google') }}"
                            >
                                @include('partials.auth.google-mark')
                                <span>{{ __('auth.sign_in_with_google') }}</span>
                            </button>

                            <div class="relative py-2.5">
                                <div class="absolute inset-0 flex items-center">
                                    <div class="w-full border-t border-gray-200 dark:border-gray-800"></div>
                                </div>
                                <div class="relative flex justify-center text-sm">
                                    <span class="bg-white p-2 text-gray-500 sm:px-5 sm:py-2 dark:bg-gray-900 dark:text-gray-400">{{ __('auth.or') }}</span>
                                </div>
                            </div>

                            <form method="post" action="{{ \App\Support\Localization::path('/login') }}"
                                data-recaptcha-action="{{ config('edugames.recaptcha.actions.login', 'auth_login') }}"
                                x-data="signinForm({
                                    throttleUntil: @js((int) session('auth_throttle_until', 0)),
                                    submitLabel: @js(__('auth.sign_in')),
                                    submittingLabel: @js(__('auth.signing_in')),
                                    retryAfterLabel: @js(__('auth.retry_after')),
                                    secondsLabel: @js(__('auth.seconds_short')),
                                    minutesLabel: @js(__('auth.minutes_short')),
                                })"
                                @submit="submit">
                                @csrf
                                @include('partials.auth.recaptcha-field')

                                <div class="space-y-3.5">
                                    <div>
                                        <label for="username" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
                                            {{ __('auth.login_identifier') }}<span class="text-error-500">*</span>
                                        </label>
                                        <input type="text" id="username" name="username" value="{{ old('username') }}" required @if ($identityRefusal === null) autofocus @endif autocomplete="username" autocapitalize="off" spellcheck="false" data-lowercase placeholder="{{ __('auth.enter_login_identifier') }}"
                                            @error('username') aria-invalid="true" aria-describedby="username-error{{ $message === __('auth.messages.invalid_credentials') ? ' username-hint' : '' }}" @enderror
                                            class="dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 dark:focus:border-brand-800 h-11 w-full rounded-[10px] border border-gray-300 bg-transparent px-4 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:ring-3 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30" />
                                        @error('username')
                                            <p id="username-error" class="mt-1.5 text-xs text-error-600 dark:text-error-400">{{ $message }}</p>
                                            @if ($message === __('auth.messages.invalid_credentials'))
                                                <p id="username-hint" class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('auth.messages.invalid_credentials_hint', ['google' => __('auth.sign_in_with_google')]) }}</p>
                                            @endif
                                        @enderror
                                    </div>

                                    <div>
                                        <label for="password" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
                                            {{ __('auth.password') }}<span class="text-error-500">*</span>
                                        </label>
                                        <div x-data="{ showPassword: false }" class="relative">
                                            <input :type="showPassword ? 'text' : 'password'" id="password" name="password" required autocomplete="current-password"
                                                placeholder="{{ __('auth.enter_password') }}"
                                                @error('password') aria-invalid="true" aria-describedby="password-error" @enderror
                                                class="dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 dark:focus:border-brand-800 h-11 w-full rounded-[10px] border border-gray-300 bg-transparent py-2.5 pr-11 pl-4 text-sm text-gray-800 placeholder:text-gray-400 focus:ring-3 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30" />
                                            @include('partials.auth.password-toggle')
                                        </div>
                                        @error('password')
                                            <p id="password-error" class="mt-1.5 text-xs text-error-600 dark:text-error-400">{{ $message }}</p>
                                        @enderror
                                    </div>

                                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                        <div x-data="{
                                            checkboxToggle: @js((bool) old('remember')),
                                            syncFromDom() {
                                                const input = this.$el.querySelector('#remember');

                                                if (input) {
                                                    this.checkboxToggle = input.checked;
                                                }
                                            },
                                            init() {
                                                this.syncFromDom();
                                                this.$nextTick(() => this.syncFromDom());
                                                window.addEventListener('pageshow', () => this.syncFromDom());
                                            },
                                        }">
                                            <label for="remember"
                                                class="flex min-h-9 cursor-pointer items-center text-sm font-normal text-gray-700 select-none dark:text-gray-400">
                                                <div class="relative">
                                                    <input type="checkbox" id="remember" name="remember" value="1" class="peer sr-only" @checked(old('remember')) @change="checkboxToggle = $event.target.checked" />
                                                    <div :class="checkboxToggle ? 'border-brand-500 bg-brand-500' : 'bg-transparent border-gray-300 dark:border-gray-700'"
                                                        class="mr-3 flex h-5 w-5 items-center justify-center rounded-md border-[1.25px] peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500 peer-focus-visible:ring-offset-2 dark:peer-focus-visible:ring-offset-gray-900">
                                                        <span :class="checkboxToggle ? '' : 'opacity-0'">
                                                            <x-menu.icon name="check" class="h-3.5 w-3.5 text-white" aria-hidden="true" />
                                                        </span>
                                                    </div>
                                                </div>
                                                {{ __('auth.keep_logged_in') }}
                                            </label>
                                        </div>
                                        <a href="{{ \App\Support\Localization::path('/forgot-password') }}" class="inline-flex min-h-9 items-center text-sm text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300">
                                            {{ __('auth.forgot_password') }}
                                        </a>
                                    </div>

                                    <div>
                                        <button type="submit"
                                            :disabled="isDisabled()"
                                            :aria-disabled="isDisabled().toString()"
                                            aria-describedby="signin-legal-consent"
                                            class="flex min-h-11 w-full items-center justify-center gap-2 rounded-[10px] bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60 disabled:hover:bg-brand-500">
                                            <x-menu.icon name="lock" class="h-4 w-4" aria-hidden="true" />
                                            <span x-text="buttonText()">{{ __('auth.sign_in') }}</span>
                                        </button>
                                    </div>
                                </div>
                            </form>

                            <div class="mt-4">
                                @if ($registrationEnabled)
                                    <p class="text-center text-sm font-normal text-gray-700 sm:text-start dark:text-gray-400">
                                        {{ __('auth.no_account') }}
                                        <a href="{{ \App\Support\Localization::path('/register') }}" class="text-brand-500 hover:text-brand-600 dark:text-brand-400">{{ __('auth.sign_up') }}</a>
                                    </p>
                                @else
                                    <p class="text-center text-sm font-normal text-gray-500 sm:text-start dark:text-gray-400">
                                        {{ __('auth.registration_closed_login_notice') }}
                                    </p>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            @include('partials.auth.side-panel')

            @include('partials.auth.theme-toggle')
        </div>
    </div>
@endsection
