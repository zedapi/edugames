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

                <form method="GET" action="{{ route('search.index', ['locale' => app()->getLocale()]) }}" class="mt-5 grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto]">
                    <label class="sr-only" for="search-page-q">{{ __('search.label') }}</label>
                    <input
                        id="search-page-q"
                        name="q"
                        type="search"
                        value="{{ $search['query'] ?? '' }}"
                        class="h-12 rounded-2xl border border-gray-200 bg-gray-50 px-4 text-sm max-md:text-base text-gray-800 outline-none transition placeholder:text-gray-400 focus:border-brand-300 focus:bg-white focus:ring-4 focus:ring-brand-500/10 dark:border-gray-800 dark:bg-white/[0.03] dark:text-white/90"
                        placeholder="{{ __('search.placeholder') }}"
                        maxlength="100"
                    >
                    <input type="hidden" name="type" value="{{ $search['type'] ?? 'all' }}">
                    <button type="submit" class="inline-flex h-12 items-center justify-center gap-2 rounded-2xl bg-brand-500 px-5 text-sm font-semibold text-white transition hover:bg-brand-600 focus:outline-none focus:ring-4 focus:ring-brand-500/20">
                        <x-menu.icon name="search" class="h-4 w-4" aria-hidden="true" />
                        {{ __('search.submit') }}
                    </button>
                </form>
            </div>

            <div class="dashboard-surface-body">
                @if (($search['query'] ?? null) !== null && array_sum($search['totals'] ?? []) > 0)
                    <nav aria-label="{{ __('search.type_label') }}" class="mb-5 flex flex-wrap gap-2">
                        @foreach (['all' => array_sum($search['totals'])] + $search['totals'] as $type => $total)
                            <a href="{{ route('search.index', ['locale' => app()->getLocale(), 'q' => $search['query'], 'type' => $type]) }}" @if ($search['type'] === $type) aria-current="page" @endif @class(['rounded-xl border px-3 py-2 text-sm font-semibold', 'border-brand-300 bg-brand-50 text-brand-700 dark:border-brand-500 dark:bg-brand-500/10 dark:text-brand-200' => $search['type'] === $type, 'border-gray-200 text-gray-700 dark:border-gray-700 dark:text-gray-200' => $search['type'] !== $type])>{{ __('search.types.'.$type) }} ({{ $total }})</a>
                        @endforeach
                    </nav>
                @endif
                @if (($search['query'] ?? null) === null)
                    <div class="rounded-2xl bg-gray-50 p-5 dark:bg-white/[0.03]">
                        <span class="mb-3 inline-flex h-12 w-12 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300"><x-menu.icon name="search" class="h-7 w-7" aria-hidden="true" /></span>
                        <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('search.start_title') }}</p>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('search.min_hint') }}</p>
                        <div class="mt-4 flex flex-wrap gap-2">
                            @foreach ($search['suggestions'] as $suggestion)
                                <a href="{{ $suggestion['url'] }}" class="rounded-xl border border-gray-200 px-3 py-2 text-sm dark:border-gray-700">{{ $suggestion['title'] }}</a>
                            @endforeach
                        </div>
                    </div>
                @elseif (($search['total'] ?? 0) > 0 && ($search['count'] ?? 0) < 1)
                    <div class="rounded-2xl bg-gray-50 p-5 dark:bg-white/[0.03]">
                        <span class="mb-3 inline-flex h-12 w-12 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300"><x-menu.icon name="search" class="h-7 w-7" aria-hidden="true" /></span>
                        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('search.page_empty') }}</p>
                        <a class="mt-3 inline-flex min-h-10 items-center gap-2 text-brand-600" href="{{ route('search.index', ['locale' => app()->getLocale(), 'q' => $search['query'], 'type' => $search['type']]) }}"><x-menu.icon name="arrow-left" class="h-4 w-4" aria-hidden="true" /> {{ __('search.first_page') }}</a>
                    </div>
                @elseif (($search['total'] ?? 0) < 1)
                    <div class="rounded-2xl bg-gray-50 p-5 dark:bg-white/[0.03]">
                        <span class="mb-3 inline-flex h-12 w-12 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300"><x-menu.icon name="search" class="h-7 w-7" aria-hidden="true" /></span>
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
                        {{ __('search.results_count', ['count' => $search['total'], 'query' => $search['query']]) }}
                    </div>
                    @if ($search['type'] === 'all' && $search['blocks'] !== [])
                        @foreach ($search['blocks'] as $block)
                            <section class="mb-6">
                                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('search.types.'.$block['category']) }} ({{ $block['total'] }})</h2>
                                <div class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($block['results'] as $result)
                                        @include('pages.search.result', ['result' => $result])
                                    @endforeach
                                </div>
                                <a class="inline-flex min-h-10 items-center gap-2 font-semibold text-brand-600" aria-label="{{ __('search.types.'.$block['category']).': '.__('search.see_all', ['count' => $block['total']]) }}" href="{{ route('search.index', ['locale' => app()->getLocale(), 'q' => $search['query'], 'type' => $block['category']]) }}">{{ __('search.see_all', ['count' => $block['total']]) }} <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" /></a>
                            </section>
                        @endforeach
                    @else
                        <div class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($search['results'] as $result)
                                @include('pages.search.result', ['result' => $result])
                            @endforeach
                        </div>
                        @if ($search['page'] > 1 || $search['has_more'])
                        <nav class="mt-4 flex flex-wrap gap-4" aria-label="{{ __('search.pagination_label') }}">
                            @if ($search['page'] > 1)
                                <a class="inline-flex min-h-10 items-center gap-2 text-brand-600" href="{{ route('search.index', ['locale' => app()->getLocale(), 'q' => $search['query'], 'type' => $search['type'], 'page' => $search['page'] - 1]) }}"><x-menu.icon name="arrow-left" class="h-4 w-4" aria-hidden="true" /> {{ __('search.previous_page') }}</a>
                            @endif
                            @if ($search['has_more'])
                                <a class="inline-flex min-h-10 items-center gap-2 text-brand-600" href="{{ route('search.index', ['locale' => app()->getLocale(), 'q' => $search['query'], 'type' => $search['type'], 'page' => $search['page'] + 1]) }}">{{ __('search.next_page') }} <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" /></a>
                            @endif
                        </nav>
                        @endif
                        @if ($search['depth_limited'])
                            <p class="mt-4 flex items-start gap-2 text-sm text-gray-600 dark:text-gray-300"><x-menu.icon name="info" class="h-4 w-4 shrink-0" aria-hidden="true" /> {{ __('search.narrow_query') }}</p>
                        @endif
                    @endif
                @endif
            </div>
        </section>
    </div>
@endsection
