@php
    $opensOnLoad = $opensOnLoad ?? false;
    $selectedPlanCode = old('plan_code', $selectedPlan?->code);
    $selectedMethod = old('payment_method', $selectedProvider);
    $planPayload = $plans->map(fn ($plan): array => [
        'code' => $plan->code,
        'name' => $plan->name,
        'price_minor' => (int) $plan->price_minor,
        'proration_credit_minor' => (int) ($prorationByPlan[$plan->code] ?? 0),
        'provider_markup_minor' => array_map('intval', $providerMarkupByPlan[$plan->code] ?? []),
        'rail_prices' => $railPricesByPlan[$plan->code] ?? [],
        'currency' => $plan->currency,
        'billing_period' => $plan->billing_period,
        'period_label' => __('pricing.period_badges.'.$plan->billing_period),
        'duration_months' => (int) $plan->duration_months,
        'features' => $plan->catalogFeatures()
            ->flatMap(function ($feature) use ($plan): array {
                $rows = [[
                    'key' => $feature->feature_key,
                    'unlimited' => (bool) $feature->unlimited,
                    'label' => \App\Support\PlanFeatureCopy::label($feature, $plan->code),
                ]];
                $detail = \App\Support\PlanFeatureCopy::detail($feature, $plan->code);

                if ($detail !== null) {
                    $rows[] = ['key' => $feature->feature_key.'_detail', 'unlimited' => false, 'label' => $detail];
                }

                return $rows;
            })
            ->values(),
    ])->values();
    $logoSizes = [
        'images/payments/paynet.svg' => [942, 272],
        'images/payments/click.svg' => [806, 204],
        'images/payments/uzcard-humo.webp' => [384, 164],
        'images/payments/lemon-squeezy.png' => [320, 320],
    ];
    // Explicit allow-list: expose only the provider fields the checkout UI needs.
    // Never spread the whole provider array into the page — that would leak any
    // future non-display field (merchant ids, keys, secrets) added to
    // providerOptions() straight into the client-side x-data payload.
    $providerPayload = collect($providers)->map(fn (array $provider): array => [
        'code' => $provider['code'] ?? '',
        'title' => $provider['title'] ?? '',
        'description' => $provider['description'] ?? '',
        'caption' => $provider['caption'] ?? '',
        // An unreadable flag counts as renewing: the page may never deny an automatic
        // charge it cannot rule out.
        'renews' => (bool) ($provider['renews'] ?? true),
        'logoUrl' => isset($provider['logo']) && $provider['logo'] ? asset($provider['logo']) : null,
        'logoWidth' => $logoSizes[$provider['logo'] ?? ''][0] ?? null,
        'logoHeight' => $logoSizes[$provider['logo'] ?? ''][1] ?? null,
    ])->values();
    $offerUrl = route('legal.offer', ['locale' => app()->getLocale()]);
    // Escape the sentence first, then splice in the anchor: only markup this file
    // owns is ever unescaped.
    $renewalTermsLabel = str_replace(
        ':offer',
        '<a href="'.e($offerUrl).'" target="_blank" rel="noopener" class="font-semibold text-brand-600 underline underline-offset-2 hover:text-brand-700 dark:text-brand-300 dark:hover:text-brand-200">'.e(__('billing.renewal_terms_offer')).'</a>',
        e(__('billing.renewal_terms_accept')),
    );
    $paymentsUrl = \App\Support\Localization::path('/payments');
    $providerSubscriptionActiveText = __('billing.errors.provider_subscription_active', ['link' => __('billing.history_title')]);
    $providerSubscriptionActiveLabel = str_replace(
        ':link',
        '<a href="'.e($paymentsUrl).'" class="font-semibold underline underline-offset-2">'.e(__('billing.history_title')).'</a>',
        e(__('billing.errors.provider_subscription_active')),
    );
@endphp

<div
    class="checkout-panel checkout-panel--modal"
    x-data="billingCheckout({
        plans: @js($planPayload),
        providers: @js($providerPayload),
        initialPlan: @js($selectedPlanCode),
        initialProvider: @js($selectedMethod),
        quoteUrl: @js(route('checkout.promo', ['locale' => app()->getLocale()])),
        holdUrl: @js(route('checkout.hold', ['locale' => app()->getLocale()])),
        holdRestartUrl: @js(route('checkout.hold.restart', ['locale' => app()->getLocale()])),
        serverTime: @js(now()->getTimestampMs()),
        serverQuote: @js($serverQuote ?? null),
        startsHoldOnLoad: @js($opensOnLoad && ($premiumOffer ?? null) === null),
        offerBound: @js(($premiumOffer ?? null) !== null),
        checkoutUrl: @js(route('checkout.store', ['locale' => app()->getLocale()])),
        paymentsUrl: @js($paymentsUrl),
        signInUrl: @js(route('checkout.index', ['locale' => app()->getLocale()])),
        csrfToken: @js(csrf_token()),
        accountMarker: @js($accountMarker ?? null),
        currencyLabels: @js([
            'UZS' => \App\Support\Money::currencyLabel('UZS'),
            'USD' => \App\Support\Money::currencyLabel('USD'),
        ]),
        {{-- A fetched body was already counted by the endpoint that rendered it, so only an
             inlined dialog still beacons its own open. --}}
        viewedUrl: @js($opensOnLoad ? null : route('checkout.viewed', ['locale' => app()->getLocale()])),
        resumeUrl: @js(route('checkout.resume', ['locale' => app()->getLocale()])),
        pending: @js($pendingPayment ?? null),
        openCharge: @js((bool) ($openCharge ?? null)),
        recurringEnabled: @js((bool) ($recurringEnabled ?? false)),
        providerSubscriptionRenewing: @js((bool) ($providerSubscriptionRenewing ?? false)),
        cardRequestUrl: @js(route('checkout.card.request', ['locale' => app()->getLocale()])),
        cardVerifyUrl: @js(route('checkout.card.verify', ['locale' => app()->getLocale()])),
        texts: {
            promoRequired: @js(__('billing.promo_required')),
            promoSuccess: @js(__('billing.promo_success')),
            genericError: @js(__('billing.errors.payment_unavailable')),
            noAnswer: @js(__('billing.errors.no_answer')),
            signedOut: @js(__('billing.errors.signed_out')),
            accountChanged: @js(__('billing.errors.account_changed')),
            amountChanged: @js(__('billing.errors.amount_changed')),
            processing: @js(__('billing.messages.payment_processing')),
            clickOpening: @js(__('billing.click_card_opening')),
            clickScriptMissing: @js(__('billing.click_card_script_missing')),
            clickCancelled: @js(__('billing.click_card_cancelled')),
            promoLength: @js(__('billing.errors.promo_length')),
            oneTimeShort: @js(__('billing.one_time_short')),
            autoRenewNotice: @js(__('billing.auto_renew_notice')),
            recurringNotice: @js(__('billing.recurring_notice')),
            payButton: @js(__('billing.pay_button')),
            payButtonAmount: @js(__('billing.pay_button_amount')),
            discount: @js(__('billing.discount')),
            prorationCredit: @js(__('billing.proration_credit')),
            campaignBadge: @js(__('billing.campaign.badge')),
            campaignCountdown: @js(__('billing.campaign.countdown')),
            campaignLapsed: @js(__('billing.campaign.lapsed')),
            campaignRestored: @js(__('billing.campaign.restored')),
            campaignPromoSuperseded: @js(__('billing.campaign.promo_superseded')),
            campaignUnavailable: @js(__('billing.campaign.unavailable')),
            campaignAmountUnknown: @js(__('billing.campaign.amount_unknown')),
            perMonthSuffix: @js(__('billing.per_month_suffix')),
            cardInvalidNumber: @js(__('billing.card.invalid_number')),
            cardInvalidExpiry: @js(__('billing.card.invalid_expiry')),
            renewalTermsRequired: @js(__('billing.errors.renewal_terms_required')),
            providerSubscriptionActive: @js($providerSubscriptionActiveText),
        },
    })"
    @checkout:open.window="openedFor($event.detail?.plan)"
    @keydown.enter.capture="if ($event.repeat) { $event.preventDefault(); $event.stopPropagation(); }"
    @pointerdown.window.capture="notePress($event)"
    @pointercancel.window.capture="press = null"
    @input.capture="if (!['checkbox', 'radio'].includes($event.target.type)) press = null"
    @click.capture="dropStrayPress($event)"
>
    <div class="checkout-panel__main">
        <p x-show="currentPlan" class="checkout-brief">
            <span class="checkout-brief__plan">
                <x-menu.icon name="crown" class="h-4 w-4 shrink-0" aria-hidden="true" />
                <span class="min-w-0" x-text="currentPlan?.name || '—'"></span>
            </span>
            <span class="checkout-brief__total">
                {{ __('billing.total') }}:
                <strong><span x-show="totalKnown" x-text="priceText(totalAmount)"></span><span x-show="!totalKnown" x-cloak><span class="sr-only">{{ __('billing.campaign.amount_unknown') }}</span><span aria-hidden="true">&mdash;</span></span></strong>
            </span>
        </p>

        <section x-show="pendingVisible" x-cloak class="checkout-pending">
            <div class="checkout-pending__copy">
                <p class="checkout-pending__title">
                    <x-menu.icon name="clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    <span x-show="!pendingExpired">{{ __('billing.pending_payment_title') }}</span>
                    <span x-show="pendingExpired" x-cloak>{{ __('billing.pending_payment_expired') }}</span>
                </p>
                <p class="checkout-pending__text" aria-live="polite">
                    <span x-text="pendingSummary"></span>
                </p>
                <p x-show="!pendingExpired" class="checkout-pending__timer">
                    {{ __('billing.pending_payment_time_left') }} <strong aria-hidden="true" x-text="pendingCountdown"></strong>
                </p>
            </div>
            <div class="checkout-pending__actions">
                <button type="button" x-show="!pendingExpired" @click="resumePending()" :disabled="busy" :aria-disabled="paymentHeld" class="checkout-primary-button checkout-pending__continue">
                    <span x-show="!resuming">{{ __('billing.pending_payment_continue') }}</span>
                    <span x-show="resuming" x-cloak>{{ __('billing.processing') }}</span>
                </button>
                <button type="button" @click="pendingDismissed = true; focusMethod()" class="checkout-ghost-button">{{ __('billing.pending_payment_dismiss') }}</button>
            </div>
        </section>

        @if ($openCharge ?? null)
            <section class="checkout-pending">
                <div class="checkout-pending__copy">
                    <p class="checkout-pending__title">
                        <x-menu.icon name="clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        <span>{{ __('billing.result.pending.title') }}</span>
                    </p>
                    <p class="checkout-pending__text">{{ $openCharge['summary'] }}</p>
                    <p class="checkout-pending__text">{{ __('billing.open_charge_text') }}</p>
                </div>
                <div class="checkout-pending__actions">
                    <a href="{{ $openCharge['url'] }}" class="checkout-primary-button checkout-pending__continue">
                        <x-menu.icon name="arrow-right" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        {{ __('billing.open_charge_link') }}
                    </a>
                </div>
            </section>
        @endif

        @if ($lastPayment ?? null)
            <section class="checkout-pending checkout-pending--paid">
                <div class="checkout-pending__copy">
                    <p class="checkout-pending__title">
                        <x-menu.icon name="check" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        <span>{{ __('billing.last_payment_title') }}</span>
                    </p>
                    <p class="checkout-pending__text">{{ $lastPayment }}</p>
                    <p class="checkout-pending__text">{{ __('billing.last_payment_next') }}</p>
                </div>
                <div class="checkout-pending__actions">
                    <a href="{{ $paymentsUrl }}" class="checkout-ghost-button">
                        <x-menu.icon name="clipboard-list" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        {{ __('billing.history_title') }}
                    </a>
                </div>
            </section>
        @endif

        @if ($plans->isEmpty())
            <section class="checkout-block">
                <div class="dashboard-empty-state">
                    <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                        <x-menu.icon name="credit-card" class="h-8 w-8" aria-hidden="true" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('pricing.empty_title') }}</h2>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('pricing.empty_description') }}</p>
                </div>
            </section>
        @endif

        <section class="checkout-block">
            <fieldset class="min-w-0">
                <legend class="checkout-section-title">{{ __('billing.select_method') }}</legend>
                <div class="checkout-method-list">
                    <template x-for="provider in providers" :key="provider.code">
                        <label class="checkout-method">
                            <input type="radio" name="payment_method" :value="provider.code" class="peer sr-only" x-model="selectedProvider" :disabled="busy" data-checkout-focus :aria-describedby="'pm-desc-' + provider.code">
                            <span class="checkout-method__inner">
                                <span class="checkout-method__media">
                                    <img x-show="provider.logoUrl" :src="provider.logoUrl" :alt="provider.title" :width="provider.logoWidth" :height="provider.logoHeight" class="max-h-7 max-w-full object-contain">
                                </span>
                                <span class="checkout-method__copy">
                                    <span class="checkout-method__title" x-text="provider.title"></span>
                                    <span :id="'pm-desc-' + provider.code" class="checkout-method__desc" x-text="provider.description"></span>
                                    <span x-show="provider.caption" x-cloak class="checkout-method__caption" x-text="provider.caption"></span>
                                </span>
                                <span class="checkout-method__radio" aria-hidden="true"></span>
                            </span>
                        </label>
                    </template>
                </div>
            </fieldset>
            @error('payment_method')
                <p class="mt-2 flex items-start gap-1.5 text-sm text-error-700 dark:text-error-400" role="alert">
                    <x-menu.icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                    <span class="min-w-0">{{ $message }}</span>
                </p>
            @enderror

            <p class="checkout-trust">
                <x-menu.icon name="lock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                <span>{{ __('billing.security_ssl') }}</span>
            </p>
        </section>
    </div>

    <aside class="checkout-panel__aside">
        <h2 class="checkout-section-title">{{ __('billing.summary') }}</h2>

        <form method="POST" action="{{ route('checkout.store', ['locale' => app()->getLocale()]) }}" class="checkout-order" @submit.prevent="submit">
            @csrf
            <input type="hidden" name="plan_code" x-model="selectedPlan">
            <input type="hidden" name="payment_method" x-model="selectedProvider">

            <div class="checkout-plan-card">
                <span class="checkout-plan-card__icon" aria-hidden="true">
                    <x-menu.icon name="crown" class="h-6 w-6" aria-hidden="true" />
                </span>
                <span class="checkout-plan-card__copy">
                    <span class="checkout-plan-card__name" x-text="currentPlan?.name || '—'"></span>
                    <span class="checkout-plan-card__period" x-text="currentPlan?.period_label || ''"></span>
                </span>
                <x-menu.icon name="crown" class="checkout-plan-card__mark" aria-hidden="true" />
            </div>

            {{-- An offer's reduction does price a renewing rail, and every renewal with it, so the
                 note that says the opposite is for an ordinary order only. --}}
            <p x-show="selectedProviderRenews && !offerBound" x-cloak class="checkout-inline-note">
                <x-menu.icon name="info" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                {{ __('billing.promo_unavailable_recurring') }}
            </p>
            <p x-show="selectedProviderRenews && offerBound" x-cloak class="checkout-inline-note">
                <x-menu.icon name="info" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                {{ __('billing.offer_price_recurs') }}
            </p>

            <div class="checkout-promo" x-show="!selectedProviderRenews" x-cloak>
                <button
                    type="button"
                    class="checkout-promo__toggle"
                    @click="togglePromo()"
                    aria-controls="checkout-promo-fields"
                    :aria-expanded="promoEnabled ? 'true' : 'false'"
                >
                    <span class="checkout-promo__icon" aria-hidden="true">
                        <x-menu.icon name="tag" class="h-4 w-4" aria-hidden="true" />
                    </span>
                    <span class="checkout-promo__label">{{ __('billing.have_promo') }}</span>
                    <span class="checkout-promo__chevron" :class="promoEnabled ? 'checkout-promo__chevron--open' : ''" aria-hidden="true">
                        <x-menu.icon name="chevron-down" class="h-4 w-4" aria-hidden="true" />
                    </span>
                </button>

                <div id="checkout-promo-fields" x-show="promoEnabled" x-cloak class="checkout-promo__fields">
                    <label for="checkout-promo" class="sr-only">{{ __('billing.promo_code') }}</label>
                    <div class="flex flex-wrap items-stretch gap-2 sm:flex-nowrap">
                        <input
                            id="checkout-promo"
                            name="promo_code"
                            x-model="promoCode"
                            @input="promoCode = normalizePromoCode($event.target.value); markPromoDirty()"
                            @keydown.enter.prevent="$refs.promoButton.click()"
                            maxlength="15"
                            autocomplete="off"
                            autocapitalize="characters"
                            spellcheck="false"
                            :aria-invalid="promoError ? 'true' : 'false'"
                            aria-describedby="checkout-promo-msg"
                            class="checkout-promo__input"
                            placeholder="{{ __('billing.promo_placeholder') }}"
                        >
                        <button type="button" x-ref="promoButton" class="checkout-promo__apply" @click="checkPromo" :disabled="busy || checkingPromo || !promoCode.trim()" aria-label="{{ __('billing.apply_promo') }}">
                            <span x-show="!checkingPromo" class="inline-flex flex-wrap items-center justify-center gap-x-1.5"><x-menu.icon name="check" class="h-4 w-4 shrink-0" aria-hidden="true" /><span>{{ __('billing.apply_promo') }}</span></span>
                            <span x-show="checkingPromo">{{ __('billing.checking') }}</span>
                        </button>
                    </div>
                    <p id="checkout-promo-msg" x-show="promoMessage" x-cloak aria-live="polite" class="mt-2 text-sm" :class="promoOk ? 'text-success-700 dark:text-success-400' : (promoError ? 'text-error-700 dark:text-error-400' : 'text-gray-500 dark:text-gray-400')" x-text="promoMessage"></p>
                </div>
            </div>

            <div class="checkout-lines">
                <div class="checkout-line">
                    <span class="checkout-line__label">{{ __('billing.plan') }}</span>
                    <span class="checkout-line__amounts">
                        <span class="checkout-line__value" :class="campaignActive ? 'checkout-line__value--struck' : ''"><span x-text="formatMoney(planBaseAmount)"></span> <span x-text="currencyLabel"></span></span>
                        <span x-show="campaignActive" x-cloak class="checkout-campaign__pill" x-text="campaignBadgeLabel"></span>
                    </span>
                </div>
                <div x-show="providerMarkupAmount > 0" x-cloak class="checkout-line">
                    <span class="checkout-line__label" x-text="selectedProvider === 'lemon_squeezy' ? @js(__('billing.provider_service_fee_international')) : @js(__('billing.provider_service_fee'))">{{ __('billing.provider_service_fee') }}</span>
                    <span class="checkout-line__value">+<span x-text="formatMoney(providerMarkupAmount)"></span> <span x-text="currencyLabel"></span></span>
                </div>
                <div x-show="campaignDiscountAmount > 0" x-cloak class="checkout-line checkout-line--save">
                    <span class="checkout-line__label">{{ __('billing.discount') }}</span>
                    <span class="checkout-line__value">−<span x-text="formatMoney(campaignDiscountAmount)"></span> <span x-text="currencyLabel"></span></span>
                </div>
                <div x-show="discountAmount > 0" x-cloak class="checkout-line checkout-line--save">
                    <span class="checkout-line__label" x-text="promoLabel"></span>
                    <span class="checkout-line__value">−<span x-text="formatMoney(discountAmount)"></span> <span x-text="currencyLabel"></span></span>
                </div>
                <div x-show="prorationCreditAmount > 0" x-cloak class="checkout-line checkout-line--save">
                    <span class="checkout-line__label">{{ __('billing.proration_credit') }}</span>
                    <span class="checkout-line__value">−<span x-text="formatMoney(prorationCreditAmount)"></span> <span x-text="currencyLabel"></span></span>
                </div>
            </div>

            <section
                x-show="campaignActive || campaignLapsedVisible || campaignRetryVisible"
                x-cloak
                class="checkout-campaign"
            >
                <p x-show="campaignActive" class="checkout-campaign__timer">
                    <x-menu.icon name="clock" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span class="min-w-0"><span x-text="campaignCountdownParts[0]"></span><strong aria-hidden="true" x-text="campaignCountdown"></strong><span x-text="campaignCountdownParts[1]"></span></span>
                </p>
                <div x-show="campaignLapsedVisible && !campaignRetryVisible" x-cloak class="checkout-campaign__actions">
                    <p class="checkout-campaign__lapsed">
                        <x-menu.icon name="info" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ __('billing.campaign.lapsed') }}</span>
                    </p>
                    <button type="button" @click="restartCampaign()" :disabled="restartingCampaign" class="checkout-ghost-button checkout-campaign__restart">
                        <span x-show="!restartingCampaign" class="inline-flex items-center gap-1.5"><x-menu.icon name="tag" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />{{ __('billing.campaign.restart') }}</span>
                        <span x-show="restartingCampaign" x-cloak>{{ __('billing.campaign.restarting') }}</span>
                    </button>
                </div>
                <div x-show="campaignRetryVisible" x-cloak class="checkout-campaign__actions">
                    <p class="checkout-campaign__lapsed">
                        <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ __('billing.campaign.unavailable') }}</span>
                    </p>
                    <button type="button" @click="refreshCampaign()" class="checkout-ghost-button">{{ __('billing.campaign.retry') }}</button>
                </div>
            </section>
            <p class="sr-only" aria-live="polite" x-text="campaignAnnouncement"></p>

            <div class="checkout-total">
                <span class="checkout-total__label">{{ __('billing.total_due') }}</span>
                <span class="checkout-total__value"><span x-show="totalKnown"><span x-text="formatMoney(totalAmount)"></span> <span x-text="currencyLabel"></span></span><span x-show="!totalKnown" x-cloak><span class="sr-only">{{ __('billing.campaign.amount_unknown') }}</span><span aria-hidden="true">&mdash;</span></span></span>
            </div>

            <label x-show="selectedProviderRenews" x-cloak class="checkout-consent">
                <input
                    type="checkbox"
                    name="accept_renewal_terms"
                    value="1"
                    x-model="acceptRenewalTerms"
                    x-ref="renewalTerms"
                    :aria-invalid="renewalTermsRefused ? 'true' : 'false'"
                    aria-describedby="checkout-renewal-terms-error"
                    class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300 text-brand-500 focus:ring-brand-500/30 dark:border-gray-700"
                >
                <span class="min-w-0">
                    <span class="flex items-start gap-1.5 text-xs leading-5 text-gray-600 dark:text-gray-300">
                        <x-menu.icon name="refresh" class="mt-0.5 h-3.5 w-3.5 shrink-0 text-brand-500" aria-hidden="true" />
                        <span class="min-w-0">{!! $renewalTermsLabel !!}</span>
                    </span>
                    <span
                        id="checkout-renewal-terms-error"
                        role="alert"
                        x-show="renewalTermsRefused"
                        x-cloak
                        class="mt-1.5 flex items-start gap-1.5 text-xs leading-5 text-error-700 dark:text-error-400"
                    >
                        <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ __('billing.errors.renewal_terms_required') }}</span>
                    </span>
                </span>
            </label>

            {{-- Click card-token flow: card entry → SMS OTP → charge. It replaces the pay
                 button, because in this state its own button is the action. --}}
            <div x-show="showCardForm" x-cloak class="checkout-card-form">
                <div class="flex items-center gap-2 text-sm font-semibold text-gray-900 dark:text-white">
                    <x-menu.icon name="credit-card" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                    {{ __('billing.card.title') }}
                </div>
                <p class="mt-1 flex items-start gap-1.5 text-xs leading-5 [overflow-wrap:anywhere] text-gray-500 dark:text-gray-400">
                    <x-menu.icon name="lock" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    {{ __('billing.card.subtitle') }}
                </p>

                <div x-show="cardStep === 'idle'" class="mt-4 space-y-3">
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="min-w-[min(100%,13.75rem)] flex-1 sm:min-w-[7rem]">
                            <label for="card-number" class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('billing.card.number') }}</label>
                            <input id="card-number" x-model="cardNumber" :aria-invalid="cardErrorField === 'card_number' ? 'true' : 'false'" :aria-describedby="cardErrorField === 'card_number' ? 'checkout-card-error' : false" @input="cardNumber = formatCardNumber($event.target.value)" @keydown.enter.prevent="$refs.cardButton.click()" :readonly="cardLoading" inputmode="numeric" autocomplete="cc-number" maxlength="19" placeholder="8600 0000 0000 0000" class="h-11 w-full rounded-[10px] border border-gray-200 bg-white px-[min(0.75rem,3vw)] text-[length:min(1rem,max(16px,4.3vw))] tracking-normal max-2xsm:px-2 max-2xsm:tracking-tight text-gray-900 outline-none transition focus:border-brand-400 focus:ring-2 focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-900 dark:text-white lg:text-sm">
                        </div>
                        <div class="w-[6.75rem] max-w-full shrink-0">
                            <label for="card-expiry" class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('billing.card.expiry') }}</label>
                            <input id="card-expiry" x-model="cardExpiry" :aria-invalid="cardErrorField === 'expire_date' ? 'true' : 'false'" :aria-describedby="cardErrorField === 'expire_date' ? 'checkout-card-error' : false" @input="cardExpiry = formatExpiry($event.target.value)" @keydown.enter.prevent="$refs.cardButton.click()" :readonly="cardLoading" inputmode="numeric" autocomplete="cc-exp" maxlength="7" placeholder="{{ __('billing.card.expiry_placeholder') }}" class="h-11 w-full rounded-[10px] border border-gray-200 bg-white px-3 text-base tracking-wide text-gray-900 outline-none transition focus:border-brand-400 focus:ring-2 focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-900 dark:text-white lg:text-sm">
                        </div>
                    </div>

                    <button type="button" x-ref="cardButton" @click="requestCard()" :disabled="cardLoading || restartingCampaign || !totalKnown" :aria-disabled="paymentHeld" :class="noticeLeads && 'checkout-primary-button--quiet'" class="checkout-primary-button">
                        <span x-show="!cardLoading" class="inline-flex flex-wrap items-center justify-center gap-x-2"><x-menu.icon name="lock" class="h-4 w-4" aria-hidden="true" />{{ __('billing.card.connect') }}</span>
                        <span x-show="cardLoading">{{ __('billing.processing') }}</span>
                    </button>
                </div>

                <div x-show="cardStep === 'otp'" x-cloak class="mt-4 space-y-3">
                    <p class="text-sm text-gray-600 dark:text-gray-300" aria-live="polite">
                        <span x-show="!codeResent">{{ __('billing.card.otp_sent') }}</span>
                        <span x-show="codeResent" x-cloak>{{ __('billing.card.code_resent') }}</span>
                    </p>
                    <p x-show="cardMasked" x-cloak class="flex flex-wrap items-center gap-1.5 text-sm text-gray-600 dark:text-gray-300">
                        <x-menu.icon name="credit-card" class="h-4 w-4 shrink-0 text-brand-500" aria-hidden="true" />
                        {{ __('billing.card.otp_card') }} <span class="min-w-0 break-all font-semibold" x-text="cardMasked"></span>
                    </p>
                    <div>
                        <label for="card-otp" class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('billing.card.otp_label') }}</label>
                        <input id="card-otp" x-model="smsCode" :aria-invalid="cardErrorField === 'sms_code' ? 'true' : 'false'" :aria-describedby="cardErrorField === 'sms_code' ? 'checkout-card-error' : false" @input="smsCode = $event.target.value.replace(/\D/g, '').slice(0, 8)" @keydown.enter.prevent="$refs.codeButton.click()" inputmode="numeric" autocomplete="one-time-code" maxlength="8" placeholder="——————" class="h-11 w-full rounded-[10px] border border-gray-200 bg-white px-3 text-center text-lg font-semibold tracking-[0.4em] text-gray-900 outline-none transition focus:border-brand-400 focus:ring-2 focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-900 dark:text-white">
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" x-ref="codeButton" @click="verifyCard()" :disabled="cardLoading || restartingCampaign || smsCode.length < 4 || !totalKnown" :aria-disabled="paymentHeld" :class="noticeLeads && 'checkout-primary-button--quiet'" class="checkout-primary-button flex-1">
                            <span x-show="!cardLoading" class="inline-flex flex-wrap items-center justify-center gap-x-2"><x-menu.icon name="check" class="h-4 w-4 shrink-0" aria-hidden="true" /><span class="flex-1" x-text="payButtonLabel"></span></span>
                            <span x-show="cardLoading">{{ __('billing.processing') }}</span>
                        </button>
                        <button type="button" @click="leaveCodeStep(); focusOn('#card-number')" class="checkout-ghost-button">{{ __('billing.card.back') }}</button>
                    </div>
                    <button type="button" @click="requestCard()" :disabled="cardLoading || restartingCampaign || codeWaitSeconds > 0 || !totalKnown" :aria-disabled="paymentHeld" class="checkout-ghost-button flex-wrap">
                        <x-menu.icon name="refresh" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        {{ __('billing.card.resend') }}
                        <span x-show="codeWaitSeconds > 0" x-cloak class="shrink-0 tabular-nums" x-text="codeWaitLabel"></span>
                    </button>
                </div>

                <p id="checkout-card-error" x-show="cardError" x-cloak aria-live="assertive" class="mt-2 flex items-start gap-1.5 text-sm text-error-700 dark:text-error-400">
                    <x-menu.icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                    <span class="min-w-0" x-text="cardError"></span>
                </p>
            </div>

            <div x-show="!showCardForm" class="checkout-action" :class="canSubmit ? '' : 'cursor-not-allowed'" @click="markSubmitAttempt()">
                <button type="submit" :class="noticeLeads && 'checkout-primary-button--quiet'" class="checkout-primary-button checkout-primary-button--pay" :disabled="!canSubmit" :aria-disabled="paymentHeld">
                    <x-menu.icon name="credit-card" class="h-5 w-5 shrink-0" aria-hidden="true" />
                    <span x-show="!submitting" x-text="payButtonLabel"></span>
                    <span x-show="submitting">{{ __('billing.processing') }}</span>
                    <x-menu.icon name="arrow-right" class="checkout-primary-button__arrow h-5 w-5 shrink-0" aria-hidden="true" />
                </button>
            </div>

            <div role="alert" class="mt-3 space-y-2" x-show="formError || providerSubscriptionRenewing" x-cloak>
                <p x-show="formError && !formErrorLinksToPayments" class="flex items-start gap-1.5 text-xs leading-5 text-error-700 dark:text-error-400">
                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span class="min-w-0" x-text="formMessage"></span>
                </p>
                <p x-show="formErrorLinksToPayments || providerSubscriptionRenewing" x-cloak class="flex items-start gap-1.5 text-xs leading-5 text-error-700 dark:text-error-400">
                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span class="min-w-0">{!! $providerSubscriptionActiveLabel !!}</span>
                </p>
            </div>
            <div role="alert" x-show="notice" x-cloak class="mt-3 space-y-2" data-checkout-notice>
                <p class="flex items-start gap-1.5 text-sm text-error-700 dark:text-error-400">
                    <x-menu.icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                    <span x-show="notice === 'signed_out'" class="min-w-0">{{ __('billing.errors.signed_out') }}</span>
                    <span x-show="notice === 'charge_unknown'" class="min-w-0">{{ __('billing.errors.charge_unknown') }}</span>
                    <span x-show="notice === 'account_changed'" class="min-w-0">{{ __('billing.errors.account_changed') }}</span>
                </p>
                <a x-show="notice === 'signed_out'" :href="signInHref" class="checkout-primary-button">
                    <x-menu.icon name="login" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ __('auth.sign_in') }}
                </a>
                <a x-show="notice === 'charge_unknown'" href="{{ $paymentsUrl }}" class="checkout-primary-button">
                    <x-menu.icon name="clipboard-list" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ __('billing.history_title') }}
                </a>
                <button type="button" x-show="notice === 'account_changed'" @click="reloadPanel(selectedPlan, true)" class="checkout-ghost-button">
                    <x-menu.icon name="refresh" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ __('billing.reload_window') }}
                </button>
            </div>
            <p class="sr-only" aria-live="assertive" x-text="submitting ? @js(__('billing.processing')) : ''"></p>

            <p x-show="billingNotice" class="checkout-footnote">
                <x-menu.icon name="info" class="h-4 w-4 shrink-0" aria-hidden="true" />
                <span class="min-w-0">
                    <span x-text="billingNotice"></span>
                    <span x-show="!selectedProviderRenews" x-cloak>
                        <span aria-hidden="true"> · </span>
                        <a href="{{ $offerUrl }}" target="_blank" rel="noopener" class="checkout-footnote__link">{{ __('billing.renewal_terms_offer') }}</a>
                    </span>
                </span>
            </p>
        </form>
    </aside>

</div>
