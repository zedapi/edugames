@props(['version', 'showDocument' => false])

@php
    $locale = app()->getLocale();
    $document = $version->document;
    $documentTitle = __('legal.pages.'.$document.'.title');
    $isCurrent = $version->version === \App\Support\LegalDocuments::version($document);
    $summary = $version->summaryFor($locale);
@endphp

<article class="dashboard-list-item dashboard-list-item--interactive">
    <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
        <div class="min-w-0">
            <h2 class="text-sm font-semibold text-gray-800 dark:text-white/90">
                {{ $showDocument ? $documentTitle : __('legal.version_label').' '.$version->version }}
            </h2>
            <p class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs leading-5 text-gray-500 dark:text-gray-400">
                <x-menu.icon name="calendar" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                <span>{{ __('legal.archive.effective_label') }}:</span>
                <time datetime="{{ $version->effective_at->toDateString() }}" class="font-medium text-gray-700 dark:text-gray-300">{{ \App\Support\LegalDocuments::formatDate($version->effective_at) }}</time>

                @if ($showDocument)
                    <span aria-hidden="true">&middot;</span>
                    <span>{{ __('legal.version_label') }} {{ $version->version }}</span>
                @endif
            </p>
        </div>

        @if ($isCurrent)
            <span class="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full bg-success-50 px-2.5 py-1 text-xs font-semibold text-success-700 ring-1 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20">
                <x-menu.icon name="check" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                {{ __('legal.archive.current_badge') }}
            </span>
        @endif
    </div>

    <p class="mt-3 text-sm leading-6 text-gray-600 dark:text-gray-300">
        {{ $summary ?? __('legal.archive.no_summary') }}
    </p>

    <div class="mt-2 flex flex-wrap items-center gap-x-5 gap-y-1">
        <a
            href="{{ route('legal.archive.show', ['locale' => $locale, 'document' => $document, 'version' => $version->version]) }}"
            class="inline-flex min-h-10 items-center gap-1.5 text-sm font-medium text-brand-600 transition hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300"
        >
            {{ __('legal.archive.open') }}
            <span class="sr-only">{{ $showDocument ? $documentTitle.' '.$version->version : $version->version }}</span>
            <x-menu.icon name="arrow-right" class="h-4 w-4 shrink-0" aria-hidden="true" />
        </a>

        @if ($showDocument)
            <a
                href="{{ route('legal.archive.index', ['locale' => $locale, 'document' => $document]) }}"
                class="inline-flex min-h-10 items-center gap-1.5 text-sm font-medium text-gray-600 transition hover:text-gray-800 dark:text-gray-300 dark:hover:text-white"
            >
                <x-menu.icon name="archive" class="h-4 w-4 shrink-0" aria-hidden="true" />
                {{ __('legal.archive.link') }}
                <span class="sr-only">{{ $documentTitle }}</span>
            </a>
        @endif
    </div>
</article>
