@php
    $resendAvailableAt = (int) ($resendAvailableAt ?? 0);
    $throttleUntil = (int) session('auth_resend_until', 0);
    $recaptchaAction = $recaptchaAction ?? 'auth_resend';
@endphp

<form method="post" action="{{ $resendAction }}" data-recaptcha-action="{{ $recaptchaAction }}"
    x-data="resendCountdown({{ $resendAvailableAt }}, {{ $throttleUntil }})">
    @csrf
    @include('partials.auth.recaptcha-field')
    <button
        type="submit"
        :disabled="remaining > 0"
        class="text-brand-600 transition hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300 disabled:cursor-not-allowed disabled:text-gray-400 dark:text-brand-400 dark:disabled:text-gray-500"
    >
        <span x-show="remaining <= 0">{{ __('auth.resend_code') }}</span>
        <span x-show="remaining > 0" x-cloak x-text="label"></span>
    </button>
</form>

@once
    @push('scripts')
        <script nonce="{{ $cspNonce }}">
            document.addEventListener('alpine:init', () => {
                window.Alpine.data('resendCountdown', (availableAt, throttleUntil) => ({
                    remaining: 0,
                    label: '',
                    timer: null,
                    template: @js(__('auth.resend_in')),
                    init() {
                        const target = Math.max(Number(availableAt) || 0, Number(throttleUntil) || 0);
                        this.tick(target);
                        this.timer = window.setInterval(() => this.tick(target), 1000);
                    },
                    tick(target) {
                        const now = Math.floor(Date.now() / 1000);
                        this.remaining = Math.max(0, target - now);

                        if (this.remaining <= 0) {
                            this.label = '';
                            if (this.timer) {
                                window.clearInterval(this.timer);
                                this.timer = null;
                            }

                            return;
                        }

                        const minutes = Math.floor(this.remaining / 60);
                        const seconds = String(this.remaining % 60).padStart(2, '0');
                        this.label = this.template.replace(':time', minutes + ':' + seconds);
                    },
                }));
            });
        </script>
    @endpush
@endonce
