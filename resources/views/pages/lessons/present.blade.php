@extends('layouts.lesson-present')

@section('content')
    @php
        $words = [
            ...__('lessons.present.script'),
            'closed_slides' => __('lessons.present.script.closed_slides', ['count' => $left]),
        ];
        $sounds = [
            'right' => \App\Support\MediaAsset::url('tug-of-war/true.mp3'),
            'wrong' => \App\Support\MediaAsset::url('tug-of-war/false.mp3'),
        ];
    @endphp

    <main id="main-content" class="lesson-deck" tabindex="-1" aria-label="{{ __('lessons.present.deck') }}: {{ $lesson->title }}" data-lesson-deck data-total="{{ $total }}" data-words="{{ json_encode($words) }}" data-sounds="{{ json_encode($sounds) }}" @unless ($draft) data-lesson-event="{{ route('lessons.event', ['locale' => $lesson->language, 'slug' => $lesson->slug], false) }}" @endunless>
        <div class="lesson-top" data-part="top">
            <a class="lesson-button" data-part="exit" href="{{ route('lessons.show', ['locale' => $lesson->language, 'slug' => $lesson->slug]) }}"><x-menu.icon name="logout" aria-hidden="true" /><span>{{ __('lessons.present.exit') }}</span></a>
            @if ($draft)
                <strong class="lesson-draft">{{ __('lessons.present.draft') }}</strong>
            @endif
            <span class="lesson-time" role="timer" aria-label="{{ __('lessons.present.time') }}" data-part="time" hidden>0:00</span>
            <button type="button" class="lesson-button lesson-sound" aria-pressed="true" data-part="sound" hidden><x-menu.icon name="volume-high" aria-hidden="true" /><x-menu.icon name="volume-off" aria-hidden="true" /><span>{{ __('lessons.present.sound') }}</span></button>
        </div>

        <div class="lesson-stage" data-part="stage">
            <script nonce="{{ $cspNonce }}">document.documentElement.classList.add('lesson-live');</script>
            <div class="lesson-slides">
                @foreach ($slides as $slide)
                    <x-lessons.slide :lesson="$lesson" :slide="$slide" :number="$loop->iteration" :main="true" />
                @endforeach
                @if ($left > 0)
                    <x-lessons.lock
                        :art="$lesson->document['art'][($slides[1] ?? $slides[0])['art']]"
                        :number="count($slides) + 1"
                        :left="$left"
                        :pricing="route('pricing.index', ['locale' => $lesson->language])"
                        :login="$guest ? route('login', ['locale' => $lesson->language]) : null"
                    />
                @endif
            </div>
            <div class="lesson-over" role="dialog" aria-label="{{ __('lessons.present.grid') }}" data-part="over" hidden>
                <div class="lesson-tiles" data-tiles></div>
                <p class="lesson-prints">
                    <button type="button" class="lesson-button" data-print="slides"><x-menu.icon name="printer" aria-hidden="true" /><span>{{ __('lessons.present.print.slides') }}</span></button>
                    @if ($left === 0)
                        <button type="button" class="lesson-button" data-print="plan"><x-menu.icon name="printer" aria-hidden="true" /><span>{{ __('lessons.present.print.plan') }}</span></button>
                    @endif
                </p>
            </div>
        </div>

        <div class="lesson-bar" data-part="bar" hidden>
            <button type="button" class="lesson-button" aria-label="{{ __('lessons.present.back') }}" data-part="back"><x-menu.icon name="chevron-left" aria-hidden="true" /></button>
            <span class="lesson-count" data-part="count"></span>
            <button type="button" class="lesson-button" data-part="grid"><x-menu.icon name="layout-grid" aria-hidden="true" /><span>{{ __('lessons.present.grid') }}</span></button>
            <button type="button" class="lesson-button lesson-full" aria-pressed="false" data-part="full"><x-menu.icon name="fullscreen-enter" aria-hidden="true" /><span>{{ __('lessons.present.full') }}</span></button>
            <button type="button" class="lesson-button lesson-next" data-part="forward">{{ __('lessons.present.script.forward') }}</button>
        </div>

        <p class="lesson-said" aria-live="polite" data-part="said"></p>
        <template data-tick><x-lessons.mark /></template>

        <script nonce="{{ $cspNonce }}">
            (function () {
                var page = document.documentElement;
                var frames = document.querySelectorAll('.lesson-slides > [data-slide]');
                var asked = /^#s=(\d{1,3})$/.exec(location.hash);
                var number = Math.min(frames.length, Math.max(1, asked ? Number(asked[1]) : 1));
                var release = function () {
                    if (!page.classList.contains('lesson-ready')) {
                        page.classList.remove('lesson-live');
                    }
                };

                frames[number - 1].classList.add('ls-on');
                window.addEventListener('error', function (event) {
                    if (event.target === window || event.target.tagName === 'SCRIPT') {
                        release();
                    }
                }, true);
                window.addEventListener('load', release);
            })();
        </script>
        <x-lessons.rating :lesson="$lesson" />
    </main>

    @if ($left === 0)
        <x-lessons.plan :lesson="$lesson" :slides="$slides" />
    @endif
@endsection
