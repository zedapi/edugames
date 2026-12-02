@php
    $pageData = trans('legal.pages.'.$page);
    $sections = $pageData['sections'] ?? [];
    $pageIcon = $pageData['icon'] ?? 'article';
    $pageDescription = $pageData['description'] ?? __('legal.default_description');
    $pageVersion = \App\Support\LegalDocuments::version($page);
    $pageUpdated = \App\Support\LegalDocuments::updatedOn($page);
    // The same map the archived snapshot is rendered with, so the published page and the
    // published snapshot can never substitute two different numbers.
    $placeholders = \App\Support\LegalDocuments::placeholders();
    $sections = array_map(static fn (array $section): array => [
        'title' => $section['title'] ?? '',
        'body' => strtr($section['body'] ?? '', $placeholders),
        'items' => array_map(static fn (string $item): string => strtr($item, $placeholders), $section['items'] ?? []),
    ], $sections);
@endphp

@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon :name="$pageIcon" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ $pageData['title'] ?? $title }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ $pageDescription }}</p>
                </div>
            </div>

            <div class="dashboard-surface-body">
                @include('pages.legal.partials.document-body')
            </div>

            <x-legal.document-meta>
                @if ($pageUpdated !== '')
                    <span>{{ __('legal.updated_label') }}: <span class="font-medium text-gray-700 dark:text-gray-300">{{ $pageUpdated }}</span></span>
                @endif

                @if ($pageVersion !== '')
                    <span>{{ __('legal.version_label') }}: <span class="font-medium text-gray-700 dark:text-gray-300">{{ $pageVersion }}</span></span>
                @endif

                <a
                    href="{{ route('legal.archive.index', ['locale' => app()->getLocale(), 'document' => $page]) }}"
                    class="inline-flex items-center gap-1.5 font-medium text-gray-600 transition hover:text-gray-800 dark:text-gray-300 dark:hover:text-white"
                >
                    <x-menu.icon name="archive" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    {{ __('legal.archive.link') }}
                </a>
            </x-legal.document-meta>
        </section>
    </div>
@endsection
