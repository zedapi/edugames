@props(['announcement'])

@php
    $type = in_array($announcement['type'] ?? 'info', ['info', 'success', 'warning', 'danger'], true)
        ? $announcement['type']
        : 'info';

    $cardClass = [
        'info' => 'border-brand-200 bg-brand-50 ring-brand-100 dark:border-brand-500/30 dark:bg-brand-500/15 dark:ring-brand-500/20',
        'success' => 'border-success-200 bg-success-50 ring-success-100 dark:border-success-500/30 dark:bg-success-500/15 dark:ring-success-500/20',
        'warning' => 'border-warning-200 bg-warning-50 ring-warning-100 dark:border-warning-500/30 dark:bg-warning-500/15 dark:ring-warning-500/20',
        'danger' => 'border-error-200 bg-error-50 ring-error-100 dark:border-error-500/30 dark:bg-error-500/15 dark:ring-error-500/20',
    ][$type];

    $iconClass = [
        'info' => 'bg-brand-600 text-white ring-brand-700/10 dark:bg-brand-500 dark:ring-brand-300/20',
        'success' => 'bg-success-600 text-white ring-success-700/10 dark:bg-success-500 dark:ring-success-300/20',
        'warning' => 'bg-warning-600 text-white ring-warning-700/10 dark:bg-warning-500 dark:ring-warning-300/20',
        'danger' => 'bg-error-600 text-white ring-error-700/10 dark:bg-error-500 dark:ring-error-300/20',
    ][$type];

    $titleClass = [
        'info' => 'text-brand-950 dark:text-brand-50',
        'success' => 'text-success-950 dark:text-success-50',
        'warning' => 'text-warning-950 dark:text-warning-50',
        'danger' => 'text-error-950 dark:text-error-50',
    ][$type];

    $bodyClass = [
        'info' => 'text-brand-800 dark:text-brand-100',
        'success' => 'text-success-800 dark:text-success-100',
        'warning' => 'text-warning-800 dark:text-warning-100',
        'danger' => 'text-error-800 dark:text-error-100',
    ][$type];

    $actionClass = [
        'info' => 'bg-brand-600 text-white hover:bg-brand-700 focus-visible:outline-brand-600 dark:bg-brand-500 dark:hover:bg-brand-600',
        'success' => 'bg-success-600 text-white hover:bg-success-700 focus-visible:outline-success-600 dark:bg-success-500 dark:hover:bg-success-600',
        'warning' => 'bg-warning-600 text-white hover:bg-warning-700 focus-visible:outline-warning-600 dark:bg-warning-500 dark:hover:bg-warning-600',
        'danger' => 'bg-error-600 text-white hover:bg-error-700 focus-visible:outline-error-600 dark:bg-error-500 dark:hover:bg-error-600',
    ][$type];

    $closeClass = [
        'info' => 'text-brand-700 hover:bg-brand-100 focus-visible:outline-brand-600 dark:text-brand-100 dark:hover:bg-brand-500/25',
        'success' => 'text-success-700 hover:bg-success-100 focus-visible:outline-success-600 dark:text-success-100 dark:hover:bg-success-500/25',
        'warning' => 'text-warning-700 hover:bg-warning-100 focus-visible:outline-warning-600 dark:text-warning-100 dark:hover:bg-warning-500/25',
        'danger' => 'text-error-700 hover:bg-error-100 focus-visible:outline-error-600 dark:text-error-100 dark:hover:bg-error-500/25',
    ][$type];

    $iconName = [
        'info' => 'info',
        'success' => 'check',
        'warning' => 'warning',
        'danger' => 'x',
    ][$type];
@endphp

<section
    x-data="dashboardAnnouncement(@js($announcement))"
    x-show="visible"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    role="region"
    aria-label="{{ __('dashboard.announcement_region_label') }}"
    class="overflow-hidden rounded-2xl border p-4 ring-1 sm:p-5 {{ $cardClass }}"
>
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center">
        <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl shadow-theme-xs ring-1 {{ $iconClass }}">
            <x-menu.icon :name="$iconName" class="h-5 w-5" aria-hidden="true" />
        </span>

        <div class="min-w-0 flex-1">
            <p class="break-words text-sm font-semibold leading-5 [overflow-wrap:anywhere] sm:text-[0.9375rem] {{ $titleClass }}">
                {{ $announcement['title'] }}
            </p>
            @if (filled($announcement['body'] ?? null))
                <p class="mt-1 break-words text-[13px] leading-5 [overflow-wrap:anywhere] sm:text-sm {{ $bodyClass }}">
                    {{ $announcement['body'] }}
                </p>
            @endif
        </div>

        <div class="flex shrink-0 items-center gap-2 sm:justify-end">
            @if (filled($announcement['linkUrl'] ?? null))
                <a
                    href="{{ $announcement['linkUrl'] }}"
                    @if ($announcement['linkExternal'] ?? false) target="_blank" rel="noopener noreferrer" @endif
                    class="inline-flex min-h-10 flex-1 items-center justify-center gap-2 rounded-lg px-4 text-sm font-semibold shadow-theme-xs transition focus-visible:outline-none focus-visible:outline-2 focus-visible:outline-offset-2 sm:flex-none {{ $actionClass }}"
                >
                    <x-menu.icon :name="($announcement['linkExternal'] ?? false) ? 'external-link' : 'arrow-right'" class="h-4 w-4" aria-hidden="true" />
                    {{ $announcement['linkLabel'] }}
                </a>
            @endif

            @if ($announcement['dismissible'] ?? false)
                <button
                    type="button"
                    x-on:click="dismiss()"
                    x-bind:disabled="dismissing"
                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg transition focus-visible:outline-none focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-60 {{ $closeClass }}"
                    aria-label="{{ __('dashboard.announcement_dismiss') }}"
                >
                    <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                </button>
            @endif
        </div>
    </div>
</section>
