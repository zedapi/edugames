@php
    $headingLevel = $headingLevel ?? 'h1';
    $panelHeadingLevel = $headingLevel === 'h1' ? 'h2' : 'h3';
    $plans = $plans ?? $facts->plans;
    $team = $facts->team;
    $internationalRailAvailable = $facts->internationalRailAvailable;
    // The dollar sentence is only true once a plan actually carries a dollar price; until
    // then the rail still quotes soum and claiming otherwise would be the page lying.
    $internationalPriced = $internationalRailAvailable
        && collect($facts->plans)->contains(fn ($plan): bool => $plan->internationalPrice !== null);
    $showBillingNote = $showBillingNote ?? true;
    $checkoutModal = $checkoutModal ?? false;
    $hasTeamPanel = $team !== null;
    $initialAudience = $hasTeamPanel && ($audience ?? 'personal') === 'team' ? 'team' : 'personal';
    $audienceTabs = [
        ['key' => 'personal', 'label' => __('organization.pricing.tab_personal'), 'icon' => 'user-profile'],
        ['key' => 'team', 'label' => __('organization.pricing.tab_team'), 'icon' => 'users'],
    ];
    $segBase = 'inline-flex min-h-11 min-w-0 flex-1 items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm leading-snug transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 sm:px-4 lg:flex-none lg:whitespace-nowrap';
    $segActive = 'bg-white font-semibold text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white';
    $segIdle = 'font-medium text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200';
    // One treatment for the whole row, so one asset per mark: in dark every tile is the white
    // plate `checkout.blade.php` already gives every provider, which is what the three marks with
    // no dark file needed and what keeps the row from being three white plates among six dark
    // tiles.
    $paymentLogos = [
        ['name' => 'Click', 'src' => 'images/payments/click.svg', 'width' => 806, 'height' => 204, 'class' => 'h-5 max-w-[86px] sm:h-7 sm:max-w-[112px]'],
        ['name' => 'Paynet', 'src' => 'images/payments/paynet.svg', 'width' => 942, 'height' => 272, 'class' => 'h-5 max-w-[92px] sm:h-8 sm:max-w-[124px]'],
        ['name' => 'Uzcard / Humo', 'src' => 'images/payments/uzcard-humo.webp', 'width' => 384, 'height' => 164, 'class' => 'h-8 max-w-[138px] sm:h-10 sm:max-w-[168px]'],
        ['name' => 'Visa', 'src' => 'images/payments/visa.svg', 'width' => 1000, 'height' => 324, 'class' => 'h-6 max-w-[64px] sm:h-8 sm:max-w-[86px]', 'international' => true],
        ['name' => 'MasterCard', 'src' => 'images/payments/master-card.png', 'width' => 224, 'height' => 134, 'class' => 'h-7 max-w-[86px] sm:h-9 sm:max-w-[112px]', 'international' => true],
        ['name' => 'Lemon Squeezy', 'src' => 'images/payments/lemon-squeezy-wordmark.webp', 'width' => 560, 'height' => 560, 'class' => 'h-10 max-w-[142px] scale-[3.6] sm:h-12 sm:max-w-[172px]', 'international' => true],
        ['name' => 'Google Pay', 'src' => 'images/payments/google-pay.svg', 'width' => 41, 'height' => 17, 'class' => 'h-5 max-w-[62px] sm:h-6 sm:max-w-[76px]', 'international' => true],
        ['name' => 'PayPal', 'src' => 'images/payments/paypal.svg', 'width' => 170, 'height' => 48, 'class' => 'h-6 max-w-[104px] sm:h-7 sm:max-w-[124px]', 'international' => true],
        ['name' => 'Cash App Pay', 'src' => 'images/payments/cash-app.svg', 'width' => 137, 'height' => 32, 'class' => 'h-6 max-w-[104px] sm:h-7 sm:max-w-[120px]', 'international' => true],
    ];
    // Every mark below Uzcard/Humo reaches this platform only through the international rail: the
    // Click merchant account is an Uzcard/Humo one, so with that rail off a Visa or Mastercard cannot
    // be paid with here either (O-119). The list is the same one
    // `providers.lemon_squeezy.description` states at checkout — one fact, two surfaces.
    $paymentLogos = array_values(array_filter(
        $paymentLogos,
        fn (array $logo): bool => $internationalRailAvailable || empty($logo['international']),
    ));
@endphp

<section
    aria-label="{{ __('pricing.plans_section_label') }}"
    class="overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]"
    @if ($hasTeamPanel) x-data="gameHubPage({ tabs: ['personal', 'team'], tabParam: 'for', initialTab: @js($initialAudience) })" @endif
>
    <div class="border-b border-gray-100 px-5 py-5 dark:border-gray-800 sm:px-6">
        <div class="flex flex-col gap-4 lg:grid lg:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] lg:items-start lg:gap-6">
            <div class="dashboard-page-header">
                <div class="dashboard-page-heading">
                    <span class="dashboard-page-icon">
                        <x-menu.icon name="credit-card" class="h-6 w-6" aria-hidden="true" />
                    </span>
                    <div class="dashboard-page-copy">
                        <{{ $headingLevel }} class="dashboard-page-title">{{ __('pricing.eyebrow') }}</{{ $headingLevel }}>
                    </div>
                </div>
                <p class="dashboard-page-subtitle">{{ __('pricing.subtitle') }}</p>
            </div>

            @if ($hasTeamPanel)
                <div
                    class="flex w-full max-w-md shrink-0 rounded-xl bg-gray-100 p-1 dark:bg-white/[0.06] lg:col-start-2 lg:w-auto"
                    role="tablist"
                    aria-label="{{ __('organization.pricing.audience_label') }}"
                >
                    @foreach ($audienceTabs as $tab)
                        @php
                            $isInitialTab = $initialAudience === $tab['key'];
                            $otherKey = $tab['key'] === 'personal' ? 'team' : 'personal';
                            $selfRef = 'audienceTab'.ucfirst($tab['key']);
                            $otherRef = 'audienceTab'.ucfirst($otherKey);
                        @endphp
                        <button
                            type="button"
                            role="tab"
                            id="pricing-tab-{{ $tab['key'] }}"
                            aria-controls="pricing-panel-{{ $tab['key'] }}"
                            aria-selected="{{ $isInitialTab ? 'true' : 'false' }}"
                            tabindex="{{ $isInitialTab ? '0' : '-1' }}"
                            class="{{ $segBase }} {{ $isInitialTab ? $segActive : $segIdle }}"
                            x-ref="{{ $selfRef }}"
                            :class="{ @js($segActive): activeTab === @js($tab['key']), @js($segIdle): activeTab !== @js($tab['key']) }"
                            :aria-selected="(activeTab === @js($tab['key'])).toString()"
                            :tabindex="activeTab === @js($tab['key']) ? 0 : -1"
                            x-on:click="selectTab(@js($tab['key']))"
                            x-on:keydown.left.prevent="selectTab(@js($otherKey)); $refs.{{ $otherRef }}.focus()"
                            x-on:keydown.right.prevent="selectTab(@js($otherKey)); $refs.{{ $otherRef }}.focus()"
                        >
                            <x-menu.icon :name="$tab['icon']" class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span class="min-w-0 text-center">{{ $tab['label'] }}</span>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    @if ($hasTeamPanel)
        <div
            id="pricing-panel-personal"
            role="tabpanel"
            aria-labelledby="pricing-tab-personal"
            x-show="activeTab === 'personal'"
            @if ($initialAudience !== 'personal') x-cloak @endif
        >
            @include('pages.pricing.partials.plans-section', [
                'plans' => $plans,
                'activePlanCode' => $activePlanCode,
                'headingLevel' => $panelHeadingLevel,
                'showBillingNote' => $showBillingNote,
                'priceRendering' => $facts->priceRendering,
                'checkoutModal' => $checkoutModal,
                'preselectedRailQuotesForeignCurrency' => $facts->preselectedRailQuotesForeignCurrency,
            ])
        </div>

        <div
            id="pricing-panel-team"
            role="tabpanel"
            aria-labelledby="pricing-tab-team"
            x-show="activeTab === 'team'"
            @if ($initialAudience !== 'team') x-cloak @endif
        >
            @include('pages.pricing.partials.team-section', [
                'team' => $team,
                'headingLevel' => $panelHeadingLevel,
            ])
        </div>
    @else
        @include('pages.pricing.partials.plans-section', [
            'plans' => $plans,
            'activePlanCode' => $activePlanCode,
            'headingLevel' => $panelHeadingLevel,
            'showBillingNote' => $showBillingNote,
            'priceRendering' => $facts->priceRendering,
            'checkoutModal' => $checkoutModal,
            'preselectedRailQuotesForeignCurrency' => $facts->preselectedRailQuotesForeignCurrency,
        ])
    @endif

    @if (count($plans) > 0 || $hasTeamPanel)
        <div class="border-t border-gray-100 px-5 py-6 dark:border-gray-800 sm:px-6">
            <div class="overflow-hidden rounded-[10px] border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
                <div class="border-b border-gray-100 px-5 py-5 dark:border-gray-800 sm:px-6">
                    <div class="flex min-w-0 items-center gap-3.5">
                        <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-[10px] bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                            <x-menu.icon name="credit-card" class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <{{ $panelHeadingLevel }} class="min-w-0 text-xl font-bold text-gray-800 dark:text-white/90">{{ __('pricing.payments_title') }}</{{ $panelHeadingLevel }}>
                    </div>
                    <p class="mt-4 max-w-3xl text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('pricing.payments_description') }}</p>
                </div>

                    <div class="px-5 py-5 sm:px-6">
                        <div class="home-payment-marquee" data-home-testimonial-marquee>
                            <div class="home-payment-track" data-home-testimonial-track>
                                @for ($duplicate = 0; $duplicate < 2; $duplicate++)
                                    <div class="home-payment-group" @if ($duplicate === 1) aria-hidden="true" @endif>
                                        @foreach ($paymentLogos as $provider)
                                            {{-- No loading="lazy": the track moves by transform, which never re-arms the
                                                 lazy loader, so a mark outside the first viewport would stay blank forever.
                                                 No max-w-full either: it is emitted after the arbitrary caps and wins at
                                                 equal specificity, which left every base max-w-[Npx] dead below `sm`. --}}
                                            <div class="home-payment-logo overflow-hidden">
                                                <img
                                                    src="{{ asset($provider['src']) }}"
                                                    alt="{{ $provider['name'] }}"
                                                    width="{{ $provider['width'] }}"
                                                    height="{{ $provider['height'] }}"
                                                    decoding="async"
                                                    class="{{ $provider['class'] }} w-auto object-contain"
                                                >
                                            </div>
                                        @endforeach
                                    </div>
                                @endfor
                            </div>
                        </div>

                        @if ($internationalRailAvailable)
                            <p class="mt-4 max-w-3xl text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __($internationalPriced ? 'pricing.payments_groups.global.note_usd' : 'pricing.payments_groups.global.note') }}</p>
                        @endif
                    </div>
            </div>
        </div>
    @endif
</section>
