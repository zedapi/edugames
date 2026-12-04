@php
    $context = $context ?? 'page';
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
    class="checkout-panel checkout-panel--{{ $context }}"
    x-data="billingCheckout({
        plans: @js($planPayload),
        providers: @js($providerPayload),
        initialPlan: @js($selectedPlanCode),
        initialProvider: @js($selectedMethod),
        quoteUrl: @js(route('checkout.promo', ['locale' => app()->getLocale()])),
        holdUrl: @js(route('checkout.hold', ['locale' => app()->getLocale()])),
        holdRestartUrl: @js(route('checkout.hold.restart', ['locale' => app()->getLocale()])),
        serverQuote: @js($serverQuote ?? null),
        startsHoldOnLoad: @js($context === 'page' && ($premiumOffer ?? null) === null),
        offerBound: @js(($premiumOffer ?? null) !== null),
        checkoutUrl: @js(route('checkout.store', ['locale' => app()->getLocale()])),
        paymentsUrl: @js($paymentsUrl),
        csrfToken: @js(csrf_token()),
        currencyLabels: @js([
            'UZS' => \App\Support\Money::currencyLabel('UZS'),
            'USD' => \App\Support\Money::currencyLabel('USD'),
        ]),
        viewedUrl: @js($context === 'modal' ? route('checkout.viewed', ['locale' => app()->getLocale()]) : null),
        resumeUrl: @js(route('checkout.resume', ['locale' => app()->getLocale()])),
        pending: @js($pendingPayment ?? null),
        recurringEnabled: @js((bool) ($recurringEnabled ?? false)),
        providerSubscriptionRenewing: @js((bool) ($providerSubscriptionRenewing ?? false)),
        cardRequestUrl: @js(route('checkout.card.request', ['locale' => app()->getLocale()])),
        cardVerifyUrl: @js(route('checkout.card.verify', ['locale' => app()->getLocale()])),
        texts: {
            promoRequired: @js(__('billing.promo_required')),
            promoSuccess: @js(__('billing.promo_success')),
            genericError: @js(__('billing.errors.payment_unavailable')),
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
>
    <div class="checkout-panel__main">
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
                <button type="button" x-show="!pendingExpired" @click="resumePending()" :disabled="resuming" class="checkout-primary-button checkout-pending__continue">
                    <span x-show="!resuming">{{ __('billing.pending_payment_continue') }}</span>
                    <span x-show="resuming" x-cloak>{{ __('billing.processing') }}</span>
                </button>
                <button type="button" @click="pendingDismissed = true" class="checkout-ghost-button">{{ __('billing.pending_payment_dismiss') }}</button>
            </div>
        </section>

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
        @elseif ($context === 'page')
            <section class="checkout-block" x-data="{ showFeatures: false }">
                <div class="checkout-block__head">
                    <h2 class="checkout-section-title">{{ __('billing.selected_plan') }}</h2>
                    <a href="{{ \App\Support\Localization::path('/pricing') }}" class="checkout-ghost-button">
                        <x-menu.icon name="edit" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        {{ __('billing.change_plan') }}
                    </a>
                </div>

                <div class="checkout-plan">
                    <div class="checkout-plan__copy">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-lg font-semibold text-gray-950 dark:text-white" x-text="currentPlan?.name || '—'"></span>
                            <span class="checkout-plan__period">
                                <x-menu.icon name="clock" class="h-3.5 w-3.5" aria-hidden="true" />
                                <span x-text="currentPlan?.period_label || ''"></span>
                            </span>
                        </div>
                    </div>
                    <div class="checkout-plan__price">
                        <div class="text-2xl font-bold text-gray-950 dark:text-white"><span x-show="totalKnown"><span x-text="formatMoney(totalAmount)"></span> <span class="text-sm font-semibold"><span x-text="currencyLabel"></span></span></span><span x-show="!totalKnown" x-cloak><span class="sr-only">{{ __('billing.campaign.amount_unknown') }}</span><span aria-hidden="true">&mdash;</span></span></div>
                        <p x-show="totalKnown && Number(currentPlan?.duration_months || 0) > 1" x-cloak class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">≈ <span x-text="formatMoney(effectiveMonthly)"></span> <span x-text="currencyLabel"></span>{{ __('billing.per_month_suffix') }}</p>
                    </div>
                </div>

                <div class="mt-3">
                    <button type="button" @click="showFeatures = !showFeatures" x-bind:aria-expanded="showFeatures" class="inline-flex min-h-10 items-center gap-1.5 text-sm font-medium text-brand-600 transition hover:text-brand-700 dark:text-brand-300">
                        <span class="inline-flex transition" x-bind:class="showFeatures ? 'rotate-180' : ''">
                            <x-menu.icon name="chevron-down" class="h-4 w-4" aria-hidden="true" />
                        </span>
                        {{ __('billing.plan_includes') }}
                    </button>
                    <ul x-show="showFeatures" x-cloak class="mt-3 space-y-2 text-sm">
                        <template x-for="feature in currentPlanFeatures" :key="feature.key">
                            <li class="flex items-start gap-2 text-gray-700 dark:text-gray-300">
                                <span class="mt-1 h-2 w-2 shrink-0 rounded-full" :class="feature.unlimited ? 'bg-success-500' : 'bg-brand-500'"></span>
                                <span x-text="feature.label"></span>
                            </li>
                        </template>
                    </ul>
                </div>
            </section>
        @endif

        <section class="checkout-block">
            <fieldset class="min-w-0">
                <legend class="checkout-section-title">{{ __('billing.select_method') }}</legend>
                <div class="checkout-method-list">
                    <template x-for="provider in providers" :key="provider.code">
                        <label class="checkout-method">
                            <input type="radio" name="payment_method" :value="provider.code" class="peer sr-only" x-model="selectedProvider" data-checkout-focus :aria-describedby="'pm-desc-' + provider.code">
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
                <p class="mt-2 flex items-start gap-1.5 text-sm text-error-600 dark:text-error-400" role="alert">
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

            <p x-show="selectedProviderRenews" x-cloak class="checkout-inline-note">
                <x-menu.icon name="info" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                {{ __('billing.promo_unavailable_recurring') }}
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
                    <div class="flex items-stretch gap-2">
                        <input
                            id="checkout-promo"
                            name="promo_code"
                            x-model="promoCode"
                            @input="promoCode = normalizePromoCode($event.target.value); markPromoDirty()"
                            maxlength="15"
                            autocomplete="off"
                            autocapitalize="characters"
                            spellcheck="false"
                            :aria-invalid="promoError ? 'true' : 'false'"
                            aria-describedby="checkout-promo-msg"
                            class="checkout-promo__input"
                            placeholder="{{ __('billing.promo_placeholder') }}"
                        >
                        <button type="button" class="checkout-promo__apply" @click="checkPromo" :disabled="checkingPromo || !promoCode.trim()" aria-label="{{ __('billing.apply_promo') }}">
                            <span x-show="!checkingPromo" class="inline-flex items-center gap-1.5"><x-menu.icon name="check" class="h-4 w-4 shrink-0" aria-hidden="true" /><span class="hidden sm:inline">{{ __('billing.apply_promo') }}</span></span>
                            <span x-show="checkingPromo">{{ __('billing.checking') }}</span>
                        </button>
                    </div>
                    <p id="checkout-promo-msg" x-show="promoMessage" x-cloak aria-live="polite" class="mt-2 text-sm" :class="promoOk ? 'text-success-600 dark:text-success-400' : (promoError ? 'text-error-600 dark:text-error-400' : 'text-gray-500 dark:text-gray-400')" x-text="promoMessage"></p>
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
                        class="mt-1.5 flex items-start gap-1.5 text-xs leading-5 text-error-600 dark:text-error-400"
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
                <p class="mt-1 flex items-start gap-1.5 text-xs leading-5 text-gray-500 dark:text-gray-400">
                    <x-menu.icon name="lock" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    {{ __('billing.card.subtitle') }}
                </p>

                <div x-show="cardStep === 'idle'" class="mt-4 space-y-3">
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="min-w-[7rem] flex-1">
                            <label for="card-number" class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('billing.card.number') }}</label>
                            <input id="card-number" x-model="cardNumber" @input="cardNumber = formatCardNumber($event.target.value)" inputmode="numeric" autocomplete="cc-number" maxlength="19" placeholder="8600 0000 0000 0000" class="h-11 w-full rounded-[10px] border border-gray-200 bg-white px-3 text-sm tracking-wide text-gray-900 outline-none transition focus:border-brand-400 focus:ring-2 focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-900 dark:text-white">
                        </div>
                        <div class="w-[6.75rem] shrink-0">
                            <label for="card-expiry" class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('billing.card.expiry') }}</label>
                            <input id="card-expiry" x-model="cardExpiry" @input="cardExpiry = formatExpiry($event.target.value)" inputmode="numeric" autocomplete="cc-exp" maxlength="5" placeholder="{{ __('billing.card.expiry_placeholder') }}" class="h-11 w-full rounded-[10px] border border-gray-200 bg-white px-3 text-sm tracking-wide text-gray-900 outline-none transition focus:border-brand-400 focus:ring-2 focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-900 dark:text-white">
                        </div>
                    </div>

                    <button type="button" @click="requestCard()" :disabled="cardLoading || restartingCampaign || !totalKnown" class="checkout-primary-button">
                        <span x-show="!cardLoading" class="inline-flex items-center gap-2"><x-menu.icon name="lock" class="h-4 w-4" aria-hidden="true" />{{ __('billing.card.connect') }}</span>
                        <span x-show="cardLoading">{{ __('billing.processing') }}</span>
                    </button>
                </div>

                <div x-show="cardStep === 'otp'" x-cloak class="mt-4 space-y-3">
                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('billing.card.otp_sent') }} <span class="font-semibold" x-text="cardPhoneMasked"></span></p>
                    <p x-show="cardMasked" x-cloak class="flex items-center gap-1.5 text-sm text-gray-600 dark:text-gray-300">
                        <x-menu.icon name="credit-card" class="h-4 w-4 shrink-0 text-brand-500" aria-hidden="true" />
                        {{ __('billing.card.otp_card') }} <span class="font-semibold" x-text="cardMasked"></span>
                    </p>
                    <div>
                        <label for="card-otp" class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('billing.card.otp_label') }}</label>
                        <input id="card-otp" x-model="smsCode" @input="smsCode = $event.target.value.replace(/\D/g, '').slice(0, 8)" inputmode="numeric" autocomplete="one-time-code" maxlength="8" placeholder="——————" class="h-11 w-full rounded-[10px] border border-gray-200 bg-white px-3 text-center text-lg font-semibold tracking-[0.4em] text-gray-900 outline-none transition focus:border-brand-400 focus:ring-2 focus:ring-brand-500/15 dark:border-gray-700 dark:bg-gray-900 dark:text-white">
                    </div>
                    <div class="flex gap-2">
                        <button type="button" @click="verifyCard()" :disabled="cardLoading || restartingCampaign || smsCode.length < 4 || !totalKnown" class="checkout-primary-button flex-1">
                            <span x-show="!cardLoading" class="inline-flex items-center gap-2"><x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" /><span x-text="payButtonLabel"></span></span>
                            <span x-show="cardLoading">{{ __('billing.processing') }}</span>
                        </button>
                        <button type="button" @click="cardStep = 'idle'" class="checkout-ghost-button h-11">{{ __('billing.card.back') }}</button>
                    </div>
                </div>

                <p x-show="cardError" x-cloak aria-live="assertive" class="mt-2 flex items-start gap-1.5 text-sm text-error-600 dark:text-error-400">
                    <x-menu.icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                    <span class="min-w-0" x-text="cardError"></span>
                </p>
            </div>

            <div x-show="!showCardForm" class="checkout-action" :class="canSubmit ? '' : 'cursor-not-allowed'" @click="markSubmitAttempt()">
                <button type="submit" class="checkout-primary-button checkout-primary-button--pay" :disabled="!canSubmit">
                    <x-menu.icon name="credit-card" class="h-5 w-5 shrink-0" aria-hidden="true" />
                    <span x-show="!submitting" x-text="payButtonLabel"></span>
                    <span x-show="submitting">{{ __('billing.processing') }}</span>
                    <x-menu.icon name="arrow-right" class="checkout-primary-button__arrow h-5 w-5 shrink-0" aria-hidden="true" />
                </button>
            </div>

            <div role="alert" class="mt-3 space-y-2" x-show="formError || providerSubscriptionRenewing" x-cloak>
                <p x-show="formError && !formErrorLinksToPayments" class="flex items-start gap-1.5 text-xs leading-5 text-error-600 dark:text-error-400">
                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span class="min-w-0" x-text="formMessage"></span>
                </p>
                <p x-show="formErrorLinksToPayments || providerSubscriptionRenewing" x-cloak class="flex items-start gap-1.5 text-xs leading-5 text-error-600 dark:text-error-400">
                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span class="min-w-0">{!! $providerSubscriptionActiveLabel !!}</span>
                </p>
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

    @if ($context === 'page')
        {{-- Mobile sticky checkout bar. Sits ABOVE the global bottom nav and the cookie
             consent banner (offset by --app-bottom-nav-height and --app-cookie-consent-reserve,
             mirroring the .gg-submit-bar pattern) so the fixed bars never overlap;
             .checkout-panel--page reserves its height below xl. --}}
        <div x-show="!showCardForm" class="fixed inset-x-0 bottom-[calc(var(--app-bottom-nav-height,0px)+var(--app-cookie-consent-reserve,0px)+env(safe-area-inset-bottom))] z-40 border-t border-gray-200 bg-white/95 px-4 py-3 backdrop-blur-sm dark:border-gray-800 dark:bg-gray-900/95 print:hidden xl:hidden">
            <div class="mx-auto flex max-w-lg items-center gap-3">
                <div class="min-w-0">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('billing.total_due') }}</p>
                    <p class="truncate text-base font-bold text-gray-950 dark:text-white"><span x-show="totalKnown"><span x-text="formatMoney(totalAmount)"></span> <span x-text="currencyLabel"></span></span><span x-show="!totalKnown" x-cloak><span class="sr-only">{{ __('billing.campaign.amount_unknown') }}</span><span aria-hidden="true">&mdash;</span></span></p>
                </div>
                <div class="flex-1" :class="canSubmit ? '' : 'cursor-not-allowed'" @click="markSubmitAttempt()">
                    <button type="button" @click="submit()" :disabled="!canSubmit" class="checkout-primary-button">
                        <x-menu.icon name="credit-card" class="h-4 w-4" aria-hidden="true" />
                        <span x-show="!submitting">{{ __('billing.pay_button') }}</span>
                        <span x-show="submitting">{{ __('billing.processing') }}</span>
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>

@once
    @push('scripts')
        <script nonce="{{ $cspNonce }}">
            function billingCheckout(config) {
                return {
                    plans: config.plans,
                    providers: config.providers,
                    providerSubscriptionRenewing: Boolean(config.providerSubscriptionRenewing),
                    selectedPlan: config.initialPlan,
                    selectedProvider: config.initialProvider,
                    promoEnabled: false,
                    promoCode: '',
                    promoOk: false,
                    promoError: false,
                    promoMessage: '',
                    checkedPromoKey: '',
                    quote: null,
                    submitting: false,
                    checkingPromo: false,
                    formMessage: '',
                    formError: false,
                    cardStep: 'idle',
                    cardNumber: '',
                    cardExpiry: '',
                    smsCode: '',
                    acceptRenewalTerms: false,
                    submitAttempted: false,
                    cardMethodId: null,
                    cardPhoneMasked: '',
                    cardMasked: '',
                    cardLoading: false,
                    cardError: '',
                    campaign: config.serverQuote || null,
                    campaignZeroKey: '',
                    campaignErrorKey: '',
                    campaignSecondsLeft: 0,
                    campaignTimer: null,
                    campaignRequestId: 0,
                    restartingCampaign: false,
                    campaignRestoredKey: '',
                    get promoBlocksSubmit() {
                        if (this.selectedProviderRenews) return false;
                        if (!this.promoEnabled) return false;

                        return !this.promoCode.trim() || !this.promoOk || this.checkedPromoKey !== this.promoKey();
                    },
                    get renewalTermsBlocksSubmit() {
                        return this.selectedProviderRenews && !this.acceptRenewalTerms;
                    },
                    get renewalTermsRefused() {
                        return this.submitAttempted && this.renewalTermsBlocksSubmit;
                    },
                    get formErrorLinksToPayments() {
                        return this.formError && this.formMessage === config.texts.providerSubscriptionActive;
                    },
                    get canSubmit() {
                        return Boolean(this.selectedPlan && this.selectedProvider)
                            && this.totalKnown
                            && !this.submitting
                            && !this.checkingPromo
                            && !this.promoBlocksSubmit
                            && !this.restartingCampaign
                            && !this.renewalTermsBlocksSubmit;
                    },
                    get showCardForm() {
                        return Boolean(config.recurringEnabled) && this.selectedProvider === 'click_card';
                    },
                    get currentPlan() {
                        return this.plans.find((plan) => plan.code === this.selectedPlan) || this.plans[0] || null;
                    },
                    get currentProvider() {
                        return this.providers.find((provider) => provider.code === this.selectedProvider) || this.providers[0] || null;
                    },
                    get currentPlanFeatures() {
                        return this.currentPlan?.features || [];
                    },
                    get selectedProviderRenews() {
                        return Boolean(this.currentProvider?.renews);
                    },
                    get railPrice() {
                        const prices = this.currentPlan?.rail_prices || {};

                        return prices[this.currentProvider?.code] || null;
                    },
                    get railIsAbsolute() {
                        return Boolean(this.railPrice?.absolute);
                    },
                    get currentCurrency() {
                        return String(
                            this.quote?.currency || this.railPrice?.currency || this.currentPlan?.currency || 'UZS',
                        ).toUpperCase();
                    },
                    get currencyLabel() {
                        return config.currencyLabels?.[this.currentCurrency] || this.currentCurrency;
                    },
                    // An absolute price replaces the plan's base and the rail's delta, so the
                    // breakdown states that amount rather than a soum base under a dollar label.
                    // Every term of the breakdown comes from the quote the total comes from, in
                    // the order `totalAmount` reads them: a base or a markup taken from the
                    // catalog beside a server-quoted total makes the stated lines add up to a
                    // different amount than the one being charged.
                    get activeQuote() {
                        return this.quote || this.campaignQuote;
                    },
                    get planBaseAmount() {
                        if (this.railIsAbsolute) return Number(this.railPrice?.amount_minor || 0);

                        const quoted = Number(this.activeQuote?.base_amount_minor || 0);

                        return quoted > 0 ? quoted : Number(this.currentPlan?.price_minor || 0);
                    },
                    get providerMarkupAmount() {
                        if (this.railIsAbsolute) return 0;
                        if (this.activeQuote) return Number(this.activeQuote.provider_markup_amount_minor || 0);

                        return Number(this.currentPlan?.provider_markup_minor?.[this.currentProvider?.code] || 0);
                    },
                    get discountAmount() {
                        return Number(this.activeQuote?.discount_amount_minor || 0);
                    },
                    get prorationCreditAmount() {
                        if (this.selectedProviderRenews) return 0;
                        if (this.activeQuote) return Number(this.activeQuote.proration_credit_minor || 0);

                        return Number(this.currentPlan?.proration_credit_minor || 0);
                    },
                    get quoteKey() {
                        return `${this.selectedPlan}|${this.selectedProvider}`;
                    },
                    // The server quote for the selection the buyer currently has. Anything else is
                    // stale, and a stale quote would put one plan's amount over another's order.
                    get campaignQuote() {
                        return this.campaign && this.campaign.key === this.quoteKey ? this.campaign : null;
                    },
                    get campaignOffered() {
                        return Number(this.campaignQuote?.campaign_discount_minor || 0) > 0;
                    },
                    // The server decides whether the campaign applies; the countdown only renders
                    // the window it reported. A browser clock running ahead would otherwise send
                    // the list price back against a hold the server still honours, and every
                    // submit would be refused with 422.
                    get campaignActive() {
                        return this.campaignOffered;
                    },
                    // The server says whether this buyer's window closed, because the page cannot
                    // tell that apart from a rail the campaign never applied to. Without it the
                    // block would simply vanish and the total would rise unexplained.
                    get campaignLapsedVisible() {
                        return Boolean(this.campaignQuote?.campaign_lapsed);
                    },
                    get campaignDiscountAmount() {
                        return this.campaignActive ? Number(this.campaignQuote.campaign_discount_minor || 0) : 0;
                    },
                    get campaignBadgeLabel() {
                        return String(config.texts.campaignBadge || '')
                            .replace(':percent', String(Number(this.campaignQuote?.campaign_percent || 0)));
                    },
                    get campaignCountdown() {
                        const total = Math.max(0, this.campaignSecondsLeft);
                        const minutes = Math.floor(total / 60);
                        const seconds = total % 60;

                        return `${minutes}:${String(seconds).padStart(2, '0')}`;
                    },
                    // The words stay in the accessible tree and only the ticking digits leave it,
                    // which is what the pending block does: the whole sentence inside `aria-hidden`
                    // left a screen-reader buyer never told that the price expires.
                    get campaignCountdownParts() {
                        const raw = String(config.texts.campaignCountdown || '');
                        const at = raw.indexOf(':time');

                        return at === -1 ? [raw, ''] : [raw.slice(0, at), raw.slice(at + ':time'.length)];
                    },
                    // One live region, always in the document, whose text is swapped. A region
                    // revealed from `display: none` with static text announces nothing at all,
                    // which is why the closing window was silent for assistive technology.
                    get campaignAnnouncement() {
                        if (this.campaignRetryVisible) return String(config.texts.campaignUnavailable || '');
                        if (this.campaignLapsedVisible) return String(config.texts.campaignLapsed || '');

                        return this.campaignActive && this.campaignRestoredKey === this.quoteKey
                            ? String(config.texts.campaignRestored || '')
                            : '';
                    },
                    // The hold endpoint did not answer for this selection. The quote the page was
                    // rendered with carries no campaign, because rendering never opens a window,
                    // so requiring that quote to be absent hid the failure on the entry path and
                    // the reduction vanished with nothing said.
                    get campaignRetryVisible() {
                        return this.campaignErrorKey === this.quoteKey;
                    },
                    // Whether any server quote stands for the selection the buyer has. R-C.1
                    // forbids the fallback below reaching the screen: a dropped hold request used
                    // to raise the rendered total from the campaign price to the list price with
                    // nothing said, which is the shape QA-01 closed on the other path.
                    get totalKnown() {
                        return Boolean(this.quote) || Boolean(this.campaignQuote);
                    },
                    // One server quote decides the amount whenever a campaign is in play, and the
                    // submit carries it back so a window that lapsed in between is refused rather
                    // than charged at the list price.
                    get totalAmount() {
                        if (this.quote) return Number(this.quote.amount_after_minor || 0);
                        if (this.campaignQuote) return Number(this.campaignQuote.amount_after_minor || 0);

                        return Math.max(0, this.planBaseAmount + this.providerMarkupAmount - this.prorationCreditAmount);
                    },
                    // Soum keeps whole-unit rounding, which is what it has always shown; a
                    // currency that prints cents is rounded on minor units, because a $39.99
                    // annual plan is 3.33 a month and whole-unit rounding printed it as 3.
                    get effectiveMonthly() {
                        const months = Number(this.currentPlan?.duration_months || 1);

                        if (months <= 0) return this.totalAmount;

                        const monthly = this.totalAmount / months;
                        const scale = window.edugamesMoney.minorScale;

                        return this.currentCurrency === 'UZS'
                            ? Math.round(monthly / scale) * scale
                            : Math.round(monthly);
                    },
                    get billingNotice() {
                        const months = Number(this.currentPlan?.duration_months || 1);

                        // A renewing rail may never fall back to the one-time denial.
                        if (this.selectedProviderRenews) {
                            // No quote, no figure: the renewal sentence is a commitment, and the
                            // amount-free notice says the same thing without naming a price the
                            // server has not quoted.
                            if (!this.totalKnown) {
                                return String(config.texts.autoRenewNotice || '').replace(':months', String(months));
                            }

                            return String(config.texts.recurringNotice || '')
                                .replace(':amount', `${this.formatMoney(this.totalAmount)} ${this.currencyLabel}`)
                                .replace(':months', String(months));
                        }

                        if (this.showCardForm) {
                            return String(config.texts.autoRenewNotice || '').replace(':months', String(months));
                        }

                        return String(config.texts.oneTimeShort || '');
                    },
                    get promoLabel() {
                        const code = this.quote?.promo_code || this.normalizePromoCode(this.promoCode);

                        return code ? `${config.texts.discount} · ${code}` : config.texts.discount;
                    },
                    get payButtonLabel() {
                        if (!this.selectedProvider || !this.currentProvider) return config.texts.payButton;
                        // The action carried the catalog fallback while the order beside it showed
                        // no amount at all: one payment, two figures, the unquoted one on the
                        // button the buyer presses.
                        if (!this.totalKnown) return config.texts.payButton;

                        const amount = `${this.formatMoney(this.totalAmount)} ${this.currencyLabel}`;

                        return String(config.texts.payButtonAmount || '').replace(':amount', amount);
                    },
                    init() {
                        this.syncPendingCountdown();
                        if (this.pending && this.pendingSecondsLeft > 0) {
                            this.pendingTimer = window.setInterval(() => this.syncPendingCountdown(), 1000);
                        }

                        this.startCampaignCountdown();

                        if (config.startsHoldOnLoad) {
                            this.refreshCampaign();
                        }

                        this.$watch('selectedPlan', () => {
                            this.resetPromoForSelection();
                            this.refreshCampaign();
                        });
                        this.$watch('selectedProvider', () => {
                            this.acceptRenewalTerms = false;
                            this.submitAttempted = false;
                            this.refreshCampaign();
                            // A self-renewing rail charges the disclosed price on every cycle, so the
                            // field is closed rather than left holding a code that changes nothing.
                            if (this.selectedProviderRenews) {
                                this.handlePromoToggle(false);

                                return;
                            }

                            this.resetPromoForSelection();
                        });
                    },
                    startCampaignCountdown() {
                        this.syncCampaignCountdown();
                        this.stopCampaignTimer();
                        this.campaignTimer = window.setInterval(() => this.syncCampaignCountdown(), 1000);
                    },
                    stopCampaignTimer() {
                        if (this.campaignTimer === null) return;

                        window.clearInterval(this.campaignTimer);
                        this.campaignTimer = null;
                    },
                    syncCampaignCountdown() {
                        const expiresAt = Date.parse(String(this.campaignQuote?.campaign_hold_expires_at || ''));

                        if (Number.isNaN(expiresAt)) {
                            this.campaignSecondsLeft = 0;
                            return;
                        }

                        this.campaignSecondsLeft = Math.max(0, Math.floor((expiresAt - Date.now()) / 1000));

                        // The countdown is a rendering of the server's `expires_at`, never the
                        // authority: at zero the order is re-priced by the server, once per
                        // window, so a clock that starts at zero does not poll in a loop.
                        if (this.campaignSecondsLeft === 0 && this.campaignOffered && this.campaignZeroKey !== this.campaignQuote.key) {
                            this.campaignZeroKey = this.campaignQuote.key;
                            this.refreshCampaign();
                        }
                    },
                    // Always the hold endpoint: it is idempotent for the local day, so it opens
                    // the window of the plan the buyer switched to and otherwise answers with the
                    // one they already hold. The request id makes the newest answer win instead of
                    // dropping a selection change made while one was in flight.
                    async refreshCampaign(url = config.holdUrl) {
                        if (!this.selectedPlan || !this.selectedProvider) return;

                        // An offer prices itself through its own code, and the endpoints that
                        // open a plan-price window refuse outright while one is bound: asking
                        // would answer 422 and paint the retry banner over a working checkout.
                        if (config.offerBound) return;

                        const requestedKey = this.quoteKey;
                        const requestId = ++this.campaignRequestId;
                        try {
                            const payload = await this.postJson(url, {
                                plan_code: this.selectedPlan,
                                payment_method: this.selectedProvider,
                            });

                            if (requestId !== this.campaignRequestId || payload?.key !== requestedKey) return;

                            // A promo-checked quote taken before the campaign term moved would
                            // keep answering for the total, so it is dropped and asked again.
                            if (this.quote && Number(this.quote.campaign_discount_minor || 0) !== Number(payload.campaign_discount_minor || 0)) {
                                this.quote = null;
                                this.promoOk = false;
                                this.checkedPromoKey = '';
                                this.promoMessage = this.promoEnabled && this.promoCode.trim() ? config.texts.promoRequired : '';
                            }

                            this.campaign = payload;
                            this.campaignErrorKey = '';

                            if (Number(payload.campaign_discount_minor || 0) > 0) {
                                this.campaignZeroKey = '';
                            }
                        } catch (error) {
                            // The answer this selection already has is kept, because dropping it
                            // put the catalog arithmetic on the screen. With no answer at all the
                            // amount stays unknown and the buyer is offered the request again.
                            if (requestId === this.campaignRequestId) {
                                this.campaignErrorKey = requestedKey;
                            }
                        } finally {
                            if (requestId === this.campaignRequestId) {
                                this.syncCampaignCountdown();
                            }
                        }
                    },
                    // The buyer asking for the window back (O-14). The restart endpoint re-dates
                    // the row the hold endpoint would have left closed for the rest of the day,
                    // and the same answer re-prices the order.
                    async restartCampaign() {
                        if (this.restartingCampaign) return;

                        const requestedKey = this.quoteKey;
                        this.restartingCampaign = true;
                        try {
                            await this.refreshCampaign(config.holdRestartUrl);
                            this.campaignRestoredKey = this.campaignOffered && this.quoteKey === requestedKey ? requestedKey : '';
                        } finally {
                            this.restartingCampaign = false;
                        }
                    },
                    viewRecorded: false,
                    pending: config.pending || null,
                    pendingDismissed: false,
                    pendingSecondsLeft: 0,
                    pendingTimer: null,
                    resuming: false,
                    get pendingVisible() {
                        return Boolean(this.pending) && !this.pendingDismissed;
                    },
                    get pendingExpired() {
                        return this.pendingSecondsLeft <= 0;
                    },
                    get pendingSummary() {
                        if (!this.pending) return '';

                        const amount = window.edugamesMoney.format(this.pending.amount_minor, this.pending.currency);
                        const currency = config.currencyLabels?.[this.pending.currency] || this.pending.currency;

                        return `${this.pending.plan_name} · ${amount} ${currency} · ${this.pending.provider_title}`;
                    },
                    get pendingCountdown() {
                        const total = Math.max(0, this.pendingSecondsLeft);
                        const minutes = Math.floor(total / 60);
                        const seconds = total % 60;

                        return `${minutes}:${String(seconds).padStart(2, '0')}`;
                    },
                    syncPendingCountdown() {
                        if (!this.pending?.expires_at) {
                            this.pendingSecondsLeft = 0;
                            return;
                        }

                        const expiresAt = Date.parse(this.pending.expires_at);
                        this.pendingSecondsLeft = Number.isNaN(expiresAt)
                            ? 0
                            : Math.max(0, Math.floor((expiresAt - Date.now()) / 1000));

                        if (this.pendingSecondsLeft === 0) {
                            this.stopPendingTimer();
                        }
                    },
                    stopPendingTimer() {
                        if (this.pendingTimer === null) return;

                        window.clearInterval(this.pendingTimer);
                        this.pendingTimer = null;
                    },
                    destroy() {
                        this.stopPendingTimer();
                        this.stopCampaignTimer();
                    },
                    async resumePending() {
                        if (!this.pending || this.resuming) return;

                        this.resuming = true;
                        try {
                            const payload = await this.postJson(config.resumeUrl, { intent: this.pending.public_id });
                            const checkout = payload.checkout || {};

                            if (checkout.url) {
                                window.location.assign(checkout.url);
                                return;
                            }

                            this.pendingDismissed = true;
                        } catch (error) {
                            this.pendingDismissed = true;
                            this.notify('danger', error.message || config.texts.genericError);
                        } finally {
                            this.resuming = false;
                        }
                    },
                    openedFor(code) {
                        const plan = this.plans.find((item) => item.code === code);

                        if (plan) {
                            this.selectedPlan = plan.code;
                        }

                        this.recordView();
                        this.refreshCampaign();
                    },
                    recordView() {
                        if (this.viewRecorded || !config.viewedUrl) return;

                        this.viewRecorded = true;
                        this.postJson(config.viewedUrl, {}).catch(() => {});
                    },
                    notify(type, message, title = '') {
                        const text = String(message || '').trim();
                        if (!text) return;

                        window.dispatchEvent(new CustomEvent('toast', {
                            detail: { type, title, message: text, duration: 8000 },
                        }));
                    },
                    formatMoney(minor, currency = null) {
                        return window.edugamesMoney.format(minor, currency || this.currentCurrency);
                    },
                    normalizePromoCode(value) {
                        return String(value || '')
                            .replace(/\s+/g, '')
                            .replace(/[^0-9A-Za-z_-]/g, '')
                            .slice(0, 15)
                            .toUpperCase();
                    },
                    promoKey() {
                        return [this.selectedPlan, this.selectedProvider, this.normalizePromoCode(this.promoCode)].join('|');
                    },
                    handlePromoToggle(enabled) {
                        this.promoEnabled = Boolean(enabled);
                        if (!this.promoEnabled) {
                            this.promoCode = '';
                            this.resetPromoState();
                            return;
                        }

                        this.promoMessage = '';
                    },
                    togglePromo() {
                        this.handlePromoToggle(!this.promoEnabled);
                    },
                    markPromoDirty() {
                        this.promoCode = this.normalizePromoCode(this.promoCode);
                        if (this.checkedPromoKey !== this.promoKey()) {
                            this.resetPromoState();
                        }
                    },
                    resetPromoForSelection() {
                        this.resetPromoState();
                        if (this.promoEnabled && this.promoCode.trim()) {
                            this.promoMessage = config.texts.promoRequired;
                        }
                    },
                    resetPromoState() {
                        this.quote = null;
                        this.promoOk = false;
                        this.promoError = false;
                        this.checkedPromoKey = '';
                        this.promoMessage = '';
                        this.formMessage = '';
                        this.formError = false;
                    },
                    async checkPromo() {
                        this.promoCode = this.normalizePromoCode(this.promoCode);

                        if (!this.promoEnabled || !this.promoCode) {
                            this.promoMessage = '';
                            return false;
                        }

                        if (this.promoCode.length < 5 || this.promoCode.length > 15) {
                            this.promoOk = false;
                            this.promoError = true;
                            this.promoMessage = config.texts.promoLength;
                            return false;
                        }

                        this.checkingPromo = true;
                        this.promoError = false;
                        try {
                            const payload = await this.postJson(config.quoteUrl, {
                                plan_code: this.selectedPlan,
                                payment_method: this.selectedProvider,
                                promo_code: this.promoCode,
                            });
                            this.quote = payload;
                            this.campaign = payload;
                            this.promoOk = true;
                            this.checkedPromoKey = this.promoKey();
                            // A campaign that beat the code applies no code discount, so the field
                            // may not report a reduction of zero as a code that worked.
                            this.promoMessage = payload.promo_code === null && Number(payload.campaign_discount_minor || 0) > 0
                                ? config.texts.campaignPromoSuperseded
                                : config.texts.promoSuccess.replace(':amount', this.formatMoney(this.discountAmount));
                            return true;
                        } catch (error) {
                            this.quote = null;
                            this.promoOk = false;
                            this.promoError = true;
                            this.checkedPromoKey = '';
                            this.promoMessage = error.message || config.texts.genericError;
                            return false;
                        } finally {
                            this.checkingPromo = false;
                        }
                    },
                    async submit(event) {
                        if (this.submitting) return;

                        this.submitAttempted = true;
                        this.formMessage = '';
                        this.formError = false;

                        if (!this.canSubmit) {
                            this.formError = true;

                            if (this.renewalTermsBlocksSubmit) {
                                this.formMessage = config.texts.renewalTermsRequired;
                                this.focusRenewalTerms();
                            } else {
                                this.formMessage = this.promoBlocksSubmit ? config.texts.promoRequired : config.texts.genericError;
                            }

                            this.notify('danger', this.formMessage);
                            return;
                        }

                        this.promoCode = this.normalizePromoCode(this.promoCode);

                        if (this.promoEnabled && this.promoCode && this.checkedPromoKey !== this.promoKey()) {
                            const ok = await this.checkPromo();
                            if (!ok) return;
                        }

                        this.submitting = true;
                        try {
                            const payload = await this.postJson(config.checkoutUrl, {
                                plan_code: this.selectedPlan,
                                payment_method: this.selectedProvider,
                                promo_code: this.promoEnabled ? this.promoCode : '',
                                accept_renewal_terms: this.acceptRenewalTerms,
                                expected_amount_minor: this.totalAmount,
                            });
                            const checkout = payload.checkout || {};

                            if (payload.redirect_url) {
                                window.location.assign(payload.redirect_url);
                                return;
                            }

                            if (checkout.type === 'widget') {
                                await this.openClickWidget(checkout);
                                return;
                            }

                            if (checkout.url) {
                                window.location.assign(checkout.url);
                                return;
                            }

                            window.location.assign(config.paymentsUrl);
                        } catch (error) {
                            this.formError = true;
                            this.formMessage = error.message || config.texts.genericError;

                            if (this.formMessage === config.texts.renewalTermsRequired) {
                                this.focusRenewalTerms();
                            }

                            this.notify('danger', this.formMessage);
                            // The server refused the amount the screen showed, so the screen is
                            // what has to change before the buyer presses pay again.
                            this.refreshCampaign();
                        } finally {
                            this.submitting = false;
                        }
                    },
                    markSubmitAttempt() {
                        this.submitAttempted = true;

                        if (this.renewalTermsBlocksSubmit) {
                            this.focusRenewalTerms();
                        }
                    },
                    focusRenewalTerms() {
                        const input = this.$refs.renewalTerms;
                        if (!input) return;

                        input.scrollIntoView({ block: 'center' });
                        input.focus();
                    },
                    formatCardNumber(value) {
                        return String(value || '').replace(/\D/g, '').slice(0, 16).replace(/(.{4})/g, '$1 ').trim();
                    },
                    formatExpiry(value) {
                        const digits = String(value || '').replace(/\D/g, '').slice(0, 4);

                        return digits.length > 2 ? digits.slice(0, 2) + '/' + digits.slice(2) : digits;
                    },
                    async requestCard() {
                        this.cardError = '';
                        // The card rail charges on confirmation, so it answers to the same gate as
                        // every other submit: with no server quote there is no amount to charge.
                        if (!this.totalKnown) {
                            this.cardError = config.texts.campaignUnavailable;

                            return;
                        }

                        const number = this.cardNumber.replace(/\D/g, '');
                        const expiry = this.cardExpiry.replace(/\D/g, '');

                        if (number.length !== 16) {
                            this.cardError = config.texts.cardInvalidNumber;
                            return;
                        }
                        if (expiry.length !== 4) {
                            this.cardError = config.texts.cardInvalidExpiry;
                            return;
                        }

                        this.cardLoading = true;
                        try {
                            const payload = await this.postJson(config.cardRequestUrl, {
                                card_number: this.cardNumber,
                                expire_date: this.cardExpiry,
                            });
                            this.cardMethodId = payload.method_id;
                            this.cardPhoneMasked = payload.phone_masked || '';
                            this.cardMasked = payload.card_masked || '';
                            this.cardStep = 'otp';
                        } catch (error) {
                            this.cardError = error.message || config.texts.genericError;
                        } finally {
                            this.cardLoading = false;
                        }
                    },
                    async verifyCard() {
                        this.cardError = '';
                        if (this.smsCode.length < 4) return;

                        // Never post the catalog fallback as the amount the buyer was shown: the
                        // server would refuse it and the buyer would sit in front of a dead form.
                        if (!this.totalKnown) {
                            this.cardError = config.texts.campaignUnavailable;

                            return;
                        }

                        this.cardLoading = true;
                        try {
                            const payload = await this.postJson(config.cardVerifyUrl, {
                                method_id: this.cardMethodId,
                                sms_code: this.smsCode,
                                plan_code: this.selectedPlan,
                                promo_code: this.promoEnabled ? this.promoCode : '',
                                expected_amount_minor: this.totalAmount,
                            });
                            this.notify('success', config.texts.processing);
                            window.location.assign(payload.redirect_url || config.paymentsUrl);
                        } catch (error) {
                            this.cardError = error.message || config.texts.genericError;
                            this.cardLoading = false;
                        }
                    },
                    async openClickWidget(checkout) {
                        this.formMessage = config.texts.clickOpening;
                        this.formError = false;
                        this.notify('primary', this.formMessage);
                        await this.loadScript(checkout.script_url);

                        if (typeof window.createPaymentRequest !== 'function') {
                            window.open(checkout.url, '_blank', 'noopener,noreferrer');
                            throw new Error(config.texts.clickScriptMissing);
                        }

                        window.createPaymentRequest(checkout.payload || {}, (response) => {
                            const status = Number(response?.status);
                            if (status === 2) {
                                this.formError = false;
                                this.formMessage = config.texts.processing;
                                this.notify('success', this.formMessage);
                                window.setTimeout(() => window.location.assign(config.paymentsUrl), 900);
                                return;
                            }

                            if (status < 0) {
                                this.formError = true;
                                this.formMessage = config.texts.clickCancelled;
                                this.notify('danger', this.formMessage);
                                return;
                            }

                            this.formError = false;
                            this.formMessage = config.texts.processing;
                            this.notify('primary', this.formMessage);
                        });
                    },
                    loadScript(src) {
                        return new Promise((resolve) => {
                            if (!src || typeof window.createPaymentRequest === 'function') {
                                resolve();
                                return;
                            }

                            const existing = document.getElementById('clickCheckoutJs');
                            if (existing) {
                                existing.addEventListener('load', () => resolve(), { once: true });
                                resolve();
                                return;
                            }

                            const script = document.createElement('script');
                            script.id = 'clickCheckoutJs';
                            script.src = src;
                            script.onload = () => resolve();
                            script.onerror = () => resolve();
                            document.head.appendChild(script);
                        });
                    },
                    async postJson(url, payload) {
                        const { response, payload: data } = window.edugamesRequestJson
                            ? await window.edugamesRequestJson(url, {
                                method: 'POST',
                                headers: {
                                    Accept: 'application/json',
                                    'Content-Type': 'application/json',
                                    'X-CSRF-TOKEN': config.csrfToken,
                                    'X-Requested-With': 'XMLHttpRequest',
                                },
                                body: JSON.stringify(payload),
                            })
                            : await (async () => {
                                const response = await fetch(url, {
                                    method: 'POST',
                                    credentials: 'same-origin',
                                    headers: {
                                        Accept: 'application/json',
                                        'Content-Type': 'application/json',
                                        'X-CSRF-TOKEN': config.csrfToken,
                                        'X-Requested-With': 'XMLHttpRequest',
                                    },
                                    body: JSON.stringify(payload),
                                });

                                return {
                                    response,
                                    payload: await response.json().catch(() => ({})),
                                };
                            })();

                        if (!response.ok) {
                            const firstError = window.edugamesFirstPayloadError
                                ? window.edugamesFirstPayloadError(data)
                                : (data.errors ? Object.values(data.errors).flat()[0] : null);
                            const firstErrorMessage = firstError && typeof firstError === 'object'
                                ? firstError.message
                                : firstError;
                            throw new Error(firstErrorMessage || data.message || config.texts.genericError);
                        }

                        return data;
                    },
                };
            }
        </script>
    @endpush
@endonce
