@php
    use App\Support\Localization;
    use App\Support\QueryParam;
    use Illuminate\Support\Str;

    $headingLevel = $headingLevel ?? 'h2';
    $featureIcons = [
        'worksheet' => 'article',
        'math_crossword' => 'calculator',
        'crossword' => 'dashboard',
        'topic' => 'edit',
        'game_set' => 'layout-grid',
        'game_free' => 'game',
        'support' => 'shield-check',
    ];
    $namedSchool = QueryParam::string(request(), 'organization');
    $namedSchool = auth()->check() && Str::isUuid($namedSchool) ? $namedSchool : null;
    $quote = $team->quote;
    $features = $team->features;
    $invoicesOpen = app(\App\Services\Organizations\OrganizationInvoiceAvailability::class)->isOpen();
    $consoleFeatures = [
        'console' => 'dashboard',
        'members' => 'users',
        'usage' => 'bar-chart',
        $invoicesOpen ? 'invoices' : 'receipts' => 'clipboard-list',
    ];
    $detailHeadingLevel = $headingLevel === 'h2' ? 'h3' : 'h4';
    $groupHeadingLevel = $detailHeadingLevel === 'h3' ? 'h4' : 'h5';
    $seatMin = $team->seatMin;
    $seatMax = $team->seatMax;
    $stepperState = [
        'seats' => (int) $quote['seats'],
        'min' => $seatMin,
        'max' => $seatMax,
        'listUnitMinor' => (int) $quote['list_unit_price_minor'],
        'unitMinor' => (int) $quote['unit_price_minor'],
        'totalMinor' => (int) $quote['total_gross_minor'],
        'discountPercent' => (int) $quote['discount_percent'],
        'ladder' => $team->ladder,
        'quoteUrl' => url('/api/v1/pricing/team/quote'),
    ];
    $periodLabel = $team->periodLabel;
    $listRowClass = 'flex items-start gap-2.5 text-sm leading-6 text-gray-700 dark:text-gray-200';
    $seatIconClass = 'mt-0.5 h-5 w-5 shrink-0 text-brand-600 dark:text-brand-300';
    $consoleIconClass = 'mt-0.5 h-5 w-5 shrink-0 text-blue-light-600 dark:text-blue-light-300';
    $ctaClass = 'inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-xl border px-4 py-2.5 text-sm font-semibold shadow-theme-xs transition focus:outline-none';
    $primaryCtaClass = 'border-transparent bg-brand-500 text-white shadow-theme-sm shadow-brand-500/25 hover:bg-brand-600 focus-visible:ring-2 focus-visible:ring-brand-500 dark:bg-brand-500 dark:hover:bg-brand-600';
    $secondaryCtaClass = 'border-brand-500 text-brand-600 hover:bg-brand-50 focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-brand-300 dark:hover:bg-brand-500/10';
    $trustPoints = [
        ['icon' => 'bolt', 'label' => __('organization.pricing.trust_activation')],
        ['icon' => 'shield-check', 'label' => __('organization.pricing.trust_payment')],
        ['icon' => 'support', 'label' => __('organization.pricing.trust_support')],
    ];
    [$enterpriseBefore, $enterpriseAfter] = array_pad(
        explode(':link', e(__('organization.pricing.enterprise_text', ['count' => $seatMax])), 2),
        2,
        '',
    );
@endphp

<div class="pricing-plan-shell px-5 py-6 sm:px-6" x-data="teamSeatPricing(@js($stepperState))">
    <div class="pricing-plan-padding">
        <div class="team-plan-layout">
            <div class="flex flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                <header class="team-plan-head relative overflow-hidden bg-gradient-to-br from-brand-700 via-brand-600 to-brand-500 px-5 pb-5 pt-5 dark:from-brand-800 dark:via-brand-700 dark:to-brand-600">
                    <x-menu.icon name="crown" class="team-plan-head__mark" aria-hidden="true" />

                    <div class="relative flex flex-wrap items-center gap-3">
                        <span class="team-chip flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl">
                            <x-menu.icon name="users" class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <{{ $headingLevel }} class="min-w-[7rem] flex-1 text-lg font-bold leading-6 text-white">{{ __('organization.pricing.title') }}</{{ $headingLevel }}>
                    </div>

                    <div class="relative mt-3 flex flex-wrap items-center justify-between gap-2">
                        <span class="team-chip inline-flex rounded-full px-2.5 py-1 text-xs font-semibold">{{ $periodLabel }}</span>
                        <span class="team-chip team-badge inline-flex shrink-0 items-center gap-1 rounded-full px-2.5 py-1 text-xs font-semibold">
                            <x-menu.icon name="crown" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            <span class="whitespace-nowrap">{{ __('organization.pricing.audience_badge') }}</span>
                        </span>
                    </div>

                    <label for="team-seats" class="relative mt-5 block text-sm font-semibold text-white/90">
                        {{ __('organization.pricing.seats_label') }}
                    </label>

                    <div class="relative mt-2 inline-flex h-11 items-stretch overflow-hidden rounded-xl bg-white shadow-theme-xs ring-1 ring-inset ring-white/40 dark:bg-gray-950 dark:ring-white/20">
                        <button
                            type="button"
                            class="inline-flex w-11 shrink-0 items-center justify-center text-gray-700 transition hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500 disabled:opacity-40 dark:text-gray-200 dark:hover:bg-white/[0.06]"
                            x-on:click="decrement()"
                            :disabled="quotedSeats <= min"
                            @disabled((int) $quote['seats'] <= $seatMin)
                            aria-label="{{ __('organization.pricing.decrease') }}"
                        >
                            <x-menu.icon name="minus" class="h-4 w-4" aria-hidden="true" />
                        </button>

                        <input
                            id="team-seats"
                            type="text"
                            inputmode="numeric"
                            pattern="[0-9]*"
                            autocomplete="off"
                            class="w-20 border-x border-gray-200 bg-transparent text-center text-base font-bold text-gray-950 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-brand-500/30 dark:border-gray-800 dark:bg-transparent dark:text-white"
                            x-model="seats"
                            x-on:input.debounce.350ms="refresh()"
                            x-on:change="commit()"
                            x-on:blur="commit()"
                        />

                        <button
                            type="button"
                            class="inline-flex w-11 shrink-0 items-center justify-center text-gray-700 transition hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500 disabled:opacity-40 dark:text-gray-200 dark:hover:bg-white/[0.06]"
                            x-on:click="increment()"
                            :disabled="quotedSeats >= max"
                            aria-label="{{ __('organization.pricing.increase') }}"
                        >
                            <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                        </button>
                    </div>

                    <div class="relative mt-5" aria-live="polite">
                        <p class="flex flex-wrap items-end gap-x-2 gap-y-1 text-white">
                            <span class="pricing-plan-price" x-text="formatMoney(totalMinor)">{{ $quote['total_gross'] }}</span>
                            <span class="pb-1 text-base font-semibold text-white/80">{{ __('pricing.currency_label') }} {{ __('organization.pricing.per_year') }}</span>
                        </p>

                        <p class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-white/80">
                            <span x-text="breakdownLabel()">{{ __('organization.pricing.seat_breakdown', [
                                'seats' => (int) $quote['seats'],
                                'unit' => $quote['unit_price'],
                                'currency' => __('pricing.currency_label'),
                            ]) }}</span>
                            <template x-if="discountPercent > 0">
                                <span class="team-chip inline-flex items-center gap-1 rounded-full bg-white/20 px-2 py-0.5 text-xs font-semibold text-white ring-1 ring-inset ring-white/30">
                                    <x-menu.icon name="trending-up" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="discountBadge()"></span>
                                </span>
                            </template>
                        </p>
                    </div>
                </header>

                <div class="flex flex-1 flex-col px-5 pb-5 pt-5">
                    <ul class="space-y-2">
                        <li class="{{ $listRowClass }}">
                            <x-menu.icon name="check" class="{{ $seatIconClass }}" aria-hidden="true" />
                            <span class="min-w-0 font-semibold text-gray-800 dark:text-gray-100">{{ __('organization.pricing.all_features') }}</span>
                        </li>

                        <li class="{{ $listRowClass }}">
                            <x-menu.icon name="info" class="mt-0.5 h-5 w-5 shrink-0 text-gray-400 dark:text-gray-500" aria-hidden="true" />
                            <span class="min-w-0 text-gray-500 dark:text-gray-400">{{ __('organization.pricing.note') }}</span>
                        </li>
                    </ul>

                    <div class="mt-auto space-y-3 pt-5">
                        <form method="POST" action="{{ Localization::path('/checkout/team/select') }}">
                            @csrf
                            <input type="hidden" name="channel" value="card" />
                            <input type="hidden" name="seats" :value="quotedSeats" />
                            @if ($namedSchool !== null)
                                <input type="hidden" name="organization" value="{{ $namedSchool }}" />
                            @endif
                            <button type="submit" class="{{ $ctaClass }} {{ $primaryCtaClass }}">
                                <x-menu.icon name="credit-card" class="h-4 w-4" aria-hidden="true" />
                                <span>{{ __('organization.pricing.buy') }}</span>
                                <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                            </button>
                        </form>

                        @if ($invoicesOpen)
                            <form method="POST" action="{{ Localization::path('/checkout/team/select') }}">
                                @csrf
                                <input type="hidden" name="channel" value="invoice" />
                                <input type="hidden" name="seats" :value="quotedSeats" />
                                @if ($namedSchool !== null)
                                    <input type="hidden" name="organization" value="{{ $namedSchool }}" />
                                @endif
                                <button type="submit" class="{{ $ctaClass }} {{ $secondaryCtaClass }}">
                                    <x-menu.icon name="clipboard-list" class="h-4 w-4" aria-hidden="true" />
                                    <span>{{ __('organization.pricing.invoice') }}</span>
                                </button>
                            </form>
                        @else
                            <a href="{{ Localization::path('/organizations/enquiry') }}" class="{{ $ctaClass }} {{ $secondaryCtaClass }}">
                                <x-menu.icon name="clipboard-list" class="h-4 w-4" aria-hidden="true" />
                                <span>{{ __('organization.pricing.invoice_enquiry') }}</span>
                            </a>
                        @endif
                    </div>
                </div>
            </div>

            <div class="team-feature-detail">
                <{{ $detailHeadingLevel }} class="flex items-center gap-2 text-lg font-semibold text-gray-800 dark:text-white/90">
                    <x-menu.icon name="layer-group" class="h-5 w-5 shrink-0 text-gray-400" aria-hidden="true" />
                    <span class="min-w-0">{{ __('organization.pricing.details_title') }}</span>
                </{{ $detailHeadingLevel }}>

                <div class="team-feature-groups mt-4">
                    <article class="team-feature-group rounded-[10px] border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
                        <div class="flex min-w-0 items-center gap-3.5">
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-[10px] bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                                <x-menu.icon name="user-profile" class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <{{ $groupHeadingLevel }} class="min-w-0 text-lg font-semibold leading-7 text-gray-900 dark:text-white">{{ __('organization.pricing.seat_limits_title') }}</{{ $groupHeadingLevel }}>
                        </div>

                        <ul class="team-feature-list mt-5">
                            @foreach ($features as $feature)
                                @php($featureDetail = $feature->detail)
                                <li class="{{ $listRowClass }}">
                                    <x-menu.icon :name="$feature->unlimited ? 'infinity' : ($featureIcons[$feature->key] ?? 'check')" class="{{ $seatIconClass }}" aria-hidden="true" />
                                    <span class="min-w-0">{{ $feature->label }}</span>
                                </li>
                                @if ($featureDetail !== null)
                                    <li class="{{ $listRowClass }}">
                                        <x-menu.icon name="check" class="{{ $seatIconClass }}" aria-hidden="true" />
                                        <span class="min-w-0">{{ $featureDetail }}</span>
                                    </li>
                                @endif
                            @endforeach
                        </ul>
                    </article>

                    <article class="team-feature-group rounded-[10px] border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
                        <div class="flex min-w-0 items-center gap-3.5">
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-[10px] bg-blue-light-50 text-blue-light-600 ring-1 ring-blue-light-100 dark:bg-blue-light-500/10 dark:text-blue-light-300 dark:ring-blue-light-500/20">
                                <x-menu.icon name="admin-panel" class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <{{ $groupHeadingLevel }} class="min-w-0 text-lg font-semibold leading-7 text-gray-900 dark:text-white">{{ __('organization.pricing.console_title') }}</{{ $groupHeadingLevel }}>
                        </div>

                        <ul class="team-feature-list mt-5">
                            @foreach ($consoleFeatures as $consoleKey => $consoleIcon)
                                <li class="{{ $listRowClass }}">
                                    <x-menu.icon :name="$consoleIcon" class="{{ $consoleIconClass }}" aria-hidden="true" />
                                    <span class="min-w-0">{{ __('organization.pricing.console_features.'.$consoleKey) }}</span>
                                </li>
                            @endforeach
                        </ul>

                        <x-illustrations.team-console class="team-console-art" />
                    </article>
                </div>
            </div>

            <div class="team-plan-wide team-trust-bar">
                <p class="team-trust-ask">
                    <x-menu.icon name="users" class="h-4 w-4 shrink-0 text-gray-400" aria-hidden="true" />
                    <span class="min-w-0">{!! $enterpriseBefore !!}<a href="{{ Localization::path('/organizations/enquiry') }}" class="team-trust-link">{{ __('organization.pricing.enterprise_link') }}<x-menu.icon name="arrow-right" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" /></a>{!! $enterpriseAfter !!}</span>
                </p>

                <ul class="team-trust-list" aria-label="{{ __('organization.pricing.trust_label') }}">
                    @foreach ($trustPoints as $point)
                        <li class="team-trust-item">
                            <x-menu.icon :name="$point['icon']" class="h-4 w-4 shrink-0 text-brand-500 dark:text-brand-300" aria-hidden="true" />
                            <span class="min-w-0">{{ $point['label'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
</div>

@push('scripts')
    <script nonce="{{ $cspNonce }}">
        // On `window`, not only in `Alpine.data`: `startAlpineWhenPageFactoriesAreReady`
        // holds `Alpine.start()` until every `x-data="name("` factory in the document
        // exists on `window`, so registering only through Alpine defers first paint of
        // every x-cloak element on this page to `window.load`.
        window.teamSeatPricing = (state) => ({
                seats: state.seats,
                // What the price, the labels and the two submits are built from. It
                // trails the field while the user is mid-keystroke, so typing `1`
                // toward `12` no longer rewrites the field to `min`.
                quotedSeats: state.seats,
                min: state.min,
                max: state.max,
                listUnitMinor: state.listUnitMinor,
                unitMinor: state.unitMinor,
                totalMinor: state.totalMinor,
                discountPercent: state.discountPercent,
                ladder: state.ladder,
                quoteUrl: state.quoteUrl,
                controller: null,

                increment() {
                    this.seats = Math.min(this.max, this.normalized() + 1);
                    this.refresh();
                },

                decrement() {
                    this.seats = Math.max(this.min, this.normalized() - 1);
                    this.refresh();
                },

                normalized() {
                    const value = Number.parseInt(this.seats, 10);

                    return Number.isNaN(value) ? this.min : Math.min(this.max, Math.max(this.min, value));
                },

                commit() {
                    this.seats = this.normalized();
                    this.refresh();
                },

                applyLocal() {
                    const seats = this.quotedSeats;
                    const band = this.ladder.find((row) => seats >= row.min_seats
                        && (row.max_seats === null || seats <= row.max_seats));
                    this.unitMinor = band ? band.unit_price_minor : this.listUnitMinor;
                    this.totalMinor = this.unitMinor * seats;
                    this.discountPercent = this.listUnitMinor > 0 && this.unitMinor < this.listUnitMinor
                        ? Math.floor(Math.floor((this.listUnitMinor - this.unitMinor) * 10000 / this.listUnitMinor) / 100)
                        : 0;
                },

                async refresh() {
                    this.quotedSeats = this.normalized();
                    // The local ladder keeps the price honest if the request fails; the
                    // server price always wins again at checkout.
                    this.applyLocal();

                    this.controller?.abort();
                    this.controller = new AbortController();

                    try {
                        const response = await fetch(`${this.quoteUrl}?seats=${this.quotedSeats}`, {
                            headers: { Accept: 'application/json' },
                            signal: this.controller.signal,
                        });

                        if (!response.ok) {
                            return;
                        }

                        const payload = await response.json();
                        const data = payload?.data;

                        if (!data) {
                            return;
                        }

                        this.unitMinor = data.unit_price_minor;
                        this.listUnitMinor = data.list_unit_price_minor;
                        this.totalMinor = data.total_gross_minor;
                        this.discountPercent = data.discount_percent;
                    } catch (error) {
                        if (error?.name !== 'AbortError') {
                            this.applyLocal();
                        }
                    }
                },

                formatMoney(minor) {
                    return window.edugamesMoney.format(minor);
                },

                discountBadge() {
                    return @js(__('organization.pricing.discount_badge')).replace(':percent', this.discountPercent);
                },

                breakdownLabel() {
                    return @js(__('organization.pricing.seat_breakdown'))
                        .replace(':seats', this.quotedSeats)
                        .replace(':unit', this.formatMoney(this.unitMinor))
                        .replace(':currency', @js(__('pricing.currency_label')));
                },
        });
    </script>
@endpush
