@extends('layouts.app')

@section('content')
    @php
        $fieldClass = 'h-10 w-full rounded-lg border border-gray-200 bg-white px-3 text-sm text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90';
        $buttonClass = 'inline-flex h-10 items-center justify-center gap-2 rounded-lg border border-gray-200 px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5';
        $brandButtonClass = 'inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600';
        $user = auth()->user();
    @endphp

    @include('partials.form-feedback')

    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="book-open" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('speed_reading.hub_title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('speed_reading.hub_description') }}</p>
                </div>

                <form method="GET" action="{{ route('games.speed-reading.hub', ['locale' => $locale]) }}" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center">
                    <input
                        type="search"
                        name="q"
                        value="{{ $search }}"
                        class="{{ $fieldClass }} sm:max-w-xs"
                        placeholder="{{ __('speed_reading.filters.search_placeholder') }}"
                        aria-label="{{ __('speed_reading.actions.search') }}"
                    >
                    <select name="language" class="{{ $fieldClass }} sm:max-w-[12rem]" aria-label="{{ __('speed_reading.fields.language') }}">
                        <option value="">{{ __('speed_reading.filters.all_languages') }}</option>
                        @foreach (\App\Support\ContentLanguages::all() as $entry)
                            <option value="{{ $entry['code'] }}" @selected($language === $entry['code'])>{{ $entry['native'] }}</option>
                        @endforeach
                    </select>
                    @if ($grades !== [])
                        <select name="grade" class="{{ $fieldClass }} sm:max-w-[10rem]" aria-label="{{ __('speed_reading.fields.grade') }}">
                            <option value="">{{ __('speed_reading.filters.all_grades') }}</option>
                            @foreach ($grades as $gradeOption)
                                <option value="{{ $gradeOption }}" @selected($grade === $gradeOption)>{{ $gradeOption }}</option>
                            @endforeach
                        </select>
                    @endif

                    <button type="submit" class="{{ $buttonClass }}">
                        <x-menu.icon name="search" class="h-4 w-4" aria-hidden="true" />
                        {{ __('speed_reading.actions.search') }}
                    </button>

                    @auth
                        <a href="{{ route('games.speed-reading.create', ['locale' => $locale]) }}" class="{{ $brandButtonClass }} sm:ms-auto">
                            <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.actions.new_passage') }}
                        </a>
                        <a href="{{ route('games.speed-reading.history', ['locale' => $locale]) }}" class="{{ $buttonClass }}">
                            <x-menu.icon name="clock" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.actions.history') }}
                        </a>
                    @endauth
                </form>
            </div>

            @if ($passages->isEmpty())
                <div class="px-1 py-10 text-center">
                    <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-200">
                        <x-menu.icon name="book-open" class="h-6 w-6" aria-hidden="true" />
                    </div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('speed_reading.list.empty') }}</p>
                </div>
            @else
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($passages as $passage)
                        <article class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                            <div class="flex items-start justify-between gap-2">
                                <h2 lang="{{ $passage->language }}" class="text-sm font-semibold text-gray-800 dark:text-white/90">{{ $passage->title }}</h2>
                                @if ($user && (int) $passage->user_id === (int) $user->getKey())
                                    <span class="rounded-full bg-brand-50 px-2 py-0.5 text-xs font-medium text-brand-600 dark:bg-brand-500/10 dark:text-brand-300">
                                        {{ __('speed_reading.list.own_badge') }}
                                    </span>
                                @endif
                            </div>

                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ strtoupper($passage->language) }}
                                @if ($passage->grade_label)
                                    · {{ $passage->grade_label }}
                                @endif
                                · {{ __('speed_reading.list.word_count', ['count' => $passage->word_count]) }}
                            </p>

                            <div class="mt-auto flex flex-wrap gap-2">
                                <a href="{{ route('games.speed-reading.play', ['locale' => $locale, 'passage' => $passage->public_id]) }}" class="{{ $brandButtonClass }}">
                                    <x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('speed_reading.actions.open') }}
                                </a>

                                @if ($user && (int) $passage->user_id === (int) $user->getKey())
                                    <a href="{{ route('games.speed-reading.edit', ['locale' => $locale, 'passage' => $passage->public_id]) }}" class="{{ $buttonClass }}">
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
