@extends('layouts.app')

@push('head')
    <link rel="preload" href="{{ Vite::asset('public/fonts/app-onest/Onest-Medium.woff2') }}" as="font" type="font/woff2" crossorigin>
    @vite(['resources/css/lessons.css', 'resources/css/lessons-page.css', 'resources/js/lessons/present.js'])
@endpush

@section('content')
    @php
        $closed = $card->slides - count($slides);
        $chips = [
            ...$card->chips($opens[$card->id] ?? 0),
            ...($rating !== null ? ['star-solid' => __('lessons.rating.average', ['average' => number_format($rating['average'], 1, $lesson->language === 'en' ? '.' : ',', ' '), 'count' => $rating['votes']])] : []),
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
                <x-section-page.head
                    kind="lesson"
                    :title="$card->title"
                    :description="$card->summary"
                    :back-url="route('lessons.index', ['locale' => app()->getLocale()])"
                    :back-label="__('lessons.page.all')"
                    :chips="$chips"
                    :draft="$card->draft ? __('lessons.page.draft') : null"
                    :author="$card::AUTHOR"
                    :start="['url' => $card->presentUrl(), 'icon' => 'play-circle', 'label' => __('lessons.page.start')]"
                    :second="$full
                        ? ['url' => $card->presentUrl(['print' => 'plan']), 'icon' => 'clipboard-list', 'label' => __('lessons.page.plan')]
                        : ['url' => route('pricing.index', ['locale' => app()->getLocale()]), 'icon' => 'lock', 'label' => __('lessons.page.unlock')]"
                />
            </div>

            <div class="dashboard-surface-body space-y-8">
                @if ($slides !== [])
                    <section aria-labelledby="lessons-slides">
                        <h2 id="lessons-slides" class="{{ $heading }}">{{ $closed > 0 ? __('lessons.page.open_slides', ['count' => count($slides)]) : __('lessons.page.all_slides') }}</h2>
                        <ol class="lessons-slides mt-3" data-scene-words="{{ json_encode(__('lessons.present.scene.groups')) }}">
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
                                    <span class="min-w-0 break-words font-medium leading-6 text-gray-900 dark:text-white/90">{{ \App\Support\LessonText::grouped($section) }}</span>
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
                                        <x-section-page.link-tile :url="$link['url']" :icon="$link['icon']" :name="$link['name']" :text="$link['text']" />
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
