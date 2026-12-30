@extends('layouts.fullscreen-layout')

@push('head')
    @include('partials.mathjax-head')
    @include('partials.game-play-record')
    @vite('resources/js/grouping-game.js')
    @include('partials.home-cards-play', ['game' => 'grouping'])
    @include('partials.game-background', ['scope' => 'page', 'ground' => \App\Support\GameBackground::ofSet($contentSet)])
@endpush

@section('content')
    @include('partials.game-projection-note')
    @php
        $setUrl = route('games.show', ['locale' => \App\Support\Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]);
    @endphp
    <div
        id="groupingGame"
        class="grouping-game"
        data-check-url="{{ $checkUrl }}"
        data-home-url="{{ \App\Support\Localization::path('/', app()->getLocale()) }}"
        data-sounds="{{ asset('assets/true-false/sound') }}"
        data-title="{{ $contentSet->title }}"
        data-language="{{ $contentSet->language }}"
        x-data="groupingDialogs({{ count($grouping['groups']) }})"
    >
        @php
            $groupingPayload = [
                'groups' => $grouping['groups'],
                'elements' => $grouping['elements'],
                'second_order' => $grouping['second_order'],
                'play_revision' => $grouping['play_revision'],
                'labels' => array_merge(
                    \Illuminate\Support\Arr::only((array) __('grouping.play_ui'), ['check', 'checking', 'check_stale', 'request_failed', 'correct_state', 'incorrect_state', 'card_number', 'complete_title']),
                    (array) __('grouping.round'),
                    [
                        'again' => __('game_shell.play_again'),
                        'score' => __('game_shell.score'),
                        'streak' => __('true_false.play.streak'),
                        'reload' => __('true_false.play.reload'),
                        'team' => [__('tug_of_war.team1Label'), __('tug_of_war.team2Label')],
                        'winner' => __('tug_of_war.winnerStatus'),
                        'draw' => __('tug_of_war.drawStatus'),
                        'board' => __('grouping.elements'),
                        'image_unavailable' => __('uploads.image_unavailable'),
                    ],
                ),
            ] + array_filter(['statement_day' => $statementDay]);
        @endphp
        <script type="application/json" data-game-payload>@json($groupingPayload)</script>

        @foreach (['ok' => 'check', 'bad' => 'x', 'wait' => 'clock', 'warning' => 'warning', 'image' => 'image', 'refresh' => 'refresh', 'undo' => 'undo', 'play' => 'play', 'left' => 'layer-group', 'heart' => 'heart-solid', 'score' => 'star-solid'] as $key => $icon)
            <template data-icon-template="{{ $key }}"><x-menu.icon :name="$icon" aria-hidden="true" /></template>
        @endforeach

        <x-games.play-topbar :brand-href="route('games.grouping.hub', ['locale' => app()->getLocale()])" :heading="$contentSet->title">
            <x-slot:start>
                <x-games.play-topbar-pill icon="clock" :label="__('game_shell.time')">
                    <strong data-time>00:00</strong>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill icon="layer-group" :label="__('grouping.play_ui.remaining')">
                    <strong data-left>{{ count($grouping['elements']) }}</strong>
                </x-games.play-topbar-pill>
            </x-slot:start>
            <x-slot:end>
                <x-games.play-topbar-pill icon="heart-solid" tone="danger" :label="__('grouping.round.hearts')" hidden>
                    <strong data-hearts>3</strong>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill icon="star-solid" tone="warning" :label="__('game_shell.score')">
                    <strong data-score>0</strong>
                </x-games.play-topbar-pill>
            </x-slot:end>
        </x-games.play-topbar>

        <div class="sr-only" data-live aria-live="polite"></div>

        <main class="gg-stage" data-stage data-guest-gate-seal>
            <div class="gg-boards" data-boards></div>
            <div class="gg-line" data-line role="status" hidden></div>
        </main>

        <section class="gg-empty" data-empty hidden>
            <h2>{{ __('grouping.play_ui.empty_title') }}</h2>
            <p>{{ __('grouping.play_ui.empty_text') }}</p>
            <a class="gg-empty__back" href="{{ $setUrl }}">{{ __('grouping.play_ui.back') }}</a>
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

                <x-game.settings-action data-groups tone="size" icon="layout-grid" :label="__('grouping.round.groups_list')" />

                <x-game.settings-action data-restart tone="restart" icon="refresh" :label="__('game_shell.restart')" />

                <x-game.settings-ground />
            </x-game.settings-card>
        </div>

        <x-game.result-window id="resultWindow" :eyebrow="__('game_shell.result_over')" :close-label="__('navigation.close')" :score="__('game_shell.score')" :facts="[
            'time' => ['label' => __('game_shell.time'), 'icon' => 'clock'],
            'first' => ['label' => __('grouping.round.first_try'), 'icon' => 'star-solid'],
            'mistakes' => ['label' => __('grouping.round.mistakes'), 'icon' => 'x'],
        ]" copy>
            <x-slot:art>
                <img class="gg-result-art" src="{{ asset('images/games/grouping/sorted.webp') }}" alt="" width="560" height="413" loading="lazy" decoding="async">
            </x-slot:art>
            <x-slot:actions>
                <button type="button" class="game-result__action game-result__action--main" data-play-again data-result-main>
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span>{{ __('game_shell.play_again') }}</span>
                </button>
                <a class="game-result__action" href="{{ $setUrl }}">
                    <x-menu.icon name="article" aria-hidden="true" />
                    <span>{{ __('game_shell.to_set') }}</span>
                </a>
            </x-slot:actions>
        </x-game.result-window>

        <x-game.result-window id="teamsWindow" :eyebrow="__('game_shell.result_over')" :close-label="__('navigation.close')" teams copy>
            <x-slot:actions>
                <button type="button" class="game-result__action game-result__action--main" data-play-again data-result-main>
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span>{{ __('game_shell.play_again') }}</span>
                </button>
                <a class="game-result__action" href="{{ $setUrl }}">
                    <x-menu.icon name="article" aria-hidden="true" />
                    <span>{{ __('game_shell.to_set') }}</span>
                </a>
            </x-slot:actions>
        </x-game.result-window>

        @include('pages.games.partials.grouping-dialogs')
    </div>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
@endsection
