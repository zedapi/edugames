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
                'second_order' => $grouping['second_order'],
                'play_revision' => $grouping['play_revision'],
                'labels' => array_merge((array) __('grouping.play_ui'), [
                    'again' => __('game_shell.play_again'),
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

        <div class="view-controls view-controls--card is-collapsed" data-view-controls>
            <div class="view-group view-group--primary">
                <button type="button" class="view-home-btn" data-home aria-label="{{ __('grouping.play_ui.home') }}" title="{{ __('grouping.play_ui.home') }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                </button>
                <button type="button" class="view-settings-btn" data-view-settings aria-expanded="false" aria-controls="ggViewControlsPanel" aria-label="{{ __('grouping.play_ui.settings') }}" title="{{ __('grouping.play_ui.settings') }}">
                    <x-menu.icon name="settings" aria-hidden="true" />
                </button>
            </div>

            <x-game.settings-card id="ggViewControlsPanel" data-view-panel>
                <x-game.settings-switch data-sound tone="sound" icon="volume-high" icon-off="volume-off" :label="__('game_shell.sound')" checked />

                <x-game.settings-switch data-fullscreen tone="screen" icon="fullscreen-enter" :label="__('game_shell.fullscreen')" />

                <x-game.settings-action data-restart tone="restart" icon="refresh" :label="__('game_shell.restart')" />

                <x-game.settings-ground />
            </x-game.settings-card>
        </div>

        <x-game.result-window id="resultWindow" :eyebrow="__('game_shell.result_over')" :close-label="__('navigation.close')" copy>
            <x-slot:art>
                <img class="gg-result-art" src="{{ asset('images/games/grouping/sorted.webp') }}" alt="" width="560" height="413" loading="lazy" decoding="async">
            </x-slot:art>
            <x-slot:actions>
                <button type="button" class="game-result__action game-result__action--main" data-play-again data-result-main>
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span>{{ __('game_shell.play_again') }}</span>
                </button>
                <a class="game-result__action" href="{{ route('games.show', ['locale' => \App\Support\Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]) }}">
                    <x-menu.icon name="article" aria-hidden="true" />
                    <span>{{ __('game_shell.to_set') }}</span>
                </a>
            </x-slot:actions>
        </x-game.result-window>
    </div>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
@endsection
