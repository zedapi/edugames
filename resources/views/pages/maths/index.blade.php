@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <x-page-header icon="calculator" class="break-words" :title="__('maths.title')" :description="__('maths.subtitle')">
                    @if ($draft)
                        <span data-maths-draft class="mt-3 inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-2.5 py-1 text-xs font-medium text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20 sm:ml-15 md:ml-15.5">
                            <x-menu.icon name="edit" class="h-3.5 w-3.5" aria-hidden="true" />
                            {{ __('maths.draft') }}
                        </span>
                    @endif
                </x-page-header>

                @include('pages.games.partials.hub-filters', [
                    'hubRouteName' => 'maths.index',
                    'panelPrefix' => 'maths-',
                    'allowGradeOther' => false,
                    'withSubject' => false,
                    'selectedSubjectId' => '',
                ])
            </div>

            @if ($topics !== [])
                <div class="dashboard-surface-body">
                    <div class="grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                        @foreach ($topics as $topic)
                            <x-maths.card :card="$topic" :eager="$loop->index < 4" />
                        @endforeach
                    </div>
                </div>
            @else
                <div class="dashboard-empty-state">
                    <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                        <x-menu.icon name="filter" class="h-7 w-7 text-brand-500" aria-hidden="true" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">{{ __('maths.empty') }}</h2>
                    <a
                        href="{{ route('maths.index', ['locale' => app()->getLocale()]) }}"
                        class="mt-5 inline-flex min-h-11 items-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5 dark:active:bg-white/10 dark:focus-visible:ring-brand-300"
                    >
                        <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                        {{ __('games.reset_filters') }}
                    </a>
                </div>
            @endif
        </section>
    </div>
@endsection
