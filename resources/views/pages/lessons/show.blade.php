@extends('layouts.app')

@push('head')
    @vite(['resources/css/lessons.css', 'resources/css/lessons-page.css', 'resources/js/lessons/present.js'])
@endpush

@section('content')
    @php
        $closed = $card->slides - count($slides);
        $chips = [
            ...$card->chips($opens[$card->id] ?? 0),
            ...($rating !== null ? ['star-solid' => __('lessons.rating.average', ['average' => number_format($rating['average'], 1, ',', ' '), 'count' => $rating['votes']])] : []),
        ];
        $heading = 'text-lg font-semibold text-gray-900 dark:text-white/90';
        $outlined = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5 dark:focus-visible:ring-brand-300';
        $row = 'flex min-w-0 items-center gap-3 rounded-2xl border border-gray-200 px-4 py-3 dark:border-gray-800';
        $tile = 'inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-sm font-semibold text-brand-600 dark:bg-white/5 dark:text-brand-300';
        $links = [
            ...($article !== null ? [['icon' => 'article', 'url' => route('maths.topic', ['locale' => app()->getLocale(), 'slug' => $article['slug']]), 'name' => __('lessons.page.article'), 'text' => $article['heading']]] : []),
            ...($game !== null ? [['icon' => 'game', 'url' => $game['url'], 'name' => __('lessons.page.game'), 'text' => __('lessons.page.game_text', ['count' => $game['questions']])]] : []),
        ];
    @endphp

    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
                    <x-page-header
                        class="break-words"
                        :title="$card->title"
                        :description="$card->summary"
                        :back-url="route('lessons.index', ['locale' => app()->getLocale()])"
                        :back-label="__('lessons.page.all')"
                    >
                        <div class="min-w-0 max-w-full md:mt-3 md:pl-15.5">
                            <div class="flex flex-wrap items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                                @foreach ($chips as $icon => $text)
                                    <span data-chip class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon :name="$icon" class="h-3.5 w-3.5 text-brand-500" aria-hidden="true" />{{ $text }}</span>
                                @endforeach
                                @if ($card->draft)
                                    <span data-lesson-draft class="inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-2.5 py-1 text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20"><x-menu.icon name="edit" class="h-3.5 w-3.5" aria-hidden="true" />{{ __('lessons.page.draft') }}</span>
                                @endif
                            </div>
                            <div class="mt-3 flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                                <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="min-w-0 truncate">{{ __('games.by_author', ['name' => $card::AUTHOR]) }}</span>
                            </div>
                        </div>
                    </x-page-header>

                    <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap lg:justify-end">
                        <a
                            href="{{ $card->presentUrl() }}"
                            class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-brand-300 dark:focus-visible:ring-offset-gray-900"
                        >
                            <x-menu.icon name="play-circle" class="h-4 w-4" aria-hidden="true" />
                            {{ __('lessons.page.start') }}
                        </a>
                        @if ($full)
                            <a href="{{ $card->presentUrl(['print' => 'plan']) }}" class="{{ $outlined }}">
                                <x-menu.icon name="clipboard-list" class="h-4 w-4" aria-hidden="true" />
                                {{ __('lessons.page.plan') }}
                            </a>
                        @else
                            <a href="{{ route('pricing.index', ['locale' => app()->getLocale()]) }}" class="{{ $outlined }}">
                                <x-menu.icon name="lock" class="h-4 w-4" aria-hidden="true" />
                                {{ __('lessons.page.unlock') }}
                            </a>
                        @endif
                    </div>
                </div>
            </div>

            <div class="dashboard-surface-body space-y-8">
                <p
                    data-lesson-summary
                    x-data="{
                        cut: false,
                        measure() {
                            const line = this.$root.closest('.dashboard-surface').querySelector('.dashboard-page-subtitle');
                            this.cut = line.scrollHeight > line.clientHeight + 1;
                        },
                    }"
                    x-init="measure(); document.fonts.ready.then(() => measure())"
                    x-on:resize.window="measure()"
                    x-show="cut"
                    x-cloak
                    aria-hidden="true"
                    class="max-w-3xl break-words text-base leading-7 text-gray-700 dark:text-gray-300"
                >{{ $card->summary }}</p>

                @if ($slides !== [])
                    <section aria-labelledby="lessons-slides">
                        <h2 id="lessons-slides" class="{{ $heading }}">{{ $closed > 0 ? __('lessons.page.open_slides', ['count' => count($slides)]) : __('lessons.page.all_slides') }}</h2>
                        <ol class="lessons-slides mt-3">
                            @foreach ($slides as $slide)
                                <li class="lessons-slide rounded-[10px] border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900"><x-lessons.slide :lesson="$lesson" :slide="$slide" :number="$loop->iteration" /></li>
                            @endforeach
                        </ol>
                        @if ($closed > 0)
                            <p class="mt-3 text-sm leading-6 text-gray-700 dark:text-gray-300">{{ __('lessons.page.more_slides', ['count' => $closed]) }}</p>
                        @endif
                        <p class="mt-1 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('lessons.page.pictures') }}</p>
                    </section>
                @endif

                @if ($sections !== [])
                    <section aria-labelledby="lessons-parts">
                        <h2 id="lessons-parts" class="{{ $heading }}">{{ __('lessons.page.parts') }}</h2>
                        <ol class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ($sections as $section)
                                <li class="{{ $row }}">
                                    <span class="{{ $tile }}" aria-hidden="true">{{ $loop->iteration }}</span>
                                    <span class="min-w-0 break-words font-medium leading-6 text-gray-900 dark:text-white/90">{{ $section }}</span>
                                </li>
                            @endforeach
                        </ol>
                    </section>
                @endif

                @if ($full)
                    <section class="flex flex-col gap-4 rounded-2xl border border-gray-200 px-4 py-4 dark:border-gray-800 sm:flex-row sm:items-center sm:justify-between" aria-labelledby="lessons-plan">
                        <div class="min-w-0">
                            <h2 id="lessons-plan" class="{{ $heading }}">{{ __('lessons.page.plan') }}</h2>
                            <p class="mt-1 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('lessons.page.plan_text') }}</p>
                        </div>
                        <a href="{{ $card->presentUrl(['print' => 'plan']) }}" class="{{ $outlined }} shrink-0">
                            <x-menu.icon name="printer" class="h-4 w-4" aria-hidden="true" />
                            {{ __('lessons.page.print') }}
                        </a>
                    </section>
                @endif

                @if ($links !== [] || $neighbours !== [])
                    <section aria-labelledby="lessons-more">
                        <h2 id="lessons-more" class="{{ $heading }}">{{ __('lessons.page.more') }}</h2>
                        @if ($links !== [])
                            <ul class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                @foreach ($links as $link)
                                    <li>
                                        <a href="{{ $link['url'] }}" class="{{ $row }} h-full transition hover:border-brand-200 hover:bg-gray-50/70 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:hover:border-brand-500/30 dark:hover:bg-white/[0.02] dark:focus-visible:ring-brand-300">
                                            <span class="{{ $tile }}"><x-menu.icon :name="$link['icon']" class="h-4 w-4" aria-hidden="true" /></span>
                                            <span class="min-w-0">
                                                <span class="block font-medium leading-6 text-gray-900 dark:text-white/90">{{ $link['name'] }}</span>
                                                <span class="block break-words text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $link['text'] }}</span>
                                            </span>
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($neighbours !== [])
                            <div class="mt-3 grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                                @foreach ($neighbours as $neighbour)
                                    <x-lessons-page.card :lesson="$neighbour" :opens="$opens[$neighbour->id] ?? 0" heading="h3" />
                                @endforeach
                            </div>
                        @endif
                    </section>
                @endif
            </div>
        </section>
    </div>
@endsection
