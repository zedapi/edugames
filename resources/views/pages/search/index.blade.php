@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface">
            <div class="dashboard-surface-header block">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="search" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('search.page_title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('search.page_description') }}</p>
                </div>

                <form method="GET" action="{{ route('search.index', ['locale' => app()->getLocale()]) }}" class="mt-5 grid gap-3 sm:grid-cols-[minmax(0,1fr)_12rem_auto]">
                    <label class="sr-only" for="search-page-q">{{ __('search.label') }}</label>
                    <input
                        id="search-page-q"
                        name="q"
                        type="search"
                        value="{{ $search['query'] ?? '' }}"
                        class="h-12 rounded-2xl border border-gray-200 bg-gray-50 px-4 text-sm text-gray-800 outline-none transition placeholder:text-gray-400 focus:border-brand-300 focus:bg-white focus:ring-4 focus:ring-brand-500/10 dark:border-gray-800 dark:bg-white/[0.03] dark:text-white/90"
                        placeholder="{{ __('search.placeholder') }}"
                        maxlength="100"
                    >
                    <label class="sr-only" for="search-page-type">{{ __('search.type_label') }}</label>
                    <select
                        id="search-page-type"
                        name="type"
                        class="h-12 rounded-2xl border border-gray-200 bg-white px-4 text-sm font-medium text-gray-700 outline-none transition focus:border-brand-300 focus:ring-4 focus:ring-brand-500/10 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300"
                    >
                        @foreach (\App\Services\Search\SearchService::types() as $type)
                            <option value="{{ $type }}" @selected(($search['type'] ?? 'all') === $type)>{{ __('search.types.'.$type) }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="inline-flex h-12 items-center justify-center gap-2 rounded-2xl bg-brand-500 px-5 text-sm font-semibold text-white transition hover:bg-brand-600 focus:outline-none focus:ring-4 focus:ring-brand-500/20">
                        <x-menu.icon name="search" class="h-4 w-4" aria-hidden="true" />
                        {{ __('search.submit') }}
                    </button>
                </form>
            </div>

            <div class="dashboard-surface-body">
                @if (($search['query'] ?? null) === null)
                    <div class="rounded-2xl bg-gray-50 p-5 dark:bg-white/[0.03]">
                        <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('search.start_title') }}</p>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('search.min_hint') }}</p>
                    </div>
                @elseif (($search['count'] ?? 0) < 1)
                    <div class="rounded-2xl bg-gray-50 p-5 dark:bg-white/[0.03]">
                        <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('search.empty_title') }}</p>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('search.empty_hint') }}</p>
                        <div class="mt-4 flex flex-wrap gap-2">
                            @foreach (($search['suggestions'] ?? []) as $suggestion)
                                <a href="{{ $suggestion['url'] }}" class="rounded-xl border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-600 transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-600 dark:border-gray-700 dark:text-gray-300 dark:hover:border-brand-500/30 dark:hover:bg-brand-500/10 dark:hover:text-brand-200">
                                    {{ $suggestion['title'] }}
                                </a>
                            @endforeach
                        </div>
                    </div>
                @else
                    <div class="mb-3 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('search.results_count', ['count' => $search['count'], 'query' => $search['query']]) }}
                    </div>
                    <div class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($search['results'] as $result)
                            <a href="{{ $result['url'] }}" class="flex gap-4 rounded-2xl px-2 py-4 transition hover:bg-gray-50 dark:hover:bg-white/[0.03]">
                                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-brand-50 text-brand-500 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                                    <x-menu.icon :name="$result['icon'] ?? 'search'" class="h-5 w-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="flex flex-wrap items-center gap-2">
                                        <span class="text-base font-semibold text-gray-900 dark:text-white">{{ $result['title'] }}</span>
                                        <span class="rounded-lg bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-500 dark:bg-white/[0.06] dark:text-gray-400">{{ $result['type_label'] }}</span>
                                    </span>
                                    @if (($result['description'] ?? '') !== '')
                                        <span class="mt-1 line-clamp-2 text-sm text-gray-500 dark:text-gray-400">{{ $result['description'] }}</span>
                                    @endif
                                </span>
                            </a>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>
    </div>
@endsection
