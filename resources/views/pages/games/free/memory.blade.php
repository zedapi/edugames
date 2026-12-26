@extends('layouts.fullscreen-layout')

@php
    use App\Support\Localization;
    use App\Support\StructuredData;

    $title = __('games.memory_title');
    $setupSteps = [
        ['name' => 'who', 'icon' => 'user-profile', 'label' => __('games.free_games.multiplayer.step_who')],
        ['name' => 'match', 'icon' => 'users', 'label' => __('games.free_games.multiplayer.step_match')],
    ];
    $gameImage = asset((string) ($gameConfig['image'] ?? 'images/games/d622881f-09d9-5ce2-ae0d-9b575a7bf957.webp'));
    $gamesUrl = Localization::path('/games');
    $homeUrl = Localization::path('/');
    $seo = [
        'title' => $title.' - EduGames.uz',
        'description' => __('games.memory_description'),
        'canonical' => url()->current(),
        'robots' => 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
        'image' => $gameImage,
        'json_ld' => [
            [
                '@context' => 'https://schema.org',
                '@type' => 'Game',
                'name' => $title,
                'description' => __('games.memory_description'),
                'url' => Localization::configuredAbsoluteUrl(url()->current()),
                'image' => [$gameImage],
                'inLanguage' => app()->getLocale(),
                'publisher' => [
                    '@type' => 'Organization',
                    'name' => 'EduGames.uz',
                ],
                'applicationCategory' => 'EducationalGame',
            ],
            StructuredData::gameBreadcrumbs(
                $title,
                route('games.free.show', ['locale' => app()->getLocale(), 'game' => $gameKey]),
            ),
        ],
    ];

    $i18n = [
        'secondsFormat' => __('games.free_games.rankings.seconds', ['count' => ':count']),
        'namePlaceholder' => __('games.free_games.common.name_placeholder'),
        'nameHint' => __('games.free_games.common.name_hint'),
        'nameForbidden' => __('games.free_games.common.name_forbidden'),
        'nameInvalid' => __('games.free_games.common.name_invalid'),
        'scoreNotSaved' => __('games.free_games.common.score_not_saved'),
        'editName' => __('games.free_games.common.edit_name'),
        'nameModalCopy' => __('games.free_games.common.name_modal_copy'),
        'saveName' => __('games.free_games.common.save_name'),
        'leaderboardLoading' => __('games.free_games.common.leaderboard_loading'),
        'leaderboardFailed' => __('games.free_games.common.leaderboard_failed'),
        'leaderboardAnonymous' => __('games.free_games.common.leaderboard_anonymous'),
        'leaderboardLevel' => __('games.free_games.common.leaderboard_level', ['level' => ':level']),
        'newRecord' => __('games.free_games.common.new_record'),
        'devtoolsPaused' => __('games.free_games.common.devtools_paused'),
        'statusMemorize' => __('games.free_games.memory.status_memorize'),
        'statusRepeat' => __('games.free_games.memory.status_repeat'),
        'cardName' => __('games.free_games.memory.card_name', ['number' => ':number']),
        'readyLabel' => __('games.free_games.memory.ready'),
        'timeoutTitle' => __('games.free_games.memory.timeout_title'),
        'wrongTitle' => __('games.free_games.memory.wrong_title'),
        'tamperTitle' => __('games.free_games.memory.tamper_title'),
        'tamperMessage' => __('games.free_games.memory.tamper_message'),
        'victoryTitle' => __('games.free_games.memory.victory_title'),
        'feedbackStart' => __('games.free_games.memory.feedback_start'),
        'feedbackGrowing' => __('games.free_games.memory.feedback_growing'),
        'feedbackMid' => __('games.free_games.memory.feedback_mid'),
        'feedbackGood' => __('games.free_games.memory.feedback_good'),
        'feedbackGreat' => __('games.free_games.memory.feedback_great'),
        'feedbackPerfect' => __('games.free_games.memory.feedback_perfect'),
        'roundBlocked' => __('games.free_games.flags.start_failed'),
        'gameTitle' => __('games.memory_title'),
        'mpLevel' => __('games.free_games.common.level'),
        'mpTimeUp' => __('games.free_games.multiplayer.time_up'),
        'mpPlayerTime' => __('games.free_games.multiplayer.your_time'),
        'mpTimeLeft' => __('games.free_games.multiplayer.time_left'),
        'mpScore' => __('games.free_games.common.score'),
        'mpWinner' => __('games.free_games.multiplayer.winner', ['name' => ':name']),
        'mpDraw' => __('games.free_games.multiplayer.draw'),
        'mpWrong' => __('games.free_games.multiplayer.wrong'),
        'mpWaitTitle' => __('games.free_games.multiplayer.wait_title'),
        'mpWaitText' => __('games.free_games.multiplayer.wait_text'),
        'mpNotSaved' => __('games.free_games.multiplayer.not_saved'),
    ];
    $resultFacts = [
        'level' => ['label' => __('game_shell.level'), 'icon' => 'layer-group'],
        'record' => ['label' => __('game_shell.record'), 'icon' => 'trophy'],
    ];
    $mp = 'games.free_games.multiplayer.';
@endphp

@push('head')
    @vite('resources/free-games/memory/entry.js')
    @include('partials.home-cards-play', ['game' => 'memory'])
    <meta name="color-scheme" content="light dark">
    @include('partials.game-background')
@endpush

@section('content')
    <div class="free-game-app free-game-page free-game-fullscreen" data-free-game-page data-game="memory" data-screen="settings" data-guest-gate-seal>
        <h1 class="sr-only">{{ $title }}</h1>

        <template data-icon-template="rank-top"><x-menu.icon name="ranking-star" aria-hidden="true" /></template>
        <template data-icon-template="rank-plain"><x-menu.icon name="hashtag" aria-hidden="true" /></template>
        @if ($multiplayerEnabled)
            @foreach (['lock' => 'lock', 'check' => 'check', 'time' => 'clock', 'wrong' => 'x', 'level' => 'layer-group', 'score' => 'bolt', 'wait' => 'fullscreen-enter'] as $name => $icon)
                <template data-icon-template="mp-{{ $name }}"><x-menu.icon :name="$icon" aria-hidden="true" /></template>
            @endforeach
        @endif

        <x-games.play-topbar :brand-href="$homeUrl">
            <x-slot:start>
                <a href="{{ $gamesUrl }}" class="game-play-topbar__action"
                    aria-label="{{ __('games.back_to_games') }}" title="{{ __('games.back_to_games') }}">
                    <x-menu.icon name="chevron-left" aria-hidden="true" />
                </a>

                @if ($multiplayerEnabled)
                <button type="button" class="game-play-topbar__action" id="mp-stop" aria-haspopup="dialog" aria-controls="mp-stop-modal"
                    aria-label="{{ __($mp.'stop') }}" title="{{ __($mp.'stop') }}">
                    <x-menu.icon name="x" aria-hidden="true" />
                </button>

                <x-games.play-topbar-pill id="mp-countdown" icon="clock" :label="__($mp.'time_left')">
                    <strong>0:00</strong>
                </x-games.play-topbar-pill>
                @endif

                <x-games.play-topbar-pill icon="layer-group" :label="__('games.free_games.common.level')">
                    <strong id="level-val">1</strong>
                </x-games.play-topbar-pill>
            </x-slot:start>
            <x-slot:end>
                @if ($multiplayerEnabled)
                <ul class="match-scores match-scores--top" id="mp-scores" aria-label="{{ __($mp.'players_label') }}"></ul>
                @endif
                <x-games.play-topbar-pill class="memory-stat memory-stat--score" icon="bolt" :label="__('games.free_games.common.score')">
                    <strong id="score-val">0</strong>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill class="memory-stat memory-stat--record" icon="trophy" :label="__('games.free_games.common.record')">
                    <strong id="high-score-val">0</strong>
                </x-games.play-topbar-pill>
                <button type="button" class="free-game-identity" id="edit-name-btn" aria-haspopup="dialog" aria-controls="name-modal"
                    title="{{ __('games.free_games.common.edit_name') }}">
                    <span class="free-game-identity__leading" aria-hidden="true">
                        <x-menu.icon name="user-profile" aria-hidden="true" />
                    </span>
                    <span class="free-game-identity__content">
                        <span class="free-game-identity__label">{{ __('games.free_games.common.name') }}</span>
                        <span class="free-game-identity__name" id="player-display-name">{{ $currentUsername ?: __('games.free_games.common.name_placeholder') }}</span>
                    </span>
                    <span class="free-game-identity__edit" aria-hidden="true">
                        <x-menu.icon name="edit" aria-hidden="true" />
                    </span>
                </button>
            </x-slot:end>
        </x-games.play-topbar>

        <div class="free-game-shell" id="memory-shell" tabindex="-1">
            <x-game.setup-steps class="boards-setup" id="memory-setup" :title="$title" :subtitle="__('games.memory_description')" :steps="$setupSteps">
                <x-game.setup-step name="who" :ask="__($mp.'ask_who')">
                    <x-game.setup-options class="boards-modes" step="who">
                        <x-game.setup-option class="boards-mode" name="mp-mode" value="solo" checked>
                            <x-game.boards-art game="memory" :boards="1" />
                            <span class="boards-mode__text">
                                <span class="boards-mode__name">{{ __($mp.'players_single') }}</span>
                                <span class="boards-mode__line">{{ __($mp.'solo_line') }}</span>
                            </span>
                        </x-game.setup-option>
                        <x-game.setup-option class="boards-mode" name="mp-mode" value="together" :disabled="! $multiplayerEnabled">
                            <x-game.boards-art game="memory" :boards="2" />
                            <span class="boards-mode__text">
                                <span class="boards-mode__name">{{ __($mp.'together') }}</span>
                                <span class="boards-mode__line">{{ __($mp.'together_line') }}</span>
                            </span>
                        </x-game.setup-option>
                    </x-game.setup-options>
                    @if ($multiplayerEnabled)
                        <p class="boards-note" data-mp-too-small hidden>
                            <x-menu.icon name="warning" aria-hidden="true" />
                            <span>{{ __($mp.'too_small') }}</span>
                        </p>
                    @else
                        @php
                            $plusLink = '<a href="'.e(Localization::path('/pricing')).'">'.e(__($mp.'plus_action')).'</a>';
                        @endphp
                        <p class="boards-note">
                            <x-menu.icon name="lock" aria-hidden="true" />
                            <span>{!! __($mp.'plus_only', ['link' => $plusLink]) !!}</span>
                        </p>
                    @endif
                </x-game.setup-step>

                @if ($multiplayerEnabled)
                    <x-game.setup-step name="match" :ask="__($mp.'ask_match')">
                        <x-game.setup-options class="boards-counts" :label="__($mp.'players_label')">
                            @foreach ([2, 3, 4] as $n)
                                <x-game.setup-option name="mp-count" :value="$n" :checked="$n === 2">{{ __($mp.'players_count', ['count' => $n]) }}</x-game.setup-option>
                            @endforeach
                        </x-game.setup-options>
                        <p class="boards-note" data-mp-small hidden>
                            <x-menu.icon name="warning" aria-hidden="true" />
                            <span>{{ __($mp.'small_screen') }}</span>
                        </p>
                        <x-game.setup-options class="boards-minutes" :label="__($mp.'duration_label')">
                            @foreach ([1, 2, 3, 5] as $m)
                                <x-game.setup-option name="mp-minutes" :value="$m" :checked="$m === 2">{{ __($mp.'minutes', ['count' => $m]) }}</x-game.setup-option>
                            @endforeach
                        </x-game.setup-options>
                        <div class="setup-group boards-names" role="group" aria-labelledby="boards-names-label" data-mp-names>
                            <p class="setup-group__label" id="boards-names-label">{{ __($mp.'names_label') }}</p>
                            <div class="boards-names__rows">
                                @foreach ([1, 2, 3, 4] as $n)
                                    <div class="boards-name" data-mp-name-row @if ($n > 2) hidden @endif>
                                        <label class="match-seat" for="mp-name-{{ $n }}" data-seat="{{ $n - 1 }}">
                                            <span aria-hidden="true">{{ $n }}</span>
                                            <span class="sr-only">{{ __($mp.'player_n', ['number' => $n]) }}</span>
                                        </label>
                                        <input type="text" class="ym-disable-keys" id="mp-name-{{ $n }}" data-mp-name maxlength="20" autocomplete="off"
                                            placeholder="{{ __($mp.'player_n', ['number' => $n]) }}"
                                            aria-describedby="mp-name-error-{{ $n }}">
                                        <p class="boards-name__error" id="mp-name-error-{{ $n }}" data-mp-name-error role="alert" hidden></p>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <p class="boards-note" data-mp-hint>
                            <x-menu.icon name="info" aria-hidden="true" />
                            <span>{{ __($mp.'touch_hint') }}</span>
                        </p>
                    </x-game.setup-step>
                @endif

                <x-slot:alert id="start-notice" role="alert" hidden></x-slot:alert>
                <x-slot:finish>
                    <button type="button" class="setup-steps__main" id="ready-btn" data-guest-gate-play>
                        <x-menu.icon name="play" aria-hidden="true" />
                        {{ __('games.free_games.common.start') }}
                    </button>
                </x-slot:finish>
            </x-game.setup-steps>

            @if ($multiplayerEnabled)
            <div class="match-stage" id="mp-stage" hidden></div>
            @endif

            <div class="game-stage" id="memory-stage" hidden>
                <div class="board-play board-play--ready" id="game-play">
                    <x-game.stage-line bar="timer-bar" id="memory-line" board>
                        <span id="status-text" role="status">{{ __('games.free_games.memory.status_memorize') }}</span>
                        <x-slot:end>
                            <span class="sr-only">{{ __('game_shell.time') }}</span>
                            <span class="game-line__time" id="timer-display">10</span>
                            <button type="button" class="game-line__again" id="restart-inline-btn" hidden>
                                <x-menu.icon name="refresh" aria-hidden="true" />
                                <span>{{ __('games.free_games.common.restart_inline') }}</span>
                            </button>
                        </x-slot:end>
                    </x-game.stage-line>

                    <div class="board-field game-board" id="grid"></div>
                    <div class="board-ready">
                        <button type="button" class="board-ready__btn" id="prep-skip-btn" hidden>
                            <x-menu.icon name="check" aria-hidden="true" />
                            <span>{{ __('games.free_games.memory.ready') }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="view-controls view-controls--card is-collapsed" id="memory-view-controls">
            <div class="view-group view-group--primary">
                <a class="view-home-btn" href="{{ $gamesUrl }}" aria-label="{{ __('games.free_games.common.home') }}" title="{{ __('games.free_games.common.home') }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                </a>
                <button type="button" class="view-settings-btn" id="memory-view-settings" aria-expanded="false" aria-controls="memory-view-panel" aria-label="{{ __('games.free_games.common.view_settings') }}" title="{{ __('games.free_games.common.view_settings') }}">
                    <x-menu.icon name="settings" aria-hidden="true" />
                </button>
            </div>

            <x-game.settings-card id="memory-view-panel">
                <x-game.settings-switch id="memory-fullscreen" tone="screen" icon="fullscreen-enter" :label="__('game_shell.fullscreen')" />

                <x-game.settings-action id="memory-leaderboard-btn" tone="music" icon="trophy" :label="__('game_shell.leaderboard')" aria-haspopup="dialog" aria-controls="leaderboard-modal" />

                <x-game.settings-ground />
            </x-game.settings-card>
        </div>

        <div id="name-modal" class="modal-overlay modal-overlay--secondary" role="dialog" aria-modal="true" aria-labelledby="name-modal-title" aria-hidden="true" tabindex="-1" inert>
            <div class="modal-card name-modal-card">
                <button type="button" class="modal-close" data-name-modal-close aria-label="{{ __('games.free_games.common.close_name_modal') }}">
                    <x-menu.icon name="x" aria-hidden="true" />
                </button>

                <div class="modal-icon">
                    <x-menu.icon name="edit" aria-hidden="true" />
                </div>

                <h2 class="modal-title" id="name-modal-title">{{ __('games.free_games.common.edit_name') }}</h2>
                <p class="name-modal-copy">{{ __('games.free_games.common.name_modal_copy') }}</p>

                <label class="player-name-label" for="player-name">{{ __('games.free_games.common.name') }}</label>
                <div class="leaderboard-input">
                    <x-menu.icon name="user-profile" aria-hidden="true" />
                    <input type="text" class="ym-disable-keys" id="player-name" aria-describedby="player-name-hint" value="{{ $currentUsername }}" placeholder="{{ __('games.free_games.common.name_placeholder') }}" maxlength="64" autocomplete="nickname">
                </div>
                <div class="leaderboard-hint" id="player-name-hint" aria-live="polite">{{ __('games.free_games.common.name_hint') }}</div>

                <div class="modal-buttons">
                    <button type="button" class="home-btn" data-name-modal-close>{{ __('games.delete_cancel_btn') }}</button>
                    <button type="button" class="ready-btn" id="name-modal-save-btn">{{ __('games.free_games.common.save_name') }}</button>
                </div>
            </div>
        </div>

        <x-game.result-window id="resultWindow" :eyebrow="__('game_shell.result_over')" :score="__('game_shell.score')" :facts="$resultFacts" copy>
            <x-slot:actions>
                <button class="game-result__action game-result__action--main" id="result-restart-btn" type="button" data-result-main>
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span>{{ __('game_shell.play_again') }}</span>
                </button>
                <button class="game-result__action" id="result-leaderboard-btn" type="button" aria-haspopup="dialog" aria-controls="leaderboard-modal">
                    <x-menu.icon name="trophy" aria-hidden="true" />
                    <span>{{ __('game_shell.leaderboard') }}</span>
                </button>
                <a class="game-result__action" id="result-games-link" href="{{ $gamesUrl }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                    <span>{{ __('game_shell.to_games') }}</span>
                </a>
            </x-slot:actions>

            <x-slot:notice>
                <div class="game-result__notice">
                    <x-menu.icon name="warning" aria-hidden="true" />
                    <p id="score-save-notice" role="alert" hidden></p>
                </div>
            </x-slot:notice>
        </x-game.result-window>

        @if ($multiplayerEnabled)
        <div id="mp-stop-modal" class="modal-overlay modal-overlay--secondary" role="dialog" aria-modal="true" aria-labelledby="mp-stop-title" aria-hidden="true" tabindex="-1" inert>
            <div class="modal-card name-modal-card">
                <div class="modal-icon">
                    <x-menu.icon name="warning" aria-hidden="true" />
                </div>
                <h2 class="modal-title" id="mp-stop-title">{{ __($mp.'stop_confirm') }}</h2>
                <p class="modal-message">{{ __($mp.'stop_note') }}</p>
                <div class="modal-buttons">
                    <button type="button" class="home-btn" data-modal-close>{{ __('games.delete_cancel_btn') }}</button>
                    <button type="button" class="ready-btn" id="mp-stop-confirm">
                        <x-menu.icon name="x" aria-hidden="true" />
                        {{ __($mp.'stop') }}
                    </button>
                </div>
            </div>
        </div>

        <x-game.result-window id="mpResultWindow" :eyebrow="__('game_shell.result_over')" :detail-label="__('game_shell.places')" copy>
            <x-slot:detail>
                <ol class="mp-ranking" id="mp-ranking"></ol>
            </x-slot:detail>

            <x-slot:actions>
                <button class="game-result__action game-result__action--main" id="mp-result-again" type="button" data-result-main>
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span>{{ __('game_shell.play_again') }}</span>
                </button>
                <button class="game-result__action" id="mp-result-setup" type="button">
                    <x-menu.icon name="settings" aria-hidden="true" />
                    <span>{{ __($mp.'new_setup') }}</span>
                </button>
                <a class="game-result__action" href="{{ $gamesUrl }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                    <span>{{ __('game_shell.to_games') }}</span>
                </a>
            </x-slot:actions>
        </x-game.result-window>
        @endif

        <div id="leaderboard-modal" class="modal-overlay modal-overlay--secondary" role="dialog" aria-modal="true" aria-labelledby="leaderboard-modal-title" aria-hidden="true" tabindex="-1" inert>
            <div class="modal-card free-game-leaderboard-card">
                <button type="button" class="modal-close" data-modal-close aria-label="{{ __('games.free_games.common.close_modal') }}">
                    <x-menu.icon name="x" aria-hidden="true" />
                </button>
                <div class="free-game-leaderboard-modal__head">
                    <div class="leaderboard-title" id="leaderboard-modal-title">
                        <x-menu.icon name="trophy" aria-hidden="true" />
                        {{ __('games.free_games.common.leaderboard_title') }}
                    </div>
                    <div class="leaderboard-subtitle">{{ __('games.free_games.memory.leaderboard_subtitle') }}</div>
                </div>
                <div class="leaderboard-status-slot"><div class="leaderboard-status" id="leaderboard-status" role="status">{{ __('games.free_games.common.leaderboard_loading') }}</div></div>
                <div class="leaderboard-scroll free-game-leaderboard-scroll" style="--lb-rows: {{ count($leaderboardSnapshot['rankings'] ?? []) }}">
                    <div class="leaderboard-list" id="leaderboard-list"></div>
                    <div @class(['leaderboard-empty', 'free-game-empty', 'hidden' => count($leaderboardSnapshot['rankings'] ?? []) > 0]) id="leaderboard-empty">
                        <span class="free-game-empty__icon" aria-hidden="true">
                            <x-menu.icon name="trophy" aria-hidden="true" />
                        </span>
                        <span class="free-game-empty__text">{{ __('games.free_games.common.leaderboard_empty') }}</span>
                    </div>
                </div>
                <a href="{{ Localization::path('/games/ratings') }}?tab={{ $gameKey }}" class="mt-3 inline-flex min-h-10 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5" data-rankings-link>
                    <x-menu.icon name="trophy" class="h-4 w-4" aria-hidden="true" />
                    {{ __('games.free_games.rankings.see_all') }}
                </a>
            </div>
        </div>
    </div>

    <section class="free-game-about mt-8 rounded-2xl border border-gray-100 bg-gray-50/70 p-4 dark:border-gray-800 dark:bg-white/[0.02]">
        <div class="flex items-start gap-2">
            <x-menu.icon name="info" class="mt-0.5 h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
            <h2 class="min-w-0 text-base font-semibold text-gray-900 dark:text-white/90">{{ __('games.free_game_about.memory.title') }}</h2>
        </div>

        <div class="mt-3 max-w-3xl space-y-3 text-sm leading-7 text-gray-500 dark:text-gray-400">
            <p>{{ __('games.free_game_about.memory.what') }}</p>
            <p>{{ __('games.free_game_about.memory.who') }}</p>
        </div>
    </section>
    <x-game.guest-gate :state="$guestGate ?? null" />

@endsection

@push('scripts')
    <script nonce="{{ $cspNonce }}">
        window.__FREE_GAME_CONFIG__ = {
            leaderboardUrl: @json(route('games.free.rankings', ['locale' => app()->getLocale(), 'game' => 'memory']), \App\Support\Json::SCRIPT),
            roundUrl: @json(route('games.free.rounds', ['locale' => app()->getLocale(), 'game' => 'memory']), \App\Support\Json::SCRIPT),
            progressUrl: @json(route('games.free.progress', ['locale' => app()->getLocale(), 'game' => 'memory']), \App\Support\Json::SCRIPT),
            analyticsUrl: @json(route('games.free.analytics', ['locale' => app()->getLocale(), 'game' => 'memory']), \App\Support\Json::SCRIPT),
            playTokenUrl: @json(route('games.free.play-token', ['locale' => app()->getLocale(), 'game' => 'memory']), \App\Support\Json::SCRIPT),
            badWordsUrl: @json(route('games.free.bad-words', ['locale' => app()->getLocale()]), \App\Support\Json::SCRIPT),
            assetBase: @json(asset($gameConfig['asset_base']), \App\Support\Json::SCRIPT),
            securityEnabled: @json((bool) config('edugames.security.frontend_enabled', false)),
            initialLeaderboard: @json($leaderboardSnapshot, \App\Support\Json::SCRIPT),
            i18n: @json($i18n, \App\Support\Json::SCRIPT),
        };
        const CURRENT_USER = @json($currentUsername, \App\Support\Json::SCRIPT);
        const CSRF_TOKEN = @json(csrf_token(), \App\Support\Json::SCRIPT);
        const LEADERBOARD_API = @json(route('games.free.rankings', ['locale' => app()->getLocale(), 'game' => 'memory']), \App\Support\Json::SCRIPT);
        let MEMORY_PLAY_TOKEN = @json($playToken, \App\Support\Json::SCRIPT);
    </script>
@endpush
