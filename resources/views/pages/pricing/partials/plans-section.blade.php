@php
    $headingLevel = $headingLevel ?? 'h2';
    $showBillingNote = $showBillingNote ?? true;
    $checkoutModal = $checkoutModal ?? false;
    $priceRendering = $priceRendering ?? \App\Support\Pricing\PublicPricingFacts::RENDER_BOTH;
    $railQuotesForeignCurrency = $preselectedRailQuotesForeignCurrency ?? false;
    $registrationEnabled = app(\App\Services\Auth\RegistrationAvailability::class)->enabled();
    $guestPlanUrl = $registrationEnabled
        ? \App\Support\Localization::path('/register')
        : \App\Support\Localization::path('/login');
    $planGridClass = count($plans) === 3 ? ' pricing-plan-grid--three' : '';
    $planVisuals = [
        'free' => [
            'icon' => 'book-open',
            'head' => 'border-b border-success-200 bg-gradient-to-br from-success-50 to-success-100/70 dark:border-success-500/25 dark:from-success-500/15 dark:to-success-500/[0.06]',
            'iconBox' => 'bg-success-500 text-white shadow-theme-xs shadow-success-500/30',
            'pill' => 'bg-success-100 text-success-700 dark:bg-success-500/15 dark:text-success-200',
            'check' => 'text-success-600 dark:text-success-300',
            'button' => 'border-success-500 text-success-700 hover:bg-success-50 focus-visible:ring-2 focus-visible:ring-success-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 dark:text-success-300 dark:hover:bg-success-500/10',
        ],
        'plus' => [
            'icon' => 'sparkles',
            'head' => 'border-b border-blue-light-200 bg-gradient-to-br from-blue-light-50 to-blue-light-100/70 dark:border-blue-light-500/25 dark:from-blue-light-500/15 dark:to-blue-light-500/[0.06]',
            'iconBox' => 'bg-blue-light-500 text-white shadow-theme-xs shadow-blue-light-500/30',
            'pill' => 'bg-blue-light-100 text-blue-light-700 dark:bg-blue-light-500/15 dark:text-blue-light-200',
            'check' => 'text-blue-light-600 dark:text-blue-light-300',
            'button' => 'border-blue-light-500 text-blue-light-700 hover:bg-blue-light-50 focus-visible:ring-2 focus-visible:ring-blue-light-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 dark:text-blue-light-300 dark:hover:bg-blue-light-500/10',
        ],
        'premium' => [
            'icon' => 'shield-check',
            'head' => 'border-b border-brand-200 bg-gradient-to-br from-brand-50 to-brand-100/70 dark:border-brand-500/25 dark:from-brand-500/15 dark:to-brand-500/[0.06]',
            'iconBox' => 'bg-brand-500 text-white shadow-theme-xs shadow-brand-500/30',
            'pill' => 'bg-brand-100 text-brand-700 dark:bg-brand-500/15 dark:text-brand-200',
            'check' => 'text-brand-600 dark:text-brand-300',
            'button' => 'border-brand-500 text-brand-600 hover:bg-brand-50 focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 dark:text-brand-300 dark:hover:bg-brand-500/10',
        ],
        'vip' => [
            'icon' => 'crown',
            'head' => 'border-b border-orange-200 bg-gradient-to-br from-orange-50 to-orange-100/70 dark:border-orange-500/25 dark:from-orange-500/15 dark:to-orange-500/[0.06]',
            'iconBox' => 'bg-orange-500 text-white shadow-theme-xs shadow-orange-500/30',
            'pill' => 'bg-orange-100 text-orange-700 dark:bg-orange-500/15 dark:text-orange-200',
            'check' => 'text-orange-600 dark:text-orange-300',
            'button' => 'border-orange-500 text-orange-700 hover:bg-orange-50 focus-visible:ring-2 focus-visible:ring-orange-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 dark:text-orange-300 dark:hover:bg-orange-500/10',
        ],
    ];
    $defaultVisual = [
        'icon' => 'gift',
        'head' => 'border-b border-gray-200 bg-gradient-to-br from-gray-50 to-gray-100/70 dark:border-gray-800 dark:from-white/[0.06] dark:to-white/[0.02]',
        'iconBox' => 'bg-gray-800 text-white dark:bg-white/10 dark:text-white',
        'pill' => 'bg-gray-100 text-gray-600 dark:bg-white/[0.06] dark:text-gray-300',
        'check' => 'text-gray-500 dark:text-gray-400',
        'button' => 'border-brand-500 text-brand-600 hover:bg-brand-50 focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 dark:text-brand-300 dark:hover:bg-brand-500/10',
    ];
    $recommendedButton = 'border-transparent bg-brand-500 text-white shadow-theme-sm shadow-brand-500/25 hover:bg-brand-600 focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 dark:bg-brand-500 dark:hover:bg-brand-600';
    $featureIcons = [
        'worksheet' => 'article',
        'math_crossword' => 'calculator',
        'crossword' => 'dashboard',
        'topic' => 'edit',
        'game_set' => 'layout-grid',
        'game_free' => 'game',
        'support' => 'shield-check',
    ];
@endphp

@if (count($plans) > 0)
    <div class="pricing-plan-shell px-5 py-6 sm:px-6">
        <div class="pricing-plan-padding">
            <div class="pricing-plan-grid{{ $planGridClass }}">
                @foreach ($plans as $plan)
                    @php
                        $isFree = $plan->isFree;
                        $isCurrentPlan = auth()->check() && ($activePlanCode ?? null) === $plan->code;
                        $visual = $planVisuals[$plan->code] ?? $defaultVisual;
                        $periodLabel = $plan->periodLabel;
                        $features = $plan->features;
                        $hasInternationalPrice = $plan->internationalPrice !== null;
                        $internationalHeadline = $priceRendering === \App\Support\Pricing\PublicPricingFacts::RENDER_INTERNATIONAL;
                        $internationalSecondLine = $priceRendering === \App\Support\Pricing\PublicPricingFacts::RENDER_BOTH
                            && $hasInternationalPrice;
                        $planSavings = $internationalHeadline
                            ? $plan->internationalSavings
                            : ($railQuotesForeignCurrency ? null : $plan->savings);
                    @endphp

                    <article
                        id="plan-{{ $plan->code }}"
                        class="pricing-plan-card scroll-mt-24 {{ $plan->isRecommended ? 'pricing-plan-card--recommended ring-1 ring-brand-300 dark:ring-brand-500/40' : '' }} overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-0.5 hover:shadow-theme-md dark:border-gray-800 dark:bg-white/[0.03]"
                    >
                        <header class="{{ $visual['head'] }} relative px-5 pb-5 pt-5">
                            @if ($plan->isRecommended)
                                <span class="absolute end-0 top-0 inline-flex items-center gap-1 rounded-bl-xl bg-brand-500 px-2.5 py-1 text-xs font-semibold text-white shadow-theme-sm shadow-brand-500/25">
                                    <x-menu.icon name="sparkles" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span class="whitespace-nowrap">{{ __('pricing.popular_badge') }}</span>
                                </span>
                            @endif

                            <div class="flex items-center gap-3">
                                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl {{ $visual['iconBox'] }}">
                                    <x-menu.icon :name="$visual['icon']" class="h-5 w-5" aria-hidden="true" />
                                </span>
                                <{{ $headingLevel }} class="min-w-0 flex-1 truncate text-lg font-bold leading-6 text-gray-950 dark:text-white">{{ $plan->name }}</{{ $headingLevel }}>
                            </div>

                            <div class="mt-3 flex flex-wrap items-center gap-1.5">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold {{ $visual['pill'] }}">
                                    {{ $periodLabel }}
                                </span>
                            </div>

                            <div class="mt-4">
                                @if ($isFree)
                                    <p class="pricing-plan-price text-gray-950 dark:text-white">{{ __('pricing.free_price') }}</p>
                                @elseif ($internationalHeadline)
                                    <p class="flex flex-wrap items-end gap-x-2 gap-y-1 text-gray-950 dark:text-white">
                                        <span class="pricing-plan-price">{{ $plan->internationalPrice }}</span>
                                        <span class="pb-1 text-base font-semibold text-gray-600 dark:text-gray-300">{{ \App\Support\Money::currencyLabel($plan->internationalCurrency) }}</span>
                                    </p>
                                @else
                                    <p class="flex flex-wrap items-end gap-x-2 gap-y-1 text-gray-950 dark:text-white">
                                        <span class="pricing-plan-price">{{ $plan->price }}</span>
                                        <span class="pb-1 text-base font-semibold text-gray-600 dark:text-gray-300">{{ __('pricing.currency_label') }}</span>
                                    </p>
                                @endif

                                @if ($planSavings)
                                    <p class="mt-2 flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-sm font-semibold text-success-700 dark:text-success-300">
                                        <x-menu.icon name="sparkles" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                        <span>{{ __('pricing.savings_percent', ['percent' => $planSavings['percent']]) }}</span>
                                        @unless ($internationalHeadline)
                                            <span class="font-medium whitespace-nowrap text-success-700 dark:text-success-300">· {{ __('pricing.savings_amount', ['amount' => $planSavings['amount'], 'currency' => __('pricing.currency_label')]) }}</span>
                                        @endunless
                                    </p>
                                @endif

                                @if ($internationalSecondLine)
                                    <p class="mt-2 text-sm font-medium text-gray-600 dark:text-gray-300">
                                        {{ __('pricing.international_rail_price', [
                                            'amount' => $plan->internationalPrice,
                                            'currency' => \App\Support\Money::currencyLabel($plan->internationalCurrency),
                                            'rail' => __('pricing.international_rail_label'),
                                        ]) }}
                                    </p>
                                @endif
                            </div>
                        </header>

                        <div class="flex flex-1 flex-col px-5 pb-5 pt-5">
                            <ul class="space-y-2">
                                @foreach ($features as $feature)
                                    @php($featureDetail = $feature->detail)
                                    <li class="flex items-start gap-2.5 text-sm leading-6 text-gray-700 dark:text-gray-200">
                                        <x-menu.icon :name="$feature->unlimited ? 'infinity' : ($featureIcons[$feature->key] ?? 'check')" class="mt-0.5 h-5 w-5 shrink-0 {{ $visual['check'] }}" aria-hidden="true" />
                                        <span>
                                            {{ $feature->label }}
                                        </span>
                                    </li>
                                    @if ($featureDetail !== null)
                                        <li class="flex items-start gap-2.5 text-sm leading-6 text-gray-700 dark:text-gray-200">
                                            <x-menu.icon name="check" class="mt-0.5 h-5 w-5 shrink-0 {{ $visual['check'] }}" aria-hidden="true" />
                                            <span>{{ $featureDetail }}</span>
                                        </li>
                                    @endif
                                @endforeach
                            </ul>

                            <div class="mt-auto pt-5">
                                @if ($isCurrentPlan)
                                    {{-- `aria-disabled`, not `disabled`: a scrolling row whose current plan
                                         carries no focusable control scrolls past the reader's own plan. --}}
                                    <button type="button"
                                        aria-disabled="true"
                                        class="inline-flex min-h-11 w-full cursor-default items-center justify-center gap-2 rounded-xl border py-2.5 border-brand-200 bg-brand-50 px-4 text-sm font-semibold text-brand-700 shadow-theme-xs focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-200 dark:focus-visible:ring-offset-gray-900">
                                        <span>{{ __('pricing.current_plan_cta') }}</span>
                                    </button>
                                @elseif (! $isFree && auth()->check())
                                    <form
                                        method="POST"
                                        action="{{ route('checkout.select', ['locale' => app()->getLocale()]) }}"
                                        @if ($checkoutModal)
                                            x-data
                                            x-on:submit.prevent="$dispatch('checkout:open', { plan: @js($plan->code) })"
                                        @endif
                                    >
                                        @csrf
                                        <input type="hidden" name="plan_code" value="{{ $plan->code }}">
                                        <button type="submit"
                                            class="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-xl border py-2.5 px-4 text-sm font-semibold transition focus:outline-none {{ $plan->isRecommended ? $recommendedButton : $visual['button'] }}">
                                            <span>{{ __('pricing.select_plan_cta', ['plan' => $plan->name]) }}</span>
                                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                        </button>
                                    </form>
                                @else
                                    <a href="{{ auth()->check() ? \App\Support\Localization::path('/dashboard') : ($isFree ? $guestPlanUrl : \App\Support\Localization::path('/checkout').'?plan='.urlencode($plan->code)) }}"
                                        class="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-xl border py-2.5 px-4 text-sm font-semibold transition focus:outline-none {{ $plan->isRecommended ? $recommendedButton : $visual['button'] }}">
                                        <span>{{ $isFree ? __(auth()->check() ? 'home.hero.dashboard_cta' : 'pricing.free_cta') : __('pricing.select_plan_cta', ['plan' => $plan->name]) }}</span>
                                        <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                    </a>
                                @endif
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        </div>

        @if ($showBillingNote)
            <p class="mt-6 flex items-start gap-2 text-sm leading-6 text-gray-500 dark:text-gray-400">
                <x-menu.icon name="info" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                <span>{{ __('pricing.billing_note') }} {{ __('pricing.free_billing_note') }}</span>
            </p>
        @endif
    </div>
@else
    <div class="flex flex-col items-center justify-center px-6 py-16 text-center">
        <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
            <x-menu.icon name="credit-card" class="h-8 w-8" aria-hidden="true" />
        </div>
        <{{ $headingLevel }} class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('pricing.empty_title') }}</{{ $headingLevel }}>
        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('pricing.empty_description') }}</p>
    </div>
@endif
