@extends('layouts.fullscreen-layout')

@push('head')
    @include('partials.mathjax-head')
    @include('partials.game-play-record')
    @vite('resources/js/grouping-game.js')
    @include('partials.home-cards-play', ['game' => 'grouping'])
    @include('partials.game-background', ['scope' => 'page'])
@endpush

@section('content')
    @include('partials.game-projection-note')
    <div
        id="groupingGame"
        class="grouping-game"
        data-check-url="{{ $checkUrl }}"
        data-back-url="{{ route('games.show', ['locale' => \App\Support\Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]) }}"
        data-home-url="{{ \App\Support\Localization::path('/', app()->getLocale()) }}"
    >
        @php
            $groupingPayload = [
                'groups' => $grouping['groups'],
                'elements' => $grouping['elements'],
                'labels' => array_merge((array) __('grouping.play_ui'), [
                    'image_unavailable' => __('uploads.image_unavailable'),
                ]),
            ] + array_filter(['statement_day' => $statementDay]);
        @endphp
        <script type="application/json" data-game-payload>@json($groupingPayload)</script>

        <template data-icon-template="group"><x-menu.icon name="layout-grid" aria-hidden="true" /></template>
        <template data-icon-template="correct"><x-menu.icon name="check" aria-hidden="true" /></template>
        <template data-icon-template="incorrect"><x-menu.icon name="x" aria-hidden="true" /></template>
        <template data-icon-template="warning"><x-menu.icon name="warning" aria-hidden="true" /></template>
        <template data-icon-template="checking"><x-menu.icon name="refresh" class="gg-spin" aria-hidden="true" /></template>

        <x-games.play-topbar :brand-href="route('games.grouping.hub', ['locale' => app()->getLocale()])" :heading="$contentSet->title">
            <x-slot:start>
                <x-games.play-topbar-pill icon="bar-chart" :label="__('grouping.play_ui.progress')">
                    <strong data-progress>0%</strong>
                    <span class="gg-progress" aria-hidden="true"><span data-progress-bar></span></span>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill icon="layout-grid" :label="__('grouping.play_ui.remaining')">
                    <strong data-remaining>{{ count($grouping['elements']) }}</strong>
                </x-games.play-topbar-pill>
            </x-slot:start>
            <x-slot:end>
                <x-games.play-topbar-pill icon="check" tone="success" :label="__('grouping.play_ui.correct')">
                    <strong data-correct>0</strong>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill icon="x" tone="danger" :label="__('grouping.play_ui.mistakes')">
                    <strong data-mistakes>0</strong>
                </x-games.play-topbar-pill>
            </x-slot:end>
        </x-games.play-topbar>

        <div class="gg-live sr-only" data-live aria-live="polite"></div>

        <main class="gg-stage" data-stage data-guest-gate-seal>
            <section class="gg-bar" data-group-bar aria-label="{{ __('grouping.groups') }}"></section>
            <section class="gg-pool" data-pool aria-label="{{ __('grouping.elements') }}">
                <div class="gg-cards" data-card-pool></div>
            </section>
            <section class="gg-groups" data-group-grid aria-label="{{ __('grouping.play_ui.placed_cards') }}"></section>
        </main>

        <div class="gg-actions" data-actions data-guest-gate-seal>
            <p class="gg-note" data-note>
                <span class="gg-note__icon" data-note-icon></span>
                <span data-note-text>{{ __('grouping.play_ui.start') }}</span>
            </p>
            <button type="button" class="gg-return" data-return-selected hidden>{{ __('grouping.play_ui.return_selected') }}</button>
            <button type="button" class="gg-check" data-check aria-disabled="true">
                <span class="gg-check__icon" data-check-icon></span>
                <span data-check-label>{{ __('grouping.play_ui.check') }}</span>
            </button>
        </div>

        <section class="gg-empty" data-empty hidden>
            <h2>{{ __('grouping.play_ui.empty_title') }}</h2>
            <p>{{ __('grouping.play_ui.empty_text') }}</p>
            <a class="gg-empty__back" href="{{ route('games.show', ['locale' => \App\Support\Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]) }}">{{ __('grouping.play_ui.back') }}</a>
        </section>

        <div class="view-controls is-collapsed" data-view-controls>
            <div class="view-group view-group--primary">
                <button type="button" class="view-home-btn" data-home aria-label="{{ __('grouping.play_ui.home') }}" title="{{ __('grouping.play_ui.home') }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                </button>
                <button type="button" class="view-settings-btn" data-view-settings aria-expanded="false" aria-controls="ggViewControlsPanel" aria-label="{{ __('grouping.play_ui.settings') }}" title="{{ __('grouping.play_ui.settings') }}">
                    <x-menu.icon name="settings" aria-hidden="true" />
                </button>
            </div>

            <div class="view-controls-panel" id="ggViewControlsPanel" data-view-panel aria-hidden="true" hidden>
                <div class="view-group">
                    <button type="button" class="view-btn" data-restart aria-label="{{ __('grouping.play_ui.restart') }}" title="{{ __('grouping.play_ui.restart') }}">
                        <x-menu.icon name="refresh" aria-hidden="true" />
                    </button>
                    <button type="button" class="view-btn" data-fullscreen aria-label="{{ __('grouping.play_ui.fullscreen') }}" title="{{ __('grouping.play_ui.fullscreen') }}" data-fullscreen-state="enter">
                        <x-menu.icon name="fullscreen-enter" class="fullscreen-icon fullscreen-icon--enter" aria-hidden="true" />
                        <x-menu.icon name="fullscreen-exit" class="fullscreen-icon fullscreen-icon--exit" aria-hidden="true" />
                    </button>
                    <button type="button" class="view-btn" data-sound aria-pressed="true" aria-label="{{ __('grouping.play_ui.sound_on') }}" title="{{ __('grouping.play_ui.sound_on') }}" data-sound-state="on">
                        <x-menu.icon name="volume-high" class="sound-icon sound-icon--on" aria-hidden="true" />
                        <x-menu.icon name="volume-off" class="sound-icon sound-icon--off" aria-hidden="true" />
                    </button>
                </div>

                <div class="view-group view-group--background">
                    @include('partials.game-background-picker', ['tailwind' => true, 'direction' => 'up'])
                </div>
            </div>
        </div>

        <div class="gg-modal" data-modal hidden>
            <div class="gg-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="grouping-complete-title" tabindex="-1">
                <div class="gg-modal__body">
                    <img class="gg-modal__art" src="{{ asset('images/games/grouping/sorted.webp') }}" alt="" width="560" height="413" loading="lazy" decoding="async">
                    <h2 id="grouping-complete-title">{{ __('grouping.play_ui.complete_title') }}</h2>
                    <p>{{ __('grouping.play_ui.complete_text') }}</p>
                </div>
                <div class="gg-modal__actions">
                    <button type="button" class="gg-modal__again" data-play-again><x-menu.icon name="refresh" aria-hidden="true" />{{ __('grouping.play_ui.again') }}</button>
                    <a class="gg-modal__back" href="{{ route('games.show', ['locale' => \App\Support\Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]) }}">{{ __('grouping.play_ui.back') }}</a>
                </div>
                <button type="button" class="gg-modal__close" data-modal-close aria-label="{{ __('navigation.close') }}" title="{{ __('navigation.close') }}"><x-menu.icon name="x" aria-hidden="true" /></button>
            </div>
        </div>
    </div>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
@endsection
