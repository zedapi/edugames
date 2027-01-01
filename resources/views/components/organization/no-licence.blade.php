@props(['organization', 'manages' => true, 'awaitsReview' => false, 'orderOpen' => false, 'ownOrderOpen' => false, 'endedOn' => null])

@php
    use App\Support\Localization;
@endphp

@if ($awaitsReview || $orderOpen)
    <div role="status" {{ $attributes->class('mb-5 flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200') }}>
        <x-menu.icon :name="$awaitsReview ? 'warning' : 'clock'" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
        <span class="min-w-0">{{ __($awaitsReview ? 'organization.console.renewal_awaiting_review' : 'organization.console.order_open') }}</span>
    </div>
@endif

@unless ($awaitsReview)
    <div {{ $attributes->class(['flex flex-col items-center gap-3', 'sm:flex-row' => $orderOpen, 'rounded-2xl border border-dashed border-gray-300 px-6 py-12 text-center dark:border-gray-700' => ! $orderOpen]) }} data-no-licence>
        @unless ($orderOpen)
            <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-white/[0.06] dark:text-gray-300">
                <x-menu.icon name="users" class="h-7 w-7" aria-hidden="true" />
            </span>
            <h2 class="text-base font-semibold text-gray-900 dark:text-white">{{ $endedOn === null ? __('organization.console.overview.no_licence') : __('organization.console.overview.licence_ended', ['date' => $endedOn->format('d.m.Y')]) }}</h2>
            @if (! $manages)
                <p class="max-w-sm text-sm text-gray-500 dark:text-gray-400">{{ __('organization.teacher.ask_administrator') }}</p>
            @elsecan('manageBilling', $organization)
                <p class="max-w-sm text-sm text-gray-500 dark:text-gray-400">{{ __('organization.console.overview.no_licence_description') }}</p>
            @endif
        @endunless
        @can('manageBilling', $organization)
            <a href="{{ Localization::path('/pricing').'?for=team&organization='.$organization->uuid }}" @class(['inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600', 'mt-1' => ! $orderOpen, 'w-full sm:w-auto' => $orderOpen])>
                <x-menu.icon name="credit-card" class="h-4 w-4" aria-hidden="true" />
                {{ __($orderOpen ? 'common.continue' : 'organization.pricing.buy') }}
            </a>
        @endcan
        @if ($orderOpen && $ownOrderOpen)
            <a href="{{ Localization::path('/payments') }}" class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl px-4 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 sm:w-auto dark:text-gray-200 dark:hover:bg-white/[0.06]">
                <x-menu.icon name="clipboard-list" class="h-4 w-4" aria-hidden="true" />
                {{ __('billing.result.cta_history') }}
            </a>
        @endif
    </div>
@endunless
