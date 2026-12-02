@php
    $locale = app()->getLocale();
    $documentUrl = route('legal.'.$document, ['locale' => $locale]);
    $archiveUrl = route('legal.archive.index', ['locale' => $locale, 'document' => $document]);
    $effectiveOn = \App\Support\LegalDocuments::formatDate($version->effective_at);
    $sections = $snapshot['sections'] ?? [];
@endphp

@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="clock" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ $title }}</h1>
                        </div>
                    </div>

                    @if ($snapshot !== null)
                        <p class="dashboard-page-subtitle">{{ $snapshot['description'] ?? __('legal.default_description') }}</p>
                    @endif
                </div>

                <div class="dashboard-page-actions">
                    <a
                        href="{{ $documentUrl }}"
                        class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                    >
                        <x-menu.icon name="arrow-left" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        {{ __('legal.archive.current_document') }}
                    </a>

                    <a
                        href="{{ $archiveUrl }}"
                        class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                    >
                        <x-menu.icon name="archive" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        {{ __('legal.archive.link') }}
                    </a>
                </div>
            </div>

            @if ($snapshot === null)
                <div class="dashboard-empty-state">
                    <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                        <x-menu.icon name="globe" class="h-8 w-8" aria-hidden="true" />
                    </div>
                    <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">{{ __('legal.archive.missing_locale_title') }}</h2>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('legal.archive.missing_locale_text') }}</p>
                </div>
            @else
                <div class="dashboard-surface-body">
                    @if ($isCurrent)
                        <p class="mb-6 flex w-full max-w-3xl items-start gap-3 rounded-2xl border border-success-200 bg-success-50 p-4 text-sm leading-6 text-success-700 dark:border-success-500/30 dark:bg-success-500/10 dark:text-success-200">
                            <x-menu.icon name="check" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                            <span class="min-w-0">{{ __('legal.archive.current_notice', ['date' => $effectiveOn]) }}</span>
                        </p>
                    @else
                        <p class="mb-6 flex w-full max-w-3xl items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm leading-6 text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                            <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                            <span class="min-w-0">{{ __('legal.archive.past_notice', ['date' => $effectiveOn]) }}</span>
                        </p>
                    @endif

                    @include('pages.legal.partials.document-body')
                </div>
            @endif

            <x-legal.document-meta>
                <span>{{ __('legal.version_label') }}: <span class="font-medium text-gray-700 dark:text-gray-300">{{ $version->version }}</span></span>
                <span>{{ __('legal.archive.effective_label') }}: <time datetime="{{ $version->effective_at->toDateString() }}" class="font-medium text-gray-700 dark:text-gray-300">{{ $effectiveOn }}</time></span>
            </x-legal.document-meta>
        </section>
    </div>
@endsection
