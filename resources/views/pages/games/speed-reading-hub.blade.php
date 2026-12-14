@extends('layouts.app')

@section('content')
    @php
        $user = auth()->user();
        $hubUrl = route('games.speed-reading.hub', ['locale' => $locale]);

        $fieldClass = 'h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90';
        $buttonClass = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5';
        $brandButtonClass = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600';

        $scopePublic = \App\Services\Reading\ReadingPassageService::SCOPE_PUBLIC;
        $scopeMine = \App\Services\Reading\ReadingPassageService::SCOPE_MINE;
        $tabQuery = $tab === $scopeMine ? ['tab' => $tab] : [];

        $appliedFilters = array_filter([
            'q' => $search,
            'language' => $language,
            'grade' => $grade,
        ], fn ($value): bool => trim((string) $value) !== '');

        $tabs = [[
            'key' => $scopePublic,
            'label' => __('games.public_label'),
            'icon' => 'shield-check',
            'url' => route('games.speed-reading.hub', ['locale' => $locale, ...$appliedFilters]),
            'active' => $tab === $scopePublic,
        ]];

        if (auth()->check()) {
            $tabs[] = [
                'key' => $scopeMine,
                'label' => __('speed_reading.filters.mine'),
                'icon' => 'user-profile',
                'url' => route('games.speed-reading.hub', ['locale' => $locale, 'tab' => $scopeMine, ...$appliedFilters]),
                'active' => $tab === $scopeMine,
            ];
        }

        $languageNames = collect(\App\Support\ContentLanguages::all())
            ->keyBy('code')
            ->map(fn (array $entry): string => (string) $entry['native'])
            ->all();
    @endphp

    @include('partials.form-feedback')

    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <div class="dashboard-header-bar">
                    @include('pages.games.partials.hub-header', [
                        'title' => __('speed_reading.hub_title'),
                        'description' => __('speed_reading.hub_description'),
                    ])

                    @if (count($tabs) > 1)
                        {{-- Links, not an ARIA tablist: each tab loads its own page of
                             passages, so there is no panel to control. --}}
                        <x-ui.tabs
                            state=""
                            :items="$tabs"
                            :aria-label="__('speed_reading.filters.tabs_label')"
                        />
                    @endif

                    @auth
                        <div class="dashboard-page-actions">
                            {{-- Both routes sit in the header's action cell: a second row
                                 under the title left a band of empty page beside it. --}}
                            <a
                                href="{{ route('games.speed-reading.history', ['locale' => $locale]) }}"
                                class="inline-flex min-h-10 min-w-0 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 active:bg-gray-100 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5 dark:active:bg-white/10 sm:px-4"
                            >
                                <x-menu.icon name="clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="text-center leading-tight">{{ __('speed_reading.actions.history_short') }}</span>
                            </a>

                            @include('pages.games.partials.hub-create-action', [
                                'createUrl' => route('games.speed-reading.create', ['locale' => $locale]),
                                'createLabel' => __('speed_reading.actions.new_passage'),
                                'createGate' => null,
                                'createClass' => '',
                            ])
                        </div>
                    @endauth
                </div>

                <form method="GET" action="{{ $hubUrl }}" class="mt-4 grid grid-cols-1 gap-3 rounded-2xl bg-gray-50 p-3 dark:bg-white/[0.03] sm:grid-cols-2 sm:p-4 lg:flex lg:flex-nowrap lg:items-center">
                    @if ($tabQuery !== [])
                        <input type="hidden" name="tab" value="{{ $tab }}">
                    @endif

                    <div class="min-w-0 sm:col-span-2 lg:flex-1">
                        <label class="sr-only" for="passage-search">{{ __('speed_reading.actions.search') }}</label>
                        <input
                            id="passage-search"
                            type="search"
                            name="q"
                            value="{{ $search }}"
                            class="{{ $fieldClass }}"
                            placeholder="{{ __('speed_reading.filters.search_placeholder') }}"
                        >
                    </div>

                    <div class="min-w-0 lg:w-52 lg:shrink-0">
                        <label class="sr-only" for="passage-language-filter">{{ __('speed_reading.fields.language') }}</label>
                        <select id="passage-language-filter" name="language" class="{{ $fieldClass }}">
                            <option value="">{{ __('speed_reading.filters.all_languages') }}</option>
                            @foreach (\App\Support\ContentLanguages::all() as $entry)
                                <option value="{{ $entry['code'] }}" @selected($language === $entry['code'])>{{ $entry['native'] }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if ($grades !== [])
                        <div class="min-w-0 lg:w-44 lg:shrink-0">
                            <label class="sr-only" for="passage-grade-filter">{{ __('speed_reading.fields.grade') }}</label>
                            <select id="passage-grade-filter" name="grade" class="{{ $fieldClass }}">
                                <option value="">{{ __('speed_reading.filters.all_grades') }}</option>
                                @foreach ($grades as $gradeOption)
                                    <option value="{{ $gradeOption }}" @selected($grade === $gradeOption)>{{ $gradeOption }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <div class="flex flex-wrap items-center gap-2 sm:col-span-2 lg:shrink-0">
                        <button type="submit" class="{{ $brandButtonClass }}">
                            <x-menu.icon name="search" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.actions.search') }}
                        </button>

                        @if ($appliedFilters !== [])
                            <a href="{{ route('games.speed-reading.hub', ['locale' => $locale, ...$tabQuery]) }}" class="{{ $buttonClass }}">
                                <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                                {{ __('speed_reading.filters.clear') }}
                            </a>
                        @endif
                    </div>
                </form>

                @if ($appliedFilters !== [])
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        @foreach ($appliedFilters as $field => $value)
                            @php
                                $remaining = $appliedFilters;
                                unset($remaining[$field]);
                                $chipLabel = $field === 'language' ? ($languageNames[$value] ?? strtoupper((string) $value)) : (string) $value;
                            @endphp
                            <a
                                href="{{ route('games.speed-reading.hub', ['locale' => $locale, ...$tabQuery, ...$remaining]) }}"
                                class="inline-flex min-h-10 items-center gap-1.5 rounded-full bg-gray-100 px-3 py-1.5 text-xs font-medium text-gray-700 transition hover:bg-gray-200 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                            >
                                <span class="max-w-[12rem] truncate">{{ $chipLabel }}</span>
                                <x-menu.icon name="x" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            </a>
                        @endforeach
                    </div>
                @endif
            </div>

            @if ($passages->isEmpty())
                <div class="dashboard-empty-state">
                    <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                        <x-menu.icon :name="$appliedFilters !== [] ? 'filter' : 'book-open'" class="h-7 w-7 text-brand-500" aria-hidden="true" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">
                        {{ $appliedFilters !== [] ? __('speed_reading.list.empty_filtered_title') : ($tab === \App\Services\Reading\ReadingPassageService::SCOPE_MINE ? __('speed_reading.list.empty_mine_title') : __('speed_reading.list.empty_title')) }}
                    </h2>
                    <p class="mt-2 max-w-md text-sm text-gray-600 dark:text-gray-400">
                        {{ $appliedFilters !== [] ? __('speed_reading.list.empty_filtered') : ($tab === \App\Services\Reading\ReadingPassageService::SCOPE_MINE ? __('speed_reading.list.empty_mine') : __('speed_reading.list.empty')) }}
                    </p>

                    @if ($appliedFilters !== [])
                        <a href="{{ route('games.speed-reading.hub', ['locale' => $locale, ...$tabQuery]) }}" class="{{ $buttonClass }} mt-5">
                            <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.filters.clear') }}
                        </a>
                    @else
                        @auth
                            <a href="{{ route('games.speed-reading.create', ['locale' => $locale]) }}" class="{{ $brandButtonClass }} mt-5">
                                <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                                {{ __('speed_reading.actions.new_passage') }}
                            </a>
                        @else
                            <a href="{{ \App\Support\Localization::path('/login') }}" class="{{ $brandButtonClass }} mt-5">
                                <x-menu.icon name="user-profile" class="h-4 w-4" aria-hidden="true" />
                                {{ __('auth.sign_in') }}
                            </a>
                        @endauth
                    @endif
                </div>
            @else
                <div class="dashboard-surface-body">
                    <div class="grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                        @foreach ($passages as $passage)
                            @include('pages.games.partials.speed-reading-passage-card', [
                                'passage' => $passage,
                                'locale' => $locale,
                                'languageNames' => $languageNames,
                                'cardImage' => $cardImages[$passage->public_id] ?? \App\Services\Reading\ReadingPassageService::catalogImageUrl(),
                            ])
                        @endforeach
                    </div>
                </div>

                @if ($passages->hasPages())
                    <div class="border-t border-gray-100 px-5 py-4 dark:border-gray-800">
                        {{ $passages->links() }}
                    </div>
                @endif
            @endif

        </section>
    </div>
@endsection
