@extends('layouts.app')

@push('head')
    @vite(['resources/css/lessons.css', 'resources/css/lessons-page.css', 'resources/js/lessons/present.js'])
@endpush

@section('content')
    @php
        $present = fn (array $query = []): string => route('lessons.present', ['locale' => app()->getLocale(), 'slug' => $card->slug, ...$query]);
        $closed = $card->slides - count($slides);
        $facts = [
            __('lessons.page.minutes', ['count' => $card->minutes]),
            __('lessons.page.slides', ['count' => $card->slides]),
            ...($questions > 0 ? [__('lessons.page.questions', ['count' => $questions])] : []),
        ];
    @endphp

    <div class="lessons-page">
        <a href="{{ route('lessons.index', ['locale' => app()->getLocale()]) }}" class="lessons-link lessons-back">{{ __('lessons.page.all') }}</a>

        <div class="lessons-lead">
            <x-lessons-page.cover :lesson="$card" :wide="true" :eager="true" />
            <div class="lessons-lead__text">
                <x-lessons-page.facts class="lessons-kicker" :items="$card->place()" />
                <h1 class="lessons-lead__topic">{{ $card->title }}</h1>
                <p>{{ $card->summary }}</p>
                <x-lessons-page.facts class="lessons-soft" :items="$facts" />
                @if ($rating !== null)
                    <p class="lessons-soft">{{ __('lessons.rating.average', ['average' => number_format($rating['average'], 1, ',', ' '), 'count' => $rating['votes']]) }}</p>
                @endif
                <div class="lessons-actions">
                    <a href="{{ $present() }}" class="lessons-button lessons-button--solid">{{ __('lessons.page.start') }}</a>
                    @if ($full)
                        <a href="{{ $present(['print' => 'plan']) }}" class="lessons-button">{{ __('lessons.page.plan') }}</a>
                    @else
                        <a href="{{ route('pricing.index', ['locale' => app()->getLocale()]) }}" class="lessons-button">{{ __('lessons.page.unlock') }}</a>
                    @endif
                </div>
            </div>
        </div>

        @if ($slides !== [])
            <section class="lessons-part" aria-labelledby="lessons-slides">
                <h2 id="lessons-slides">{{ $closed > 0 ? __('lessons.page.open_slides', ['count' => count($slides)]) : __('lessons.page.all_slides') }}</h2>
                <ol class="lessons-slides">
                    @foreach ($slides as $slide)
                        <li class="lessons-slide"><x-lessons.slide :lesson="$lesson" :slide="$slide" :number="$loop->iteration" /></li>
                    @endforeach
                </ol>
                @if ($closed > 0)
                    <p>{{ __('lessons.page.more_slides', ['count' => $closed]) }}</p>
                @endif
                <p class="lessons-soft">{{ __('lessons.page.pictures') }}</p>
            </section>
        @endif

        @if ($sections !== [])
            <section class="lessons-part" aria-labelledby="lessons-parts">
                <h2 id="lessons-parts">{{ __('lessons.page.parts') }}</h2>
                <ol class="lessons-parts">
                    @foreach ($sections as $section)
                        <li>{{ $section }}</li>
                    @endforeach
                </ol>
            </section>
        @endif

        @if ($full)
            <section class="lessons-part lessons-plan" aria-labelledby="lessons-plan">
                <div>
                    <h2 id="lessons-plan">{{ __('lessons.page.plan') }}</h2>
                    <p>{{ __('lessons.page.plan_text') }}</p>
                </div>
                <a href="{{ $present(['print' => 'plan']) }}" class="lessons-button">{{ __('lessons.page.print') }}</a>
            </section>
        @endif

        @if ($article !== null || $game !== null || $neighbours !== [])
            <section class="lessons-part" aria-labelledby="lessons-more">
                <h2 id="lessons-more">{{ __('lessons.page.more') }}</h2>
                @if ($article !== null || $game !== null)
                    <ul class="lessons-links">
                        @if ($article !== null)
                            <li><a href="{{ route('maths.topic', ['locale' => app()->getLocale(), 'slug' => $article['slug']]) }}"><b>{{ __('lessons.page.article') }}</b><span>{{ $article['heading'] }}</span></a></li>
                        @endif
                        @if ($game !== null)
                            <li><a href="{{ $game['url'] }}"><b>{{ __('lessons.page.game') }}</b><span>{{ __('lessons.page.game_text', ['count' => $game['questions']]) }}</span></a></li>
                        @endif
                    </ul>
                @endif
                @if ($neighbours !== [])
                    <ul class="lessons-grid lessons-grid--pair">
                        @foreach ($neighbours as $neighbour)
                            <x-lessons-page.card :lesson="$neighbour" heading="h3" />
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
    </div>
@endsection
