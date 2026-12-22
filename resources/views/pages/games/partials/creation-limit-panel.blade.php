@php
    $variant = $variant ?? 'page';
    $isAlert = $variant === 'alert';
    // The offer rides the full refusal page only. The alert variant restates the same limit beside
    // a builder the buyer is already working in, where a priced call to action competes with the
    // form rather than answering it.
    $limitOffer = $isAlert ? null : ($premiumOffer ?? null);
    $limitAmounts = $limitOffer === null ? null : ($premiumAmounts ?? null);
    $limitStage = $limitAmounts === null ? null : __('premium_offer.stages.'.$limitOffer->discountPercent());
    $limitCurrency = $limitAmounts === null ? '' : $limitAmounts['currency'];
    $limitInterval = $limitOffer === null ? null : data_get(__('premium_offer.interval'), (int) $limitOffer->plan->duration_months);
    $headingId = 'creation-limit-title-'.$variant;
    $primaryClass = 'inline-flex min-h-10 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-center text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600';
    $secondaryClass = 'inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-center text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5';
@endphp

<section
    @if ($isAlert) role="alert" @endif
    aria-labelledby="{{ $headingId }}"
    data-creation-limit="{{ $creationLimit['reason'] }}"
    data-creation-limit-variant="{{ $variant }}"
    @class([
        'overflow-hidden rounded-2xl border',
        'border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]' => ! $isAlert,
        'border-warning-200 bg-warning-50 dark:border-warning-500/30 dark:bg-warning-500/10' => $isAlert,
    ])
>
    <div class="flex flex-col gap-4 p-4 sm:flex-row sm:items-start sm:gap-5 sm:p-6">
        @if ($isAlert)
            <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-warning-600 text-white shadow-theme-xs dark:bg-warning-500">
                <x-menu.icon name="warning" class="h-5 w-5" aria-hidden="true" />
            </span>
        @else
            <img
                src="{{ $gameMeta['image'] }}"
                alt=""
                width="64"
                height="64"
                class="h-16 w-16 shrink-0 rounded-2xl object-cover ring-1 ring-gray-200 dark:ring-gray-800"
            >
        @endif

        <div class="min-w-0 flex-1">
            <span @class([
                'inline-flex max-w-full items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium',
                'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300' => ! $isAlert,
                'bg-white/70 text-warning-800 dark:bg-white/5 dark:text-warning-100' => $isAlert,
            ])>
                <x-menu.icon name="lock" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                <span class="min-w-0 truncate">{{ $gameMeta['label'] }}</span>
            </span>

            <h2 id="{{ $headingId }}" @class([
                'mt-3 break-words text-lg font-semibold [overflow-wrap:anywhere]',
                'text-gray-900 dark:text-white/90' => ! $isAlert,
                'text-warning-950 dark:text-warning-50' => $isAlert,
            ])>{{ $creationLimit['title'] }}</h2>

            <p @class([
                'mt-1.5 break-words text-sm leading-6 [overflow-wrap:anywhere]',
                'text-gray-600 dark:text-gray-400' => ! $isAlert,
                'text-warning-800 dark:text-warning-100' => $isAlert,
            ])>{{ $creationLimit['message'] }}</p>

            @if ($creationLimit['renewal'])
                <p @class([
                    'mt-2 flex items-start gap-1.5 text-sm font-medium',
                    'text-gray-700 dark:text-gray-300' => ! $isAlert,
                    'text-warning-900 dark:text-warning-50' => $isAlert,
                ]) data-creation-limit-renewal>
                    <x-menu.icon name="calendar" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                    <span class="min-w-0">{{ $creationLimit['renewal'] }}</span>
                </p>
            @endif

            <div class="mt-5 flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                @foreach ($creationLimit['actions'] as $action)
                    <a
                        href="{{ $action['url'] }}"
                        class="{{ $loop->first ? $primaryClass : $secondaryClass }}"
                        data-creation-limit-action
                    >
                        <x-menu.icon :name="$action['icon']" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ $action['label'] }}</span>
                    </a>
                @endforeach
            </div>
        </div>
    </div>

    @if ($creationLimit['freeGames'] !== [])
        <div @class([
            'border-t p-4 sm:p-6',
            'border-gray-100 dark:border-gray-800' => ! $isAlert,
            'border-warning-200 dark:border-warning-500/30' => $isAlert,
        ])>
            <h3 @class([
                'text-sm font-semibold',
                'text-gray-800 dark:text-white/90' => ! $isAlert,
                'text-warning-950 dark:text-warning-50' => $isAlert,
            ])>{{ __('games.creation_gate.free_games_title') }}</h3>

            <ul class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-creation-limit-free-games>
                @foreach ($creationLimit['freeGames'] as $freeGame)
                    <li class="min-w-0">
                        <a
                            href="{{ $freeGame['url'] }}"
                            class="flex min-h-12 items-center gap-3 rounded-xl border border-gray-200 bg-white p-2 pr-3 text-sm font-medium text-gray-700 transition hover:border-brand-300 hover:bg-brand-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10"
                        >
                            <img src="{{ $freeGame['image'] }}" alt="" width="40" height="40" class="h-10 w-10 shrink-0 rounded-lg object-cover">
                            <span class="min-w-0 flex-1 break-words">{{ $freeGame['label'] }}</span>
                            <x-menu.icon name="plus" class="h-4 w-4 shrink-0 text-brand-500" aria-hidden="true" />
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($limitAmounts !== null && is_array($limitStage))
        <div class="border-t border-gray-100 bg-brand-50/60 p-4 sm:p-6 dark:border-gray-800 dark:bg-brand-500/5" data-creation-limit-offer="{{ $limitOffer->discountPercent() }}">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
                <div class="min-w-0">
                    <span class="inline-flex max-w-full items-center gap-1.5 rounded-full bg-brand-500 px-2.5 py-1 text-xs font-medium text-white">
                        <x-menu.icon name="gift" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0 truncate">{{ $limitStage['eyebrow'] }}</span>
                    </span>

                    <h3 class="mt-3 break-words text-base font-semibold text-gray-900 [overflow-wrap:anywhere] dark:text-white/90">{{ $limitStage['headline'] }}</h3>

                    <p class="mt-1.5 break-words text-sm leading-6 text-gray-600 [overflow-wrap:anywhere] dark:text-gray-400">{{ $limitStage['body'] }}</p>

                    <p class="mt-3 break-words text-sm font-semibold text-gray-900 [overflow-wrap:anywhere] dark:text-white/90">{{ __('premium_offer.plan_line') }}</p>

                    <p class="mt-1 flex flex-wrap items-baseline gap-x-2 gap-y-1">
                        <span class="sr-only">{{ __('premium_offer.price_was') }}</span>
                        <s class="text-sm text-gray-500 dark:text-gray-400">{{ \App\Support\Money::formatLocalized($limitAmounts['before_minor'], $limitCurrency) }}</s>
                        <span class="rounded-full bg-brand-100 px-2 py-0.5 text-xs font-semibold text-brand-700 dark:bg-brand-500/15 dark:text-brand-300">{{ __('premium_offer.discount_chip', ['percent' => $limitOffer->discountPercent()]) }}</span>
                    </p>

                    <p class="mt-1 break-words text-2xl font-bold text-gray-900 [overflow-wrap:anywhere] dark:text-white/90">
                        <span class="sr-only">{{ __('premium_offer.price_now') }}</span>
                        {{ \App\Support\Money::formatLocalized($limitAmounts['after_minor'], $limitCurrency) }}
                        @if ($limitInterval !== null)
                            <span class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ $limitInterval }}</span>
                        @endif
                    </p>
                </div>

                <form
                    method="POST"
                    action="{{ route('checkout.select', ['locale' => app()->getLocale()]) }}"
                    class="shrink-0"
                >
                    @csrf
                    <input type="hidden" name="plan_code" value="{{ $limitOffer->plan->code }}">
                    <input type="hidden" name="offer" value="{{ $limitOffer->public_id }}">
                    <button type="submit" class="{{ $primaryClass }} w-full sm:w-auto">
                        <x-menu.icon name="crown" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ $limitStage['cta'] }}</span>
                    </button>
                </form>
            </div>
        </div>
    @endif
</section>
