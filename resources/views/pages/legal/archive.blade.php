@php
    $locale = app()->getLocale();
    $documentUrl = route('legal.'.$document, ['locale' => $locale]);
    $onlyCurrent = $versions->count() === 1 && $versions->first()->version === \App\Support\LegalDocuments::version($document);
@endphp

@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="archive" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ $title }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('legal.archive.description', ['document' => $documentTitle]) }}</p>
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
                        href="{{ route('legal.archive.changes', ['locale' => $locale]) }}"
                        class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                    >
                        <x-menu.icon name="list" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        {{ __('legal.archive.changes.title') }}
                    </a>
                </div>
            </div>

            @if ($versions->isEmpty())
                <div class="dashboard-empty-state">
                    <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                        <x-menu.icon name="archive" class="h-8 w-8" aria-hidden="true" />
                    </div>
                    <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">{{ __('legal.archive.empty_title') }}</h2>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('legal.archive.empty_text') }}</p>
                </div>
            @else
                @if ($onlyCurrent)
                    <p class="mb-4 flex items-start gap-3 rounded-2xl border border-gray-200 bg-gray-50 p-4 text-sm leading-6 text-gray-600 dark:border-gray-700 dark:bg-white/5 dark:text-gray-300">
                        <x-menu.icon name="info" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ __('legal.archive.only_current') }}</span>
                    </p>
                @endif

                <div class="dashboard-list">
                    @foreach ($versions as $version)
                        <x-legal.version-card :version="$version" />
                    @endforeach
                </div>
            @endif
        </section>
    </div>
@endsection
