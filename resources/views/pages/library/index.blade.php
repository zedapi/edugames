@extends('layouts.app')

@section('content')
    @php
        $locale = app()->getLocale();
        $resetUrl = route('library.index', ['locale' => $locale]);
    @endphp

    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="library" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('library.title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('library.subtitle') }}</p>
                </div>
            </div>

            {{-- Every filter lives in the query string, so a result is linkable and crawlable. --}}
            <form method="GET" action="{{ $resetUrl }}" class="library-filters">
                <div class="library-filters__grid">
                    <label class="library-field">
                        <span class="library-field__label">
                            <x-menu.icon name="library" class="h-4 w-4" aria-hidden="true" />
                            {{ __('library.filters.grade') }}
                        </span>
                        <select name="grade" class="library-field__control">
                            <option value="">{{ __('library.filters.all_grades') }}</option>
                            @foreach ($options['grades'] as $option)
                                <option value="{{ $option['value'] }}" @selected($filters['grade'] === $option['value'])>
                                    {{ $option['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label class="library-field">
                        <span class="library-field__label">
                            <x-menu.icon name="book-open" class="h-4 w-4" aria-hidden="true" />
                            {{ __('library.filters.subject') }}
                        </span>
                        <select name="subject" class="library-field__control">
                            <option value="">{{ __('library.filters.all_subjects') }}</option>
                            @foreach ($options['subjects'] as $option)
                                <option value="{{ $option['value'] }}" @selected($filters['subject'] === $option['value'])>
                                    {{ $option['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label class="library-field">
                        <span class="library-field__label">
                            <x-menu.icon name="filter" class="h-4 w-4" aria-hidden="true" />
                            {{ __('library.filters.type') }}
                        </span>
                        <select name="type" class="library-field__control">
                            <option value="">{{ __('library.filters.all_types') }}</option>
                            @foreach ($options['types'] as $option)
                                <option value="{{ $option['value'] }}" @selected($filters['type'] === $option['value'])>
                                    {{ $option['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label class="library-field">
                        <span class="library-field__label">
                            <x-menu.icon name="filter" class="h-4 w-4" aria-hidden="true" />
                            {{ __('library.filters.language') }}
                        </span>
                        <select name="lang" class="library-field__control">
                            @foreach ($options['languages'] as $option)
                                <option value="{{ $option['value'] }}" @selected($filters['language'] === $option['value'])>
                                    {{ $option['label'] }}
                                </option>
                            @endforeach
                            <option value="all" @selected($filters['language'] === 'all')>
                                {{ __('library.filters.all_languages') }}
                            </option>
                        </select>
                    </label>

                    <label class="library-field library-field--search">
                        <span class="library-field__label">
                            <x-menu.icon name="search" class="h-4 w-4" aria-hidden="true" />
                            {{ __('library.filters.search') }}
                        </span>
                        {{-- 16px below md, or iOS zooms the page on focus. --}}
                        <input type="search" name="q" value="{{ $filters['q'] }}"
                            placeholder="{{ __('library.filters.search_placeholder') }}"
                            class="library-field__control">
                    </label>

                    <label class="library-field">
                        <span class="library-field__label">
                            <x-menu.icon name="filter" class="h-4 w-4" aria-hidden="true" />
                            {{ __('library.sort.label') }}
                        </span>
                        <select name="sort" class="library-field__control">
                            @foreach (\App\Services\Library\LibraryCatalogueService::SORTS as $sortOption)
                                <option value="{{ $sortOption }}" @selected($filters['sort'] === $sortOption)>
                                    {{ __('library.sort.'.$sortOption) }}
                                </option>
                            @endforeach
                        </select>
                    </label>
                </div>

                <div class="library-filters__actions">
                    <button type="submit" class="library-button library-button--primary">
                        <x-menu.icon name="search" class="h-4 w-4" aria-hidden="true" />
                        {{ __('library.filters.apply') }}
                    </button>
                    <a href="{{ $resetUrl }}" class="library-button">
                        <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                        {{ __('library.filters.reset') }}
                    </a>
                </div>
            </form>

            @if ($cards !== [])
                <div class="dashboard-surface-body">
                    <div class="library-grid">
                        @foreach ($cards as $card)
                            @include('pages.library.partials.book-card', ['card' => $card])
                        @endforeach
                    </div>
                </div>

                @if ($books->hasPages())
                    <div class="dashboard-surface-footer">
                        {{ $books->links() }}
                    </div>
                @endif
            @else
                <div class="dashboard-empty-state">
                    <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                        <x-menu.icon name="library" class="h-7 w-7" aria-hidden="true" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-800 dark:text-white/90">
                        {{ $catalogueEmpty ? __('library.empty.catalogue_title') : __('library.empty.title') }}
                    </h2>
                    <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">
                        {{ $catalogueEmpty ? __('library.empty.catalogue_hint') : __('library.empty.hint') }}
                    </p>
                    @unless ($catalogueEmpty)
                        <a href="{{ $resetUrl }}" class="library-button mt-5">
                            <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                            {{ __('library.filters.reset') }}
                        </a>
                    @endunless
                </div>
            @endif
        </section>
    </div>
@endsection
