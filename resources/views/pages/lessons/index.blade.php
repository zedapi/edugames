@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <x-page-header icon="presentation" :title="__('lessons.page.title')" :description="__('lessons.page.subtitle')" />

                @include('pages.games.partials.hub-filters', [
                    'hubRouteName' => 'lessons.index',
                    'panelPrefix' => 'lessons-',
                    'allowGradeOther' => false,
                ])
            </div>

            @if ($lessons !== [])
                <div class="dashboard-surface-body">
                    <div class="grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                        @foreach ($lessons as $lesson)
                            <x-lessons-page.card :lesson="$lesson" :opens="$opens[$lesson->id] ?? 0" :eager="$loop->index < 4" />
                        @endforeach
                    </div>
                </div>
            @else
                <div class="dashboard-empty-state">
                    <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                        <x-menu.icon name="filter" class="h-7 w-7 text-brand-500" aria-hidden="true" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">{{ __('lessons.page.empty_title') }}</h2>
                    <p class="mt-2 max-w-md text-sm text-gray-600 dark:text-gray-400">{{ __('lessons.page.empty_text') }}</p>
                    <a
                        href="{{ route('lessons.index', ['locale' => app()->getLocale()]) }}"
                        class="mt-5 inline-flex min-h-11 items-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5 dark:active:bg-white/10 dark:focus-visible:ring-brand-300"
                    >
                        <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                        {{ __('games.reset_filters') }}
                    </a>
                </div>
            @endif

            @if ($openSlides !== null)
                <div class="dashboard-surface-footer flex flex-wrap items-center gap-x-4 text-sm text-gray-600 dark:text-gray-400">
                    <span>{{ __('lessons.page.open_note', ['count' => $openSlides]) }}</span>
                    <a href="{{ route('pricing.index', ['locale' => app()->getLocale()]) }}" class="inline-flex min-h-11 items-center rounded-lg font-semibold text-brand-600 underline underline-offset-4 hover:text-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-brand-300 dark:focus-visible:ring-brand-300">{{ __('lessons.page.plans') }}</a>
                </div>
            @endif
        </section>
    </div>
@endsection
