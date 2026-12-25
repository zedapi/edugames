@extends('layouts.fullscreen-layout')

@push('head')
    @vite(['resources/css/library-reader.css', 'resources/js/library-reader.js'])
@endpush

@section('content')
    <div
        class="library-reader"
        data-library-reader
        data-open-url="{{ $openUrl }}"
        data-progress-url="{{ $progressUrl }}"
        data-detail-url="{{ $detailUrl }}"
        data-book-id="{{ $book->public_id }}"
        data-pages="{{ (int) $book->pages_count }}"
        data-store-progress="{{ $canStoreProgress ? '1' : '0' }}"
        @if ($previewPages !== null) data-preview-pages="{{ (int) $previewPages }}" @endif
        data-flip-sound="{{ asset('assets/library/page-flip.mp3') }}"
    >
        @php
            $readerLabels = [
                'pageOf' => __('library.reader.page_of', ['page' => '{page}', 'total' => '{total}']),
                'pageLabel' => __('library.reader.page_label', ['page' => '{page}']),
                'loading' => __('library.reader.loading'),
                'pageFailed' => __('library.reader.page_failed'),
                'sessionFailed' => __('library.reader.session_failed'),
                'soundOn' => __('library.reader.sound_on'),
                'soundOff' => __('library.reader.sound_off'),
                'previewExhausted' => __('library.reader.preview_exhausted'),
                'previewUnbound' => __('library.reader.preview_unbound'),
                'lockedPage' => __('library.reader.gate_locked_page'),
            ];
        @endphp

        <script type="application/json" data-reader-labels>@json($readerLabels)</script>

        <header class="lr-topbar">
            <a href="{{ \App\Support\Localization::path('/', $locale) }}" class="lr-brand" aria-label="EduGames.uz">
                <img src="{{ asset('images/logo/logo-horizontal-w.svg') }}" alt="EduGames.uz"
                    class="lr-brand__logo" width="2204" height="355">
            </a>

            <div class="lr-heading">
                <h1 class="lr-title" title="{{ $book->title }}">{{ $book->title }}</h1>

                @if ($readerContext !== null)
                    <p class="lr-context" title="{{ $readerContext }}">{{ $readerContext }}</p>
                @endif
            </div>
        </header>

        <main class="lr-stage" data-reader-stage data-guest-gate-seal>
            <button type="button" class="lr-edge lr-edge--prev" data-reader-prev
                aria-label="{{ __('library.reader.previous_page') }}" title="{{ __('library.reader.previous_page') }}">
                <x-menu.icon name="chevron-left" class="h-5 w-5" aria-hidden="true" />
            </button>

            <div class="lr-spread" data-reader-spread>
                <figure class="lr-page" data-reader-page="0">
                    <img class="lr-page__image" data-reader-image alt="" role="img" decoding="async">
                    <svg class="lr-ink" data-reader-ink viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true"></svg>
                    <span class="lr-page__state" data-reader-state aria-hidden="true"></span>
                    <button type="button" class="lr-page__retry" data-reader-retry hidden>
                        <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                        {{ __('library.reader.retry') }}
                    </button>
                </figure>
                <figure class="lr-page" data-reader-page="1" hidden>
                    <img class="lr-page__image" data-reader-image alt="" role="img" decoding="async">
                    <svg class="lr-ink" data-reader-ink viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true"></svg>
                    <span class="lr-page__state" data-reader-state aria-hidden="true"></span>
                    <button type="button" class="lr-page__retry" data-reader-retry hidden>
                        <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                        {{ __('library.reader.retry') }}
                    </button>
                </figure>
            </div>

            <button type="button" class="lr-edge lr-edge--next" data-reader-next
                aria-label="{{ __('library.reader.next_page') }}" title="{{ __('library.reader.next_page') }}">
                <x-menu.icon name="chevron-right" class="h-5 w-5" aria-hidden="true" />
            </button>

            <div class="lr-draw-tools" role="toolbar" aria-label="{{ __('library.reader.drawing') }}">
                <button type="button" class="lr-control" data-reader-draw="pen" aria-pressed="false" title="{{ __('library.reader.pen') }}" aria-label="{{ __('library.reader.pen') }}"><x-menu.icon name="edit" class="h-5 w-5" aria-hidden="true" /></button>
                <button type="button" class="lr-control" data-reader-draw="marker" aria-pressed="false" title="{{ __('library.reader.marker') }}" aria-label="{{ __('library.reader.marker') }}"><x-menu.icon name="edit" class="h-5 w-5" aria-hidden="true" /></button>
                <button type="button" class="lr-control" data-reader-draw="eraser" aria-pressed="false" title="{{ __('library.reader.eraser') }}" aria-label="{{ __('library.reader.eraser') }}"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4 14 9-9a2 2 0 0 1 3 0l4 4a2 2 0 0 1 0 3l-7 7H8l-4-4a1 1 0 0 1 0-1Z"/><path d="m9 9 7 7M13 19h8"/></svg></button>
                <button type="button" class="lr-control" data-reader-undo title="{{ __('library.reader.undo') }}" aria-label="{{ __('library.reader.undo') }}"><x-menu.icon name="refresh" class="h-5 w-5" aria-hidden="true" /></button>
                <button type="button" class="lr-control" data-reader-clear title="{{ __('library.reader.clear_drawing') }}" aria-label="{{ __('library.reader.clear_drawing') }}"><x-menu.icon name="trash" class="h-5 w-5" aria-hidden="true" /></button>

                <div class="lr-draw-colours" role="group" aria-label="{{ __('library.reader.colour') }}">
                    @foreach (['#2563eb', '#dc2626', '#16a34a', '#f59e0b', '#111827'] as $index => $colour)
                        <button type="button" class="lr-colour" data-reader-colour="{{ $colour }}"
                            style="--lr-colour: {{ $colour }}" aria-pressed="{{ $index === 0 ? 'true' : 'false' }}"
                            title="{{ __('library.reader.colours.'.$index) }}" aria-label="{{ __('library.reader.colours.'.$index) }}"></button>
                    @endforeach
                </div>
            </div>
            <section class="lr-filmstrip" data-reader-filmstrip aria-label="{{ __('library.reader.pages') }}" hidden>
                <ol class="lr-filmstrip__track" data-reader-filmstrip-track></ol>
            </section>
        </main>

        <div class="lr-toolbar" role="toolbar" aria-label="{{ __('library.title') }}">
            <div class="lr-toolbar__group">
                <button type="button" class="lr-control" data-reader-prev
                    aria-label="{{ __('library.reader.previous_page') }}" title="{{ __('library.reader.previous_page') }}">
                    <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                </button>

                <button type="button" class="lr-control lr-control--wide" data-reader-goto-open
                    aria-label="{{ __('library.reader.go_to_page') }}" title="{{ __('library.reader.go_to_page') }}">
                    <span data-reader-counter>1 / {{ (int) $book->pages_count }}</span>
                </button>

                <button type="button" class="lr-control" data-reader-next
                    aria-label="{{ __('library.reader.next_page') }}" title="{{ __('library.reader.next_page') }}">
                    <x-menu.icon name="chevron-right" class="h-4 w-4" aria-hidden="true" />
                </button>
            </div>

            <input type="range" class="lr-range" data-reader-range min="1"
                max="{{ max(1, (int) ($previewPages ?? $book->pages_count)) }}" step="1" value="1"
                aria-label="{{ __('library.reader.go_to_page') }}"
                aria-valuetext="{{ __('library.reader.page_of', ['page' => 1, 'total' => (int) $book->pages_count]) }}"
                @if ((int) $book->pages_count <= 1) hidden @endif>

            <div class="lr-toolbar__group">
                <button type="button" class="lr-control" data-reader-filmstrip-toggle aria-pressed="false"
                    aria-label="{{ __('library.reader.toggle_pages') }}" title="{{ __('library.reader.toggle_pages') }}">
                    <x-menu.icon name="layout-grid" class="h-4 w-4" aria-hidden="true" />
                </button>

                <button type="button" class="lr-control lr-more-toggle" data-reader-more-toggle
                    aria-expanded="false" aria-controls="library-reader-more"
                    aria-label="{{ __('library.reader.more') }}" title="{{ __('library.reader.more') }}">
                    <x-menu.icon name="dots-horizontal" class="h-5 w-5" aria-hidden="true" />
                </button>
            </div>

            <div class="lr-more" id="library-reader-more" data-reader-more>
                <div class="lr-toolbar__group lr-more__first">
                    <button type="button" class="lr-control" data-reader-spread-toggle aria-pressed="false"
                        aria-label="{{ __('library.reader.spread') }}" title="{{ __('library.reader.spread') }}">
                        <x-menu.icon name="book-open" class="h-4 w-4" aria-hidden="true" />
                    </button>

                    <button type="button" class="lr-control" data-reader-sound-toggle aria-pressed="true"
                        aria-label="{{ __('library.reader.sound_on') }}" title="{{ __('library.reader.sound_on') }}">
                        <span data-reader-sound-icon="on"><x-menu.icon name="volume-high" class="h-4 w-4" aria-hidden="true" /></span>
                        <span data-reader-sound-icon="off" hidden><x-menu.icon name="volume-off" class="h-4 w-4" aria-hidden="true" /></span>
                    </button>
                </div>

                <div class="lr-toolbar__group">
                    <button type="button" class="lr-control" data-reader-zoom-out
                        aria-label="{{ __('library.reader.zoom_out') }}" title="{{ __('library.reader.zoom_out') }}">
                        <x-menu.icon name="minus" class="h-4 w-4" aria-hidden="true" />
                    </button>

                    <button type="button" class="lr-control lr-control--wide" data-reader-zoom-reset
                        aria-label="{{ __('library.reader.zoom_reset') }}" title="{{ __('library.reader.zoom_reset') }}">
                        <span class="sr-only">{{ __('library.reader.zoom_level') }}</span>
                        <span data-reader-zoom-readout aria-live="polite">100%</span>
                    </button>

                    <button type="button" class="lr-control" data-reader-zoom-in
                        aria-label="{{ __('library.reader.zoom_in') }}" title="{{ __('library.reader.zoom_in') }}">
                        <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                    </button>

                    <button type="button" class="lr-control" data-reader-fullscreen
                        aria-label="{{ __('library.reader.fullscreen') }}" title="{{ __('library.reader.fullscreen') }}">
                        <x-menu.icon name="fullscreen-enter" class="h-4 w-4" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <a href="{{ $detailUrl }}" class="lr-close" data-reader-close
                aria-label="{{ __('library.reader.close') }}">
                <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                <span class="lr-close__text">{{ __('library.reader.close') }}</span>
            </a>
        </div>

        <div class="lr-goto" data-reader-goto hidden>
            <form class="lr-goto__panel" data-reader-goto-form>
                <label class="lr-goto__label" for="library-reader-goto">{{ __('library.reader.go_to_page') }}</label>
                <input class="lr-goto__input" id="library-reader-goto" data-reader-goto-input type="number"
                    inputmode="numeric" min="1" max="{{ (int) ($previewPages ?? $book->pages_count) }}" step="1"
                    aria-describedby="library-reader-goto-hint">
                <p class="lr-goto__hint" id="library-reader-goto-hint">
                    {{ __('library.reader.go_to_page_hint', ['total' => (int) ($previewPages ?? $book->pages_count)]) }}
                </p>
                <div class="lr-goto__actions">
                    <button type="button" class="lr-button" data-reader-goto-cancel>{{ __('library.reader.cancel') }}</button>
                    <button type="submit" class="lr-button lr-button--primary">{{ __('library.reader.go') }}</button>
                </div>
            </form>
        </div>

        <p class="sr-only" aria-live="polite" data-reader-live></p>

        {{-- Rendered on every reader page, including an account's, so the host exists
             before any API response does. `force` keeps it there with an empty state. --}}
        <x-game.guest-gate :state="$gateState" theme="dark" :force="true" dismiss-icon="book-open" :copy="[
            'actions' => ['dismiss' => __('library.reader.gate_dismiss')],
            'soft' => [
                'title' => __('library.reader.gate_title'),
                'body' => __('library.reader.gate_body', ['pages' => (int) ($previewPages ?? 0)]),
            ],
            'hard' => [
                'title' => __('library.reader.gate_title'),
                'body' => __('library.reader.gate_body', ['pages' => (int) ($previewPages ?? 0)]),
            ],
        ]" />
    </div>
@endsection
