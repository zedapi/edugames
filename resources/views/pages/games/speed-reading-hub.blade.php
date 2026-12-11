@extends('layouts.app')

@section('content')
    @php
        $user = auth()->user();
        $hubUrl = route('games.speed-reading.hub', ['locale' => $locale]);

        $fieldClass = 'h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90';
        $buttonClass = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5';
        $brandButtonClass = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600';

        $appliedFilters = array_filter([
            'q' => $search,
            'language' => $language,
            'grade' => $grade,
        ], fn ($value): bool => trim((string) $value) !== '');

        $languageNames = collect(\App\Support\ContentLanguages::all())
            ->keyBy('code')
            ->map(fn (array $entry): string => (string) $entry['native'])
            ->all();
    @endphp

    @include('partials.form-feedback')

    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                @include('pages.games.partials.hub-header', [
                    'title' => __('speed_reading.hub_title'),
                    'description' => __('speed_reading.hub_description'),
                    'headerIcon' => 'book-open',
                    ...(auth()->check() ? [
                        'createUrl' => route('games.speed-reading.create', ['locale' => $locale]),
                        'createLabel' => __('speed_reading.actions.new_passage'),
                        'secondaryActions' => [
                            [
                                'url' => route('games.speed-reading.history', ['locale' => $locale]),
                                'label' => __('speed_reading.actions.history_short'),
                                'icon' => 'clock',
                            ],
                        ],
                    ] : []),
                ])

                <form method="GET" action="{{ $hubUrl }}" class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:flex lg:flex-wrap lg:items-center">
                    <div class="sm:col-span-2 lg:w-72">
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

                    <div class="lg:w-48">
                        <label class="sr-only" for="passage-language-filter">{{ __('speed_reading.fields.language') }}</label>
                        <select id="passage-language-filter" name="language" class="{{ $fieldClass }}">
                            <option value="">{{ __('speed_reading.filters.all_languages') }}</option>
                            @foreach (\App\Support\ContentLanguages::all() as $entry)
                                <option value="{{ $entry['code'] }}" @selected($language === $entry['code'])>{{ $entry['native'] }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if ($grades !== [])
                        <div class="lg:w-40">
                            <label class="sr-only" for="passage-grade-filter">{{ __('speed_reading.fields.grade') }}</label>
                            <select id="passage-grade-filter" name="grade" class="{{ $fieldClass }}">
                                <option value="">{{ __('speed_reading.filters.all_grades') }}</option>
                                @foreach ($grades as $gradeOption)
                                    <option value="{{ $gradeOption }}" @selected($grade === $gradeOption)>{{ $gradeOption }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <div class="flex flex-wrap items-center gap-2 sm:col-span-2 lg:col-span-1">
                        <button type="submit" class="{{ $brandButtonClass }}">
                            <x-menu.icon name="search" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.actions.search') }}
                        </button>

                        @if ($appliedFilters !== [])
                            <a href="{{ $hubUrl }}" class="{{ $buttonClass }}">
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
                                href="{{ route('games.speed-reading.hub', ['locale' => $locale, ...$remaining]) }}"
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
                <div class="rounded-2xl border border-dashed border-gray-200 px-5 py-12 text-center dark:border-gray-700">
                    <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-200">
                        <x-menu.icon name="book-open" class="h-6 w-6" aria-hidden="true" />
                    </div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('speed_reading.list.empty') }}</p>

                    @auth
                        <a href="{{ route('games.speed-reading.create', ['locale' => $locale]) }}" class="{{ $brandButtonClass }} mt-5">
                            <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.actions.new_passage') }}
                        </a>
                    @endauth
                </div>
            @else
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($passages as $passage)
                        @php $isOwn = $user && (int) $passage->user_id === (int) $user->getKey(); @endphp
                        <article class="flex min-w-0 flex-col gap-3 rounded-2xl border border-gray-200 bg-white p-4 shadow-theme-xs transition hover:border-brand-200 dark:border-gray-800 dark:bg-white/[0.03] dark:hover:border-brand-500/30">
                            <div class="flex items-start justify-between gap-2">
                                <h2 lang="{{ $passage->language }}" class="min-w-0 break-words text-base font-semibold text-gray-800 dark:text-white/90">{{ $passage->title }}</h2>
                                @if ($isOwn)
                                    <span class="shrink-0 rounded-full bg-brand-50 px-2 py-0.5 text-xs font-medium text-brand-600 dark:bg-brand-500/10 dark:text-brand-300">
                                        {{ __('speed_reading.list.own_badge') }}
                                    </span>
                                @endif
                            </div>

                            <div class="flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 dark:bg-white/5">
                                    <x-menu.icon name="globe" class="h-3.5 w-3.5" aria-hidden="true" />
                                    {{ $languageNames[$passage->language] ?? strtoupper($passage->language) }}
                                </span>
                                @if ($passage->grade_label)
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 dark:bg-white/5">
                                        <x-menu.icon name="article" class="h-3.5 w-3.5" aria-hidden="true" />
                                        {{ $passage->grade_label }}
                                    </span>
                                @endif
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 dark:bg-white/5">
                                    <x-menu.icon name="book-open" class="h-3.5 w-3.5" aria-hidden="true" />
                                    {{ __('speed_reading.list.word_count', ['count' => $passage->word_count]) }}
                                </span>
                            </div>

                            <div class="mt-auto flex flex-wrap gap-2 pt-1">
                                <a href="{{ route('games.speed-reading.play', ['locale' => $locale, 'passage' => $passage->public_id]) }}" class="{{ $brandButtonClass }} flex-1 sm:flex-none">
                                    <x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('speed_reading.actions.open') }}
                                </a>

                                @if ($isOwn)
                                    <a href="{{ route('games.speed-reading.edit', ['locale' => $locale, 'passage' => $passage->public_id]) }}" class="{{ $buttonClass }} flex-1 sm:flex-none">
                                        <x-menu.icon name="edit" class="h-4 w-4" aria-hidden="true" />
                                        {{ __('speed_reading.actions.edit') }}
                                    </a>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>

                <div class="mt-6">{{ $passages->links() }}</div>
            @endif
        </section>
    </div>
@endsection
