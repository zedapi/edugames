@extends('layouts.app')

@section('content')
    @php
        $locale = app()->getLocale();
        $resetUrl = route('library.index', ['locale' => $locale]);

        // What the reader is filtering by, as removable chips: six controls do not
        // say it, and the hub already shows the applied set this way.
        $appliedQuery = array_filter([
            'grade' => $filters['grade'],
            'subject' => $filters['subject'],
            'type' => $filters['type'],
            'lang' => $filters['language'],
            'q' => $filters['q'],
        ], static fn ($value): bool => $value !== null && $value !== '' && $value !== 'all');

        $chipLabel = static function (string $key, $value) use ($options): string {
            return match ($key) {
                'grade' => __('library.filters.grade').': '.$value,
                'subject' => __('library.filters.subject').': '.(collect($options['subjects'])->firstWhere('value', $value)['label'] ?? $value),
                'type' => __('library.filters.type').': '.(collect($options['types'])->firstWhere('value', $value)['label'] ?? $value),
                'lang' => __('library.filters.language').': '.strtoupper((string) $value),
                default => __('library.filters.search').': '.$value,
            };
        };
    @endphp

    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header">
                <x-page-header
                    icon="library"
                    :title="__('library.title')"
                    :description="__('library.subtitle')"
                />
            </div>

            {{-- Every filter lives in the query string, so a result is linkable and crawlable. --}}
            <form method="GET" action="{{ $resetUrl }}" class="library-filters">
                {{-- Six controls plus the actions row fill a phone screen, which pushed every
                     card below the fold. The block collapses under its own button there and
                     stays open from 640px up, where the grid is two columns. --}}
                <button type="button" class="library-filters__toggle" data-library-filters-toggle
                    aria-expanded="true" aria-controls="library-filters-body">
                    <span class="library-filters__toggle-label">
                        <x-menu.icon name="filter" class="h-4 w-4" aria-hidden="true" />
                        {{ __('library.filters.toggle') }}
                    </span>
                    <x-menu.icon name="chevron-down" class="library-filters__toggle-chevron h-4 w-4" aria-hidden="true" />
                </button>

                <div class="library-filters__body" id="library-filters-body" data-library-filters-body>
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

                @if ($appliedQuery !== [])
                    <ul class="library-filters__chips" aria-label="{{ __('library.filters.applied') }}">
                        @foreach ($appliedQuery as $chipKey => $chipValue)
                            <li>
                                <a
                                    href="{{ $resetUrl.'?'.http_build_query(collect($appliedQuery)->except($chipKey)->merge(['sort' => $filters['sort']])->all()) }}"
                                    class="library-chip library-chip--applied"
                                    aria-label="{{ __('library.filters.remove', ['filter' => $chipLabel($chipKey, $chipValue)]) }}"
                                >
                                    {{ $chipLabel($chipKey, $chipValue) }}
                                    <x-menu.icon name="x" class="h-3.5 w-3.5" aria-hidden="true" />
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif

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
                </div>
            </form>

            {{-- Inline and synchronous: the block is hidden before the first paint, so a phone
                 never shows the filters and then drops them. Without JavaScript nothing is
                 hidden and every filter stays reachable. --}}
            <script nonce="{{ $cspNonce }}">
                (() => {
                    const body = document.querySelector('[data-library-filters-body]');
                    const toggle = document.querySelector('[data-library-filters-toggle]');

                    if (!body || !toggle) {
                        return;
                    }

                    const wide = window.matchMedia('(min-width: 640px)');
                    const set = (open) => {
                        body.hidden = !open;
                        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                    };

                    set(wide.matches);
                    toggle.addEventListener('click', () => set(body.hidden));
                    wide.addEventListener('change', (event) => set(event.matches));
                })();
            </script>

            @if ($cards !== [])
                <div class="dashboard-surface-body">
                    <div class="library-grid">
                        @foreach ($cards as $card)
                            @include('pages.library.partials.book-card', ['card' => $card, 'showLanguage' => $filters['language'] === 'all'])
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
