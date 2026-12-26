@extends('layouts.app')

@php
    $formatMoney = static fn (int $amountMinor, ?string $currency = 'UZS'): string => \App\Support\Money::nonBreaking(\App\Support\Money::formatLocalized($amountMinor, $currency));
    $statusTones = [
        'paid' => ['icon' => 'check', 'class' => 'text-success-700 dark:text-success-300'],
        'refunded' => ['icon' => 'banknote', 'class' => 'text-gray-600 dark:text-gray-300'],
        'pending' => ['icon' => 'clock', 'class' => 'text-warning-700 dark:text-warning-300'],
        'being_checked' => ['icon' => 'hourglass', 'class' => 'text-warning-700 dark:text-warning-300'],
    ];
    $refundEligibility = $refundEligibility ?? [];
    $hasProviderInvoice = $hasProviderInvoice ?? [];
    $providerInvoiceCode = \App\Services\Billing\Webhooks\LemonSqueezyWebhookService::PROVIDER_CODE;
    $refundReasonMin = 3;
    $refundReasonMax = 2000;
    $refundTones = [
        'pending' => ['icon' => 'clock', 'class' => 'text-warning-700 dark:text-warning-300'],
        'approved' => ['icon' => 'check', 'class' => 'text-brand-700 dark:text-brand-200'],
        'rejected' => ['icon' => 'warning', 'class' => 'text-error-700 dark:text-error-300'],
        'refunded' => ['icon' => 'banknote', 'class' => 'text-success-700 dark:text-success-300'],
    ];
    $historyDate = static fn (?\DateTimeInterface $moment): string => $moment
        ? \App\Support\DateLocale::format($moment, __('billing.history_item.date_format'))
        : '-';
    $methodLabel = static function (\App\Models\Payment $payment): string {
        $code = (string) $payment->provider?->code;
        $key = 'billing.providers.'.$code.'.title';

        if ($code !== '' && \Illuminate\Support\Facades\Lang::has($key)) {
            return __($key);
        }

        return $payment->provider?->name ?: __('billing.unknown_provider');
    };
    $refundStateFor = static function (\App\Models\Payment $payment) use ($refundEligibility, $refundTones): array {
        $existing = $payment->refundRequest;

        if ($existing) {
            $status = (string) $existing->status;

            return [
                'mode' => 'request',
                'status' => array_key_exists($status, $refundTones) ? $status : \App\Models\RefundRequest::STATUS_PENDING,
            ];
        }

        $eligibility = $refundEligibility[(int) $payment->getKey()] ?? null;

        if ($eligibility instanceof \App\Services\Billing\Refunds\RefundEligibility && $eligibility->allowed) {
            return [
                'mode' => 'action',
                'deadline' => $eligibility->deadlineAt
                    ? __('billing.refund_request.available_until', ['date' => $eligibility->deadlineAt->format('d.m.Y')])
                    : '',
            ];
        }

        if ($eligibility instanceof \App\Services\Billing\Refunds\RefundEligibility
            && $eligibility->code === \App\Services\Billing\Refunds\RefundEligibility::CODE_CARRIED_INTO_UPGRADE) {
            return ['mode' => 'refused', 'message' => $eligibility->message()];
        }

        return ['mode' => 'none'];
    };
    $hasRefundAction = $payments->getCollection()->contains(
        static fn (\App\Models\Payment $payment): bool => $refundStateFor($payment)['mode'] === 'action'
    );
    $refundConfig = [
        'endpoint' => route('support.refunds.store', ['locale' => app()->getLocale()]),
        'csrfToken' => csrf_token(),
        'ticketBaseUrl' => \App\Support\Localization::path('/support'),
        'reasonMin' => $refundReasonMin,
        'reasonMax' => $refundReasonMax,
        'texts' => [
            'payment' => __('billing.refund_request.modal.payment', ['reference' => ':reference']),
            'length' => __('billing.refund_request.modal.error_length', ['min' => $refundReasonMin, 'max' => $refundReasonMax]),
            'generic' => __('billing.refund_request.modal.error_generic'),
            'throttled' => __('billing.refund_request.modal.error_throttled'),
            'success' => __('billing.refund_request.modal.success_toast'),
        ],
    ];
@endphp

@push('scripts')
    <script nonce="{{ $cspNonce }}">
        window.paymentRefundRequest = (config) => ({
            refundOpen: false,
            refundPaymentId: '',
            refundReference: '',
            refundDeadline: '',
            refundReason: '',
            refundSubmitting: false,
            refundSubmitted: false,
            refundError: '',
            refundTicketUrl: '',
            refundPaymentLabel() {
                return config.texts.payment.replace(':reference', this.refundReference);
            },
            openRefund(paymentId, reference, deadline = '') {
                this.refundPaymentId = paymentId;
                this.refundReference = reference;
                this.refundDeadline = deadline;
                this.refundReason = '';
                this.refundError = '';
                this.refundTicketUrl = '';
                this.refundSubmitted = false;
                this.refundSubmitting = false;
                this.refundOpen = true;
            },
            closeRefund() {
                if (this.refundSubmitting) {
                    return;
                }

                this.refundOpen = false;

                if (this.refundSubmitted) {
                    window.location.reload();
                }
            },
            refundErrorMessage(response, payload) {
                if (response.status === 429) {
                    return config.texts.throttled;
                }

                if (response.status === 422) {
                    const first = window.edugamesFirstPayloadError ? window.edugamesFirstPayloadError(payload) : null;

                    return first || payload?.message || config.texts.generic;
                }

                return config.texts.generic;
            },
            async submitRefund() {
                if (this.refundSubmitting || this.refundSubmitted) {
                    return;
                }

                const reason = this.refundReason.trim();

                if (reason.length < config.reasonMin || reason.length > config.reasonMax) {
                    this.refundError = config.texts.length;

                    return;
                }

                this.refundSubmitting = true;
                this.refundError = '';

                const options = {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': config.csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({ payment_id: this.refundPaymentId, reason }),
                };

                try {
                    let response;
                    let payload;

                    if (window.edugamesRequestJson) {
                        const result = await window.edugamesRequestJson(config.endpoint, options);

                        if (result.csrfMismatch) {
                            return;
                        }

                        response = result.response;
                        payload = result.payload;
                    } else {
                        response = await fetch(config.endpoint, options);
                        payload = await response.json().catch(() => ({}));
                    }

                    if (!response.ok) {
                        this.refundError = this.refundErrorMessage(response, payload);

                        return;
                    }

                    const ticketId = payload?.data?.ticket_id;

                    this.refundTicketUrl = ticketId
                        ? config.ticketBaseUrl + '/' + encodeURIComponent(ticketId)
                        : config.ticketBaseUrl;
                    this.refundSubmitted = true;

                    window.dispatchEvent(new CustomEvent('toast', {
                        detail: {
                            type: 'success',
                            message: config.texts.success,
                        },
                    }));
                } catch (_) {
                    this.refundError = config.texts.generic;
                } finally {
                    this.refundSubmitting = false;
                }
            },
        });

        window.paymentHistoryPage = (config) => ({
            ...window.paymentRefundRequest(config),
            // The sidebar sends a subscriber whose renewal failed straight to the panel
            // that carries the provider portal, so the fragment names the panel to open.
            activePaymentTab: window.location.hash === '#auto' ? 'auto' : 'history',
            selectPaymentTab(tab) {
                if (!['history', 'auto'].includes(tab)) {
                    return;
                }

                this.activePaymentTab = tab;
            },
        });

        document.addEventListener('click', async (event) => {
            const trigger = event.target.closest('[data-payment-copy]');

            if (!trigger) {
                return;
            }

            const value = trigger.getAttribute('data-copy-value') || '';

            if (!value) {
                return;
            }

            try {
                if (navigator.clipboard?.writeText) {
                    await navigator.clipboard.writeText(value);
                } else {
                    const input = document.createElement('textarea');
                    input.value = value;
                    input.setAttribute('readonly', 'readonly');
                    input.style.position = 'fixed';
                    input.style.left = '-9999px';
                    document.body.appendChild(input);
                    input.select();
                    document.execCommand('copy');
                    document.body.removeChild(input);
                }

                window.dispatchEvent(new CustomEvent('toast', {
                    detail: {
                        type: 'success',
                        message: @js(__('support.copy_action')) + ': ' + value,
                    },
                }));
            } catch (_) {
                window.dispatchEvent(new CustomEvent('toast', {
                    detail: {
                        type: 'danger',
                        message: @js(__('games.copy_failed')),
                    },
                }));
            }
        });
    </script>
@endpush

@section('content')
    @include('partials.form-feedback')

    <div class="dashboard-page" x-data="paymentHistoryPage(@js($refundConfig))">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block py-3 lg:py-4">
                <div class="dashboard-header-bar">
                    <x-page-header
                        icon="article"
                        :title="__('billing.history_title')"
                        :description="__('billing.history_subtitle')"
                    />

                    <x-ui.tabs
                        :items="[
                            ['key' => 'history', 'label' => __('billing.tabs.history'), 'icon' => 'article'],
                            ['key' => 'auto', 'label' => __('billing.tabs.auto'), 'icon' => 'refresh'],
                        ]"
                        :aria-label="__('billing.tabs.label')"
                        state="activePaymentTab"
                        select="selectPaymentTab(:key)"
                        id-prefix="payments-"
                        panel-prefix="payments-panel-"
                        initial="history"
                    />

                    <div class="dashboard-page-actions">
                        @if ($providerSubscriptionRenewing ?? false)
                            <div
                                class="relative flex w-full flex-wrap items-center gap-2 sm:w-auto sm:flex-nowrap"
                                x-data="{ hintPinned: false, hintHovered: false, get hintOpen() { return this.hintPinned || this.hintHovered; } }"
                                x-on:mouseenter="hintHovered = true"
                                x-on:mouseleave="hintHovered = false"
                                x-on:click.outside="hintPinned = false"
                                x-on:keydown.escape.window="hintPinned = false; hintHovered = false"
                            >
                                <span class="inline-flex h-11 cursor-not-allowed items-center justify-center gap-2 rounded-xl bg-brand-500/50 px-4 text-sm font-semibold text-white" aria-disabled="true">
                                    <x-menu.icon name="credit-card" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('billing.new_payment') }}
                                </span>

                                <button
                                    type="button"
                                    x-on:click="hintPinned = !hintPinned"
                                    x-on:focus="hintHovered = true"
                                    x-on:blur="hintHovered = false"
                                    :aria-expanded="hintOpen.toString()"
                                    aria-controls="new-payment-hint"
                                    class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-500 transition hover:border-brand-200 hover:text-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-300 dark:hover:border-brand-500/30 dark:hover:text-brand-200"
                                >
                                    <x-menu.icon name="question-circle" class="h-4 w-4" aria-hidden="true" />
                                    <span class="sr-only">{{ __('billing.new_payment') }}</span>
                                </button>

                                <p
                                    id="new-payment-hint"
                                    role="tooltip"
                                    x-show="hintOpen"
                                    x-cloak
                                    x-transition.opacity.duration.150ms
                                    class="order-last w-full rounded-xl border border-gray-200 bg-white p-3 text-xs leading-5 text-gray-600 shadow-theme-lg dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 sm:absolute sm:end-0 sm:top-full sm:z-20 sm:mt-2 sm:w-72"
                                >
                                    {{ __('billing.new_payment_blocked', ['tab' => __('billing.tabs.auto')]) }}
                                </p>
                            </div>
                        @else
                            <button type="button" x-data x-on:click="$dispatch('checkout:open')" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600">
                                <x-menu.icon name="credit-card" class="h-4 w-4" aria-hidden="true" />
                                {{ __('billing.new_payment') }}
                            </button>
                        @endif
                    </div>
                </div>
            </div>

            <div
                id="payments-panel-auto"
                role="tabpanel"
                aria-labelledby="payments-tab-auto"
                x-show="activePaymentTab === 'auto'"
                x-cloak
            >
            @foreach ($providerSubscriptions as $providerSubscription)
                @php
                    $providerRenewsOn = ($providerSubscription->renews_at ?: $providerSubscription->effectivePeriodEndsAt())?->format('d.m.Y');
                    $cancelRenewalScheduled = (bool) $providerSubscription->cancel_at_period_end;
                    $providerRenewalPastDue = \App\Enums\SubscriptionStatus::normalize($providerSubscription->status) === \App\Enums\SubscriptionStatus::PastDue;
                    $providerPlanName = $providerSubscription->plan?->name ?: __('billing.unknown_plan');
                @endphp
                <div class="dashboard-surface-body pt-0" x-data="{ cancelRenewalOpen: false }">
                    <div class="rounded-2xl border border-gray-200 bg-white p-4 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03] sm:p-5">
                        <h2 class="flex items-center gap-2 text-sm font-semibold text-gray-900 dark:text-white">
                            <x-menu.icon name="refresh" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                            {{ __('billing.subscription.title') }}
                        </h2>

                        <div class="mt-4 flex flex-col gap-3 rounded-[10px] border border-gray-200 p-3 dark:border-gray-800 sm:flex-row sm:items-center sm:justify-between">
                            <div class="min-w-0">
                                <p class="font-medium text-gray-900 dark:text-white">{{ $providerPlanName }}</p>
                                @if ($providerRenewalPastDue)
                                    <p class="mt-1 flex items-start gap-1.5 text-xs leading-5 text-warning-700 dark:text-warning-300">
                                        <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        <span>{{ __('billing.subscription.past_due') }}</span>
                                    </p>
                                @elseif ($providerRenewsOn)
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('billing.subscription.renews_on', ['date' => $providerRenewsOn]) }}</p>
                                @endif
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
                                <a
                                    href="{{ route('payments.subscription.portal', ['locale' => app()->getLocale(), 'subscription' => $providerSubscription->id]) }}"
                                    target="_blank"
                                    rel="noopener"
                                    class="inline-flex h-11 items-center gap-1.5 rounded-[10px] border border-gray-200 bg-white px-3 text-xs font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]"
                                >
                                    <x-menu.icon name="external-link" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    {{ __('billing.subscription.portal') }}
                                </a>

                                @unless ($cancelRenewalScheduled)
                                    <button
                                        type="button"
                                        x-on:click="cancelRenewalOpen = true"
                                        class="inline-flex h-11 items-center gap-1.5 rounded-[10px] px-3 text-xs font-semibold text-error-600 transition hover:bg-error-50 dark:text-error-400 dark:hover:bg-error-500/10"
                                    >
                                        <x-menu.icon name="x" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        {{ __('billing.subscription.cancel') }}
                                    </button>
                                @endunless
                            </div>
                        </div>

                        @if ($cancelRenewalScheduled)
                            <p class="mt-3 flex items-start gap-1.5 text-xs leading-5 text-gray-500 dark:text-gray-400">
                                <x-menu.icon name="info" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                <span>{{ __('billing.subscription.cancel_scheduled') }}</span>
                            </p>
                        @endif
                    </div>

                    @unless ($cancelRenewalScheduled)
                        <x-ui.confirm-modal
                            open="cancelRenewalOpen"
                            cancel="cancelRenewalOpen = false"
                            :title="__('billing.subscription.cancel_confirm_title')"
                            icon="refresh"
                            tone="warning"
                            :title-id="'provider-subscription-cancel-title'.($loop->first ? '' : '-'.$providerSubscription->id)"
                        >
                            <p class="font-semibold text-gray-900 dark:text-white">{{ $providerPlanName }}</p>
                            @if ($providerRenewsOn && ! $providerRenewalPastDue)
                                <p>{{ __('billing.subscription.renews_on', ['date' => $providerRenewsOn]) }}</p>
                            @endif
                            <p class="mt-2">{{ __('billing.subscription.cancel_confirm_text') }}</p>

                            <x-slot:actions>
                                <button
                                    type="button"
                                    data-modal-cancel
                                    x-on:click="cancelRenewalOpen = false"
                                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
                                >
                                    <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('profile.cancel') }}
                                </button>
                                <form method="POST" action="{{ route('payments.subscription.cancel', ['locale' => app()->getLocale(), 'subscription' => $providerSubscription->id]) }}" class="w-full" x-on:submit="settling && $event.preventDefault()">
                                    @csrf
                                    <button
                                        type="submit"
                                        x-bind:aria-disabled="settling"
                                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600 aria-disabled:opacity-60 motion-reduce:transition-none"
                                    >
                                        <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                                        {{ __('billing.subscription.cancel') }}
                                    </button>
                                </form>
                            </x-slot:actions>
                        </x-ui.confirm-modal>
                    @endunless
                </div>
            @endforeach

            @if (($savedCards ?? collect())->isNotEmpty())
                <div class="dashboard-surface-body pt-0">
                    <div class="rounded-2xl border border-gray-200 bg-white p-4 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03] sm:p-5">
                        <h2 class="flex items-center gap-2 text-sm font-semibold text-gray-900 dark:text-white">
                            <x-menu.icon name="credit-card" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                            {{ __('billing.cards.title') }}
                        </h2>
                        <ul class="mt-4 space-y-3">
                            @foreach ($savedCards as $card)
                                @php $cardSub = $autoRenewByCard[$card->id] ?? null; @endphp
                                <li x-data="{ stopRenewalOpen: false, removeCardOpen: false }" class="flex flex-col gap-3 rounded-[10px] border border-gray-200 p-3 dark:border-gray-800 sm:flex-row sm:items-center sm:justify-between">
                                    <div class="flex items-center gap-3">
                                        <span class="flex h-10 w-12 shrink-0 items-center justify-center rounded-[10px] border border-gray-200 bg-gray-50 text-gray-500 dark:border-gray-700 dark:bg-white/[0.03]">
                                            <x-menu.icon name="credit-card" class="h-5 w-5" aria-hidden="true" />
                                        </span>
                                        <div class="min-w-0">
                                            <p class="font-medium text-gray-900 dark:text-white">{{ $card->card_number_masked ?: '****' }}</p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                                @if ($card->card_type){{ strtoupper($card->card_type) }}@endif
                                                @if ($card->expires_at) · {{ __('billing.cards.expires', ['date' => $card->expires_at->format('m/y')]) }}@endif
                                            </p>
                                        </div>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if (($recurringEnabled ?? false) && $cardSub)
                                            <span @class([
                                                'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold',
                                                'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-300' => $cardSub->auto_renew,
                                                'bg-gray-100 text-gray-500 dark:bg-white/5 dark:text-gray-300' => ! $cardSub->auto_renew,
                                            ])>
                                                <x-menu.icon name="refresh" class="h-3.5 w-3.5" aria-hidden="true" />
                                                {{ $cardSub->auto_renew ? __('billing.cards.auto_renew_active') : __('billing.cards.auto_renew_inactive') }}
                                            </span>
                                            @if ($cardSub->auto_renew)
                                                <button type="button" x-on:click="stopRenewalOpen = true" class="inline-flex h-11 items-center gap-2 rounded-[10px] border border-gray-200 bg-white px-3 text-xs font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200">
                                                    <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                                                    {{ __('billing.cards.disable') }}
                                                </button>
                                            @else
                                                <form method="POST" action="{{ route('payments.auto_renew.toggle', ['locale' => app()->getLocale(), 'subscription' => $cardSub->id]) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="auto_renew" value="1">
                                                    <button type="submit" class="inline-flex h-11 items-center gap-2 rounded-[10px] border border-gray-200 bg-white px-3 text-xs font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200">
                                                        <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                                                        {{ __('billing.cards.enable') }}
                                                    </button>
                                                </form>
                                            @endif
                                        @else
                                            {{-- Every other state in this row names its reason; without this the card
                                                 would show a Remove button and nothing else. --}}
                                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                                {{ ($recurringEnabled ?? false) ? __('billing.cards.no_subscription') : __('billing.errors.recurring_unavailable') }}
                                            </p>
                                        @endif
                                        <button type="button" x-on:click="removeCardOpen = true" class="inline-flex h-11 items-center gap-1 rounded-[10px] px-3 text-xs font-semibold text-error-600 transition hover:bg-error-50 dark:text-error-400 dark:hover:bg-error-500/10">
                                            <x-menu.icon name="trash" class="h-3.5 w-3.5" aria-hidden="true" />
                                            {{ __('billing.cards.remove') }}
                                        </button>
                                    </div>

                                    @if (($recurringEnabled ?? false) && $cardSub?->auto_renew)
                                        <x-ui.confirm-modal
                                            open="stopRenewalOpen"
                                            cancel="stopRenewalOpen = false"
                                            :title="__('billing.subscription.cancel_confirm_title')"
                                            icon="refresh"
                                            tone="warning"
                                            :title-id="'card-renewal-stop-title-'.$card->id"
                                        >
                                            <p class="font-semibold text-gray-900 dark:text-white">{{ $card->card_number_masked ?: '****' }}</p>
                                            <p class="mt-2">{{ __('billing.subscription.cancel_confirm_text') }}</p>

                                            <x-slot:actions>
                                                <button
                                                    type="button"
                                                    data-modal-cancel
                                                    x-on:click="stopRenewalOpen = false"
                                                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
                                                >
                                                    <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                                                    {{ __('profile.cancel') }}
                                                </button>
                                                <form method="POST" action="{{ route('payments.auto_renew.toggle', ['locale' => app()->getLocale(), 'subscription' => $cardSub->id]) }}" class="w-full" x-on:submit="settling && $event.preventDefault()">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="auto_renew" value="0">
                                                    <button
                                                        type="submit"
                                                        x-bind:aria-disabled="settling"
                                                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600 aria-disabled:opacity-60 motion-reduce:transition-none"
                                                    >
                                                        <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                                                        {{ __('billing.subscription.cancel') }}
                                                    </button>
                                                </form>
                                            </x-slot:actions>
                                        </x-ui.confirm-modal>
                                    @endif

                                    <x-ui.confirm-modal
                                        open="removeCardOpen"
                                        cancel="removeCardOpen = false"
                                        :title="__('billing.cards.remove_confirm_title')"
                                        :title-id="'card-remove-title-'.$card->id"
                                    >
                                        <p class="font-semibold text-gray-900 dark:text-white">{{ $card->card_number_masked ?: '****' }}</p>
                                        <p class="mt-2">{{ __('billing.cards.remove_confirm_text') }}</p>

                                        <x-slot:actions>
                                            <button
                                                type="button"
                                                data-modal-cancel
                                                x-on:click="removeCardOpen = false"
                                                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
                                            >
                                                <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                                                {{ __('profile.cancel') }}
                                            </button>
                                            <form method="POST" action="{{ route('payments.cards.destroy', ['locale' => app()->getLocale(), 'card' => $card->id]) }}" class="w-full" x-on:submit="settling && $event.preventDefault()">
                                                @csrf
                                                @method('DELETE')
                                                <button
                                                    type="submit"
                                                    x-bind:aria-disabled="settling"
                                                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600 aria-disabled:opacity-60 motion-reduce:transition-none"
                                                >
                                                    <x-menu.icon name="trash" class="h-4 w-4" aria-hidden="true" />
                                                    {{ __('billing.cards.remove') }}
                                                </button>
                                            </form>
                                        </x-slot:actions>
                                    </x-ui.confirm-modal>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif
            @if ($providerSubscriptions->isEmpty() && ($savedCards ?? collect())->isEmpty())
                <div class="dashboard-empty-state">
                    <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                        <x-menu.icon name="refresh" class="h-8 w-8" aria-hidden="true" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('billing.auto_empty_title') }}</h2>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('billing.auto_empty_text') }}</p>
                </div>
            @endif
            </div>

            <div
                id="payments-panel-history"
                role="tabpanel"
                aria-labelledby="payments-tab-history"
                x-show="activePaymentTab === 'history'"
                x-cloak
            >
            @if ($payments->count() > 0)
                <ul class="dashboard-list pt-0" data-payment-list>
                    @foreach ($payments as $payment)
                        @php
                            $status = $payment->historyStatus();
                            $statusLabel = __('billing.statuses.'.$status) !== 'billing.statuses.'.$status ? __('billing.statuses.'.$status) : $status;
                            $statusTone = $statusTones[$status] ?? ['icon' => 'info', 'class' => 'text-gray-600 dark:text-gray-300'];
                            $reference = $payment->displayReference();
                            $refund = $refundStateFor($payment);
                            $detailsId = 'payment-details-'.$payment->public_id;
                        @endphp
                        <li class="dashboard-list-item" x-data="{ detailsOpen: false }" data-payment-row>
                            <div class="grid grid-cols-[minmax(0,1fr)_auto] items-start gap-x-4 gap-y-2 md:grid-cols-[minmax(0,1fr)_minmax(0,13rem)_auto_auto] md:items-center">
                                <div class="min-w-0 md:order-1">
                                    <p class="break-words text-sm font-semibold text-gray-900 dark:text-white">
                                        {{ $payment->plan?->name ? __('billing.history_item.plan', ['plan' => $payment->plan->name]) : __('billing.unknown_plan') }}
                                    </p>
                                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400" data-payment-meta>
                                        {{ $historyDate($payment->created_at) }} · {{ $methodLabel($payment) }}
                                    </p>
                                </div>

                                <div class="text-right md:order-3">
                                    <p class="whitespace-nowrap text-sm font-semibold text-gray-950 dark:text-white">{{ $formatMoney((int) $payment->amount_minor, $payment->currency) }}</p>
                                    <p class="mt-0.5 inline-flex items-center gap-1 whitespace-nowrap text-xs font-semibold {{ $statusTone['class'] }}" data-payment-status="{{ $status }}">
                                        <x-menu.icon :name="$statusTone['icon']" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        {{ $statusLabel }}
                                    </p>
                                </div>

                                @if ($status === 'paid' && (int) $payment->settled_refund_minor > 0)
                                    <p class="col-span-2 -mt-1 text-right text-xs text-gray-500 dark:text-gray-400 md:order-5 md:col-span-3 md:mt-0" data-partial-refund-note>{{ __('billing.partial_refund_note', ['amount' => $formatMoney((int) $payment->settled_refund_minor, $payment->currency)]) }}</p>
                                @endif

                                @if ($refund['mode'] === 'request')
                                    <p class="col-span-2 flex items-center gap-1.5 border-t border-gray-200 pt-2 text-xs font-semibold dark:border-gray-800 md:order-6 md:col-span-4 {{ $refundTones[$refund['status']]['class'] }}" data-refund-status="{{ $refund['status'] }}">
                                        <x-menu.icon :name="$refundTones[$refund['status']]['icon']" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        {{ __('billing.refund_request.status.'.$refund['status']) }}
                                    </p>
                                @endif

                                @if ($status === 'paid' && data_get($payment->intent?->metadata, \App\Services\Billing\CheckoutService::ACTIVATION_WITHHELD) === true)
                                    <p class="col-span-2 flex items-start gap-1.5 border-t border-gray-200 pt-2 text-xs font-semibold text-error-600 dark:border-gray-800 dark:text-error-400 md:order-6 md:col-span-4" data-activation-withheld>
                                        <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        <span class="min-w-0">{{ __('billing.result.withheld.message') }} <a href="{{ \App\Support\Localization::path('/support') }}" class="inline-flex min-h-6 items-center rounded underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">{{ __('billing.result.cta_support') }}</a></span>
                                    </p>
                                @endif

                                @if ($status === 'paid' && $payment->intent && app(\App\Services\Billing\CheckoutService::class)->licenceActivationDeferred($payment->intent))
                                    <p class="col-span-2 flex items-start gap-1.5 border-t border-gray-200 pt-2 text-xs font-semibold text-error-600 dark:border-gray-800 dark:text-error-400 md:order-6 md:col-span-4" data-licence-deferred>
                                        <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        <span class="min-w-0">{{ __('billing.result.licence_deferred.message') }} <a href="{{ \App\Support\Localization::path('/support') }}" class="inline-flex min-h-6 items-center rounded underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">{{ __('billing.result.cta_support') }}</a></span>
                                    </p>
                                @endif

                                @if ($refund['mode'] === 'refused')
                                    <p class="col-span-2 flex items-start gap-1.5 border-t border-gray-200 pt-2 text-xs text-gray-500 dark:border-gray-800 dark:text-gray-400 md:order-6 md:col-span-4" data-refund-refused>
                                        <x-menu.icon name="info" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        <span class="min-w-0">{{ $refund['message'] }}</span>
                                    </p>
                                @endif

                                <p class="min-w-0 self-center break-all font-mono text-xs text-gray-500 dark:text-gray-400 md:order-2">
                                    <span class="sr-only">{{ __('billing.history_item.id_label') }}:</span>
                                    {{ $reference }}
                                </p>

                                <button
                                    type="button"
                                    x-on:click="detailsOpen = ! detailsOpen"
                                    aria-expanded="false"
                                    x-bind:aria-expanded="detailsOpen.toString()"
                                    aria-controls="{{ $detailsId }}"
                                    class="-my-1.5 -me-2 inline-flex min-h-11 items-center justify-end gap-1 justify-self-end rounded-lg px-2 text-sm font-semibold text-brand-600 transition hover:bg-brand-50 hover:text-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 print:hidden dark:text-brand-300 dark:hover:bg-brand-500/10 dark:hover:text-brand-200 md:order-4"
                                >
                                    {{ __('billing.history_item.details') }}
                                    <x-menu.icon name="chevron-down" class="h-4 w-4 transition-transform" x-bind:class="detailsOpen && 'rotate-180'" aria-hidden="true" />
                                </button>
                            </div>

                            <div id="{{ $detailsId }}" x-show="detailsOpen" x-cloak class="mt-3 flex flex-wrap gap-2 border-t border-gray-200 pt-3 print:hidden dark:border-gray-800">
                                <button
                                    type="button"
                                    data-payment-copy
                                    data-copy-value="{{ $reference }}"
                                    class="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-3.5 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-700 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:border-brand-500/30 dark:hover:bg-brand-500/10 dark:hover:text-brand-200"
                                >
                                    <x-menu.icon name="copy" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('billing.history_item.copy_id') }}
                                </button>

                                @if ($status === 'paid')
                                    <a
                                        href="{{ route('payments.receipts.download', ['locale' => app()->getLocale(), 'payment' => $payment->public_id]) }}"
                                        class="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-brand-200 bg-brand-50 px-3.5 text-sm font-semibold text-brand-700 shadow-theme-xs transition hover:bg-brand-100 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-200 dark:hover:bg-brand-500/20"
                                    >
                                        <x-menu.icon name="download" class="h-4 w-4" aria-hidden="true" />
                                        {{ __('billing.receipt.download') }}
                                    </a>
                                @endif

                                @if ($status === 'paid' && $payment->provider?->code === $providerInvoiceCode && ($hasProviderInvoice[$payment->getKey()] ?? false))
                                    <a
                                        href="{{ route('payments.provider_invoice', ['locale' => app()->getLocale(), 'payment' => $payment->public_id]) }}"
                                        target="_blank"
                                        rel="noopener"
                                        class="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-3.5 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-700 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:border-brand-500/30 dark:hover:bg-brand-500/10 dark:hover:text-brand-200"
                                    >
                                        <x-menu.icon name="external-link" class="h-4 w-4" aria-hidden="true" />
                                        {{ __('billing.receipt.provider_invoice') }}
                                    </a>
                                @endif

                                @if ($refund['mode'] === 'action')
                                    <button
                                        type="button"
                                        data-refund-deadline="{{ $refund['deadline'] }}"
                                        x-on:click="openRefund(@js($payment->public_id), @js($reference), $el.dataset.refundDeadline)"
                                        class="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-3.5 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-700 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:border-brand-500/30 dark:hover:bg-brand-500/10 dark:hover:text-brand-200"
                                    >
                                        <x-menu.icon name="banknote" class="h-4 w-4" aria-hidden="true" />
                                        {{ __('billing.refund_request.action') }}
                                    </button>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <div class="dashboard-empty-state">
                    <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                        <x-menu.icon name="credit-card" class="h-8 w-8" aria-hidden="true" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('billing.history_empty_title') }}</h2>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('billing.history_empty_text') }}</p>
                </div>
            @endif

            @if ($payments->hasPages())
                <div class="dashboard-surface-footer">
                    <div class="w-full">
                        {{ $payments->links() }}
                    </div>
                </div>
            @endif
            </div>
        </section>

        @if ($hasRefundAction)
            <x-ui.confirm-modal
                open="refundOpen"
                cancel="closeRefund()"
                :title="__('billing.refund_request.modal.title')"
                :description="__('billing.refund_request.modal.description')"
                tone="primary"
                title-id="payment-refund-request-title"
                max-width-class="max-w-[34rem] sm:max-w-[36rem]"
            >
                <div x-show="!refundSubmitted">
                    <p class="font-mono text-xs font-semibold tracking-[0.08em] text-gray-500 dark:text-gray-400" x-text="refundPaymentLabel()"></p>
                    <p x-show="refundDeadline !== ''" x-text="refundDeadline" class="mt-1 text-xs text-gray-500 dark:text-gray-400"></p>

                    <form
                        id="payment-refund-form"
                        method="POST"
                        action="{{ $refundConfig['endpoint'] }}"
                        class="mt-3"
                        x-on:submit.prevent="submitRefund()"
                    >
                        @csrf
                        <input type="hidden" name="payment_id" x-bind:value="refundPaymentId">

                        <label class="block">
                            <span class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('billing.refund_request.modal.reason_label') }}<span class="text-error-500">*</span></span>
                            <textarea
                                name="reason"
                                rows="5"
                                required
                                minlength="{{ $refundReasonMin }}"
                                maxlength="{{ $refundReasonMax }}"
                                x-model="refundReason"
                                x-bind:aria-invalid="refundError !== ''"
                                aria-describedby="payment-refund-reason-hint"
                                placeholder="{{ __('billing.refund_request.modal.reason_placeholder') }}"
                                class="w-full rounded-xl border border-gray-300 bg-white px-3 py-3 text-sm text-gray-800 shadow-theme-xs outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
                            ></textarea>
                        </label>

                        <p id="payment-refund-reason-hint" class="mt-1.5 flex items-center justify-between gap-3 text-xs text-gray-500 dark:text-gray-400">
                            <span>{{ __('billing.refund_request.modal.reason_hint', ['min' => $refundReasonMin, 'max' => $refundReasonMax]) }}</span>
                            <span class="shrink-0 font-mono"><span x-text="refundReason.length"></span>/{{ $refundReasonMax }}</span>
                        </p>
                    </form>

                    <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                        <a
                            href="{{ route('legal.refund', ['locale' => app()->getLocale()]) }}"
                            target="_blank"
                            rel="noopener"
                            class="font-medium text-brand-600 underline underline-offset-2 transition hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300"
                        >{{ __('home.footer.legal.refund') }}</a>
                    </p>

                    <div role="alert" aria-live="assertive">
                        <p
                            x-show="refundError !== ''"
                            x-text="refundError"
                            class="mt-3 rounded-xl bg-error-50 px-3 py-2 text-xs font-medium text-error-600 dark:bg-error-500/10 dark:text-error-300"
                        ></p>
                    </div>
                </div>

                <div x-show="refundSubmitted">
                    <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('billing.refund_request.modal.success_title') }}</p>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('billing.refund_request.modal.success_text') }}</p>
                    <a
                        x-bind:href="refundTicketUrl"
                        class="mt-3 inline-flex h-11 items-center gap-2 rounded-xl border border-brand-200 bg-brand-50 px-3.5 text-sm font-semibold text-brand-700 transition hover:bg-brand-100 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-200 dark:hover:bg-brand-500/20"
                    >
                        <x-menu.icon name="support" class="h-4 w-4" aria-hidden="true" />
                        {{ __('billing.refund_request.modal.success_ticket') }}
                    </a>
                </div>

                <x-slot:actions>
                    <button
                        type="button"
                        data-modal-cancel
                        x-show="!refundSubmitted"
                        x-on:click="closeRefund()"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
                    >
                        <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                        {{ __('profile.cancel') }}
                    </button>
                    <button
                        type="submit"
                        form="payment-refund-form"
                        x-show="!refundSubmitted"
                        x-bind:disabled="refundSubmitting"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-500 dark:disabled:bg-gray-700 dark:disabled:text-gray-400"
                    >
                        <x-menu.icon name="paper-airplane" class="h-4 w-4" aria-hidden="true" />
                        <span x-show="!refundSubmitting">{{ __('billing.refund_request.modal.submit') }}</span>
                        <span x-show="refundSubmitting">{{ __('billing.refund_request.modal.sending') }}</span>
                    </button>
                    <button
                        type="button"
                        x-show="refundSubmitted"
                        x-on:click="closeRefund()"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600"
                    >
                        <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                        {{ __('navigation.close') }}
                    </button>
                </x-slot:actions>
            </x-ui.confirm-modal>
        @endif
    </div>

    <x-billing.checkout-modal />
@endsection
