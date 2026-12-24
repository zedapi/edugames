@props([
    'open',
    'cancel',
    'title',
    'description' => '',
    'icon' => null,
    'tone' => 'danger',
    'titleId' => null,
    'showCloseButton' => true,
    'maxWidthClass' => 'max-w-[27rem]',
    'panelClass' => '',
    'closeOnBackdrop' => false,
    'closeWatcher' => false,
    'subtitle' => '',
    'initialFocus' => '[data-modal-cancel], [data-modal-actions] button',
])

@php
    // A caller that sizes the panel itself passes an empty `maxWidthClass` beside its
    // `panelClass`, so the arbitrary utility and that caller's own rule are never both
    // live on one element.
    // Two callers can render the same confirmation on one page (the header bell and the
    // notifications list), so the fallback id is unique per render, not per title.
    $resolvedTitleId = $titleId ?: 'confirm-modal-'.\Illuminate\Support\Str::random(10);
    $resolvedDescriptionId = $resolvedTitleId.'-description';
    $resolvedSubtitleId = $resolvedTitleId.'-subtitle';
    $dialogRole = $tone === 'danger' ? 'alertdialog' : 'dialog';

    $iconClasses = match ($tone) {
        'primary' => 'bg-brand-50 text-brand-600 ring-brand-100/70 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20',
        'warning' => 'bg-warning-50 text-warning-600 ring-warning-100/70 dark:bg-warning-500/10 dark:text-warning-200 dark:ring-warning-500/20',
        default => 'bg-error-50 text-error-600 ring-error-100/70 dark:bg-error-500/10 dark:text-error-200 dark:ring-error-500/20',
    };

    $resolvedIcon = $icon ?: ($tone === 'danger' ? 'trash-can' : null);
    $hasBody = $resolvedIcon || $description !== '' || trim((string) $slot) !== '';
@endphp

<template x-teleport="body">
    <div
        x-data="uiModal({ close() { {{ $cancel }} }, initialFocus: {{ \Illuminate\Support\Js::from($initialFocus) }}, closeWatcher: {{ $closeWatcher ? 'true' : 'false' }} })"
        x-effect="sync(Boolean({{ $open }}))"
        x-show="{{ $open }}"
        x-cloak
        x-on:keydown.escape.window="requestClose()"
        x-on:keydown.tab="trapFocus($event)"
        @if ($closeOnBackdrop) x-on:click="requestClose()" @endif
        class="fixed inset-0 z-[100120] flex items-center justify-center overflow-y-auto px-4 py-6 print:hidden"
        style="display: none;"
    >
        {{-- The dim sits on its own layer: fading the wrapper would fade the dialog with it,
             and the page behind showed through the panel for the length of the transition. --}}
        <div
            class="fixed inset-0 bg-gray-950/55 backdrop-blur-sm"
            aria-hidden="true"
            x-show="{{ $open }}"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
        ></div>

        <div
            x-ref="dialog"
            {{-- Alpine hands x-transition to the x-show on the same element, so
                 without this the enter/leave pair below never runs. --}}
            x-show="{{ $open }}"
            {{-- The panel scales but never fades: the dim carries the fade, and a panel
                 at partial opacity shows the page through itself for the whole enter. --}}
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="scale-95"
            x-transition:enter-end="scale-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="scale-100"
            x-transition:leave-end="scale-95"
            class="relative flex w-full {{ $maxWidthClass }} flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white text-left shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900{{ $panelClass === '' ? '' : ' '.$panelClass }}"
            role="{{ $dialogRole }}"
            aria-modal="true"
            aria-labelledby="{{ $resolvedTitleId }}"
            @if ($hasBody) aria-describedby="{{ $subtitle === '' ? $resolvedDescriptionId : $resolvedSubtitleId }}" @endif
            tabindex="-1"
            @click.stop
        >
            <div class="flex shrink-0 items-center justify-between gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
@if ($subtitle === '')
                <h3 id="{{ $resolvedTitleId }}" class="min-w-0 text-base font-semibold leading-6 text-gray-900 dark:text-white sm:text-lg">
                    {{ $title }}
                </h3>
@else
                <div class="min-w-0">
                    <h3 id="{{ $resolvedTitleId }}" data-modal-title class="text-base font-semibold leading-6 text-gray-900 dark:text-white sm:text-lg">
                        {{ $title }}
                    </h3>
                    <p id="{{ $resolvedSubtitleId }}" data-modal-subtitle class="text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $subtitle }}</p>
                </div>
@endif

                @if ($showCloseButton)
                    <button
                        type="button"
                        @click="requestClose()"
                        aria-label="{{ __('navigation.close') }}"
                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-500 transition hover:bg-gray-50 hover:text-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-700 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-white"
                    >
                        <x-menu.icon name="x" class="h-4 w-4" />
                    </button>
                @endif
            </div>

            @if ($hasBody)
                <div data-modal-body class="flex min-h-0 items-start gap-4 px-5 py-5">
                    @if ($resolvedIcon)
                        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl ring-4 {{ $iconClasses }}">
                            <x-menu.icon :name="$resolvedIcon" class="h-5 w-5" />
                        </div>
                    @endif

                    {{-- The body is a flex item, so without `grow` it is sized by its own
                         content and leaves the panel's remaining width empty beside it. --}}
                    <div id="{{ $resolvedDescriptionId }}" class="min-w-0 grow pt-0.5 text-sm leading-6 text-gray-600 dark:text-gray-300">
                        @if ($description !== '')
                            <p>{{ $description }}</p>
                        @endif

                        @if (trim((string) $slot) !== '')
                            <div @class(['mt-2' => $description !== ''])>
                                {{ $slot }}
                            </div>
                        @endif
                    </div>
                </div>
            @endif

            <div data-modal-actions class="flex shrink-0 flex-col gap-3 border-t border-gray-100 px-5 py-4 dark:border-gray-800 sm:flex-row sm:justify-end sm:[&>*]:w-auto sm:[&_button]:w-auto">
                {{ $actions }}
            </div>
        </div>
    </div>
</template>
