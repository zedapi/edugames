@extends('layouts.app')

@push('head')
    @vite('resources/css/lessons-page.css')
@endpush

@section('content')
    <div class="lessons-page">
        <h1 class="lessons-title">{{ __('lessons.page.title') }}</h1>
        <p class="lessons-subtitle">{{ __('lessons.page.subtitle') }}</p>

        <x-lessons-page.choices :name="__('lessons.page.choose_grade')" :items="$choices['grade']" />
        <x-lessons-page.choices :name="__('lessons.page.choose_subject')" :items="$choices['subject']" />

        @if ($newest !== null)
            <section class="lessons-lead" aria-labelledby="lessons-newest">
                <x-lessons-page.cover :lesson="$newest" :wide="true" :eager="true" />
                <div class="lessons-lead__text">
                    <p class="lessons-kicker">{{ __('lessons.page.new') }}</p>
                    <h2 id="lessons-newest" class="lessons-lead__topic">{{ $newest->title }}</h2>
                    <p>{{ $newest->summary }}</p>
                    <x-lessons-page.facts class="lessons-soft" :items="$newest->place()" />
                    <div class="lessons-actions">
                        <a href="{{ $newest->url() }}" class="lessons-button lessons-button--solid">{{ __('lessons.page.view') }}</a>
                    </div>
                </div>
            </section>
        @endif

        @if ($lessons !== [])
            <ul class="lessons-grid">
                @foreach ($lessons as $lesson)
                    <x-lessons-page.card :lesson="$lesson" :eager="$newest === null && $loop->index < 3" />
                @endforeach
            </ul>
        @elseif ($newest === null)
            <section class="lessons-empty">
                <img src="{{ asset('images/lessons/orchard-think-v1.webp') }}" alt="" width="1536" height="864">
                <div>
                    <h2 class="lessons-lead__topic">{{ __('lessons.page.'.$empty) }}</h2>
                    <div class="lessons-actions">
                        <a href="{{ route('lessons.index', ['locale' => app()->getLocale()]) }}" class="lessons-button lessons-button--solid">{{ __('lessons.page.all') }}</a>
                    </div>
                </div>
            </section>
        @endif

        @if ($openSlides !== null)
            <p class="lessons-foot">
                <span>{{ __('lessons.page.open_note', ['count' => $openSlides]) }}</span>
                <a href="{{ route('pricing.index', ['locale' => app()->getLocale()]) }}" class="lessons-link">{{ __('lessons.page.plans') }}</a>
            </p>
        @endif
    </div>
@endsection
