@extends('layouts.fullscreen-layout')

@php
    use App\Support\Localization;
    use App\Support\StructuredData;

    $title = __('games.memory_title');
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
        'startLabel' => __('games.free_games.common.start'),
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
        'fullscreenEnter' => __('games.free_games.common.fullscreen_enter'),
        'fullscreenExit' => __('games.free_games.common.fullscreen_exit'),
        'gameTitle' => __('games.memory_title'),
        'mpLevel' => __('games.free_games.common.level'),
        'mpTimeLeft' => __('games.free_games.multiplayer.time_left'),
        'mpScore' => __('games.free_games.common.score'),
        'mpWinner' => __('games.free_games.multiplayer.winner', ['name' => ':name']),
        'mpDraw' => __('games.free_games.multiplayer.draw'),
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
        <template data-icon-template="result-trophy"><x-menu.icon name="trophy" aria-hidden="true" /></template>
        <template data-icon-template="result-medal"><x-menu.icon name="ranking-star" aria-hidden="true" /></template>
        <template data-icon-template="result-map"><x-menu.icon name="map" aria-hidden="true" /></template>
        <template data-icon-template="result-retry"><x-menu.icon name="refresh" aria-hidden="true" /></template>
        <template data-icon-template="result-neutral"><x-menu.icon name="clock" aria-hidden="true" /></template>
        @if ($multiplayerEnabled)
            <template data-icon-template="mp-lock"><x-menu.icon name="lock" aria-hidden="true" /></template>
            <template data-icon-template="mp-skip"><x-menu.icon name="check" aria-hidden="true" /></template>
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
                @endif

                <x-games.play-topbar-pill icon="layer-group" :label="__('games.free_games.common.level')">
                    <strong id="level-val">1</strong>
                </x-games.play-topbar-pill>
            </x-slot:start>
            <x-slot:end>
                @if ($multiplayerEnabled)
                <x-games.play-topbar-pill id="mp-countdown" icon="clock" :label="__($mp.'time_left')">
                    <strong>0:00</strong>
                </x-games.play-topbar-pill>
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
            <div class="free-game-settings" id="memory-settings">
                <div class="free-game-settings__head">
                    <span class="free-game-settings__icon" aria-hidden="true">
                        <x-menu.icon name="layer-group" aria-hidden="true" />
                    </span>
                    <div class="free-game-settings__heading">
                        <h2 class="free-game-settings__title">{{ __('games.memory_title') }}</h2>
                        <p class="free-game-settings__subtitle">{{ __('games.memory_description') }}</p>
                    </div>
                </div>

                <div class="free-game-settings__identity" id="identity-card">
                    <div class="ma-alert free-game-start-notice">
                        <span class="ma-alert__icon" aria-hidden="true">
                            <x-menu.icon name="warning" aria-hidden="true" />
                        </span>
                        <p class="ma-alert__text" id="start-notice" role="alert" hidden></p>
                    </div>
                </div>

                @if ($multiplayerEnabled)
                <div class="mp-setup">
                    <div class="mp-section">
                        <div class="mp-section__head" id="mp-count-label">
                            <x-menu.icon name="users" aria-hidden="true" />
                            <span>{{ __($mp.'players_label') }}</span>
                        </div>
                        <div class="mp-chips" role="radiogroup" aria-labelledby="mp-count-label">
                            @foreach ([1, 2, 3, 4] as $n)
                                <label class="mp-chip">
                                    <input type="radio" name="mp-count" value="{{ $n }}" @checked($n === 1)>
                                    <span>{{ $n === 1 ? __($mp.'players_single') : __($mp.'players_count', ['count' => $n]) }}</span>
                                </label>
                            @endforeach
                        </div>
                        <p class="mp-note" data-mp-small hidden>
                            <x-menu.icon name="warning" aria-hidden="true" />
                            <span>{{ __($mp.'small_screen') }}</span>
                        </p>
                        <p class="mp-note" data-mp-too-small hidden>
                            <x-menu.icon name="warning" aria-hidden="true" />
                            <span>{{ __($mp.'too_small') }}</span>
                        </p>
                    </div>

                    <div class="mp-section" data-mp-duration hidden>
                        <div class="mp-section__head" id="mp-minutes-label">
                            <x-menu.icon name="clock" aria-hidden="true" />
                            <span>{{ __($mp.'duration_label') }}</span>
                        </div>
                        <div class="mp-chips" role="radiogroup" aria-labelledby="mp-minutes-label">
                            @foreach ([1, 2, 3, 5] as $m)
                                <label class="mp-chip">
                                    <input type="radio" name="mp-minutes" value="{{ $m }}" @checked($m === 2)>
                                    <span>{{ __($mp.'minutes', ['count' => $m]) }}</span>
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <div class="mp-section" data-mp-names hidden>
                        <div class="mp-section__head">
                            <x-menu.icon name="user-profile" aria-hidden="true" />
                            <span>{{ __($mp.'names_label') }}</span>
                        </div>
                        <div class="mp-names">
                            @foreach ([1, 2, 3, 4] as $n)
                                <div class="mp-name" data-mp-name-row @if ($n > 2) hidden @endif>
                                    <label for="mp-name-{{ $n }}">{{ __($mp.'player_n', ['number' => $n]) }}</label>
                                    <input type="text" class="ym-disable-keys" id="mp-name-{{ $n }}" data-mp-name maxlength="20" autocomplete="off"
                                        placeholder="{{ __($mp.'player_n', ['number' => $n]) }}"
                                        aria-describedby="mp-name-error-{{ $n }}">
                                    <p class="mp-name__error" id="mp-name-error-{{ $n }}" data-mp-name-error role="alert" hidden></p>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <p class="mp-note" data-mp-hint hidden>
                        <x-menu.icon name="info" aria-hidden="true" />
                        <span>{{ __($mp.'touch_hint') }}</span>
                    </p>
                </div>
                @else
                @php
                    $plusLink = '<a href="'.e(Localization::path('/pricing')).'">'.e(__($mp.'plus_action')).'</a>';
                @endphp
                <p class="mp-note">
                    <x-menu.icon name="lock" aria-hidden="true" />
                    <span>{!! __($mp.'plus_only', ['link' => $plusLink]) !!}</span>
                </p>
                @endif

                <div class="free-game-settings__foot">
                    <button id="ready-btn" class="ready-btn" type="button" data-guest-gate-play>
                        <x-menu.icon name="check" aria-hidden="true" />
                        {{ __('games.free_games.common.start') }}
                    </button>
                </div>
            </div>

            @if ($multiplayerEnabled)
            <div class="free-game-mp" id="mp-stage" hidden></div>
            @endif

            <div class="game-container is-start">
                <div class="game-play" id="game-play">
                    <div class="timer-section hidden">
                        <div class="timer-info">
                            <span id="status-text">{{ __('games.free_games.memory.status_memorize') }}</span>
                            <div class="timer-controls">
                                <span class="timer-badge" id="timer-display">10</span>
                                <button type="button" class="restart-inline-btn prep-skip-btn hidden" id="prep-skip-btn">
                                    <x-menu.icon name="check" aria-hidden="true" />
                                    <span>{{ __('games.free_games.memory.ready') }}</span>
                                </button>
                                <button type="button" class="restart-inline-btn hidden" id="restart-inline-btn">
                                    <x-menu.icon name="refresh" aria-hidden="true" />
                                    <span>{{ __('games.free_games.common.restart_inline') }}</span>
                                </button>
                            </div>
                        </div>
                        <div class="timer-bar-wrapper">
                            <div class="timer-bar" id="timer-bar"></div>
                        </div>
                    </div>

                    <div class="board-shell">
                        <div class="game-board" id="grid"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="view-controls is-collapsed" id="memory-view-controls">
            <div class="view-group view-group--primary">
                <a class="view-home-btn" href="{{ $gamesUrl }}" aria-label="{{ __('games.free_games.common.home') }}" title="{{ __('games.free_games.common.home') }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                </a>
                <button type="button" class="view-settings-btn" id="memory-view-settings" aria-expanded="false" aria-controls="memory-view-panel" aria-label="{{ __('games.free_games.common.view_settings') }}" title="{{ __('games.free_games.common.view_settings') }}">
                    <x-menu.icon name="settings" aria-hidden="true" />
                </button>
            </div>

            <div class="view-controls-panel" id="memory-view-panel" role="group" aria-label="{{ __('games.free_games.common.view_settings') }}" aria-hidden="true" hidden>
                <div class="view-group">
                    <button type="button" class="view-btn" id="memory-leaderboard-btn" aria-haspopup="dialog" aria-controls="leaderboard-modal" aria-label="{{ __('games.free_games.common.leaderboard_open') }}" title="{{ __('games.free_games.common.leaderboard_open') }}">
                        <x-menu.icon name="trophy" aria-hidden="true" />
                    </button>
                </div>

                <div class="view-group">
                    <button type="button" class="view-btn" id="memory-fullscreen" data-fullscreen-state="enter" aria-label="{{ __('games.free_games.common.fullscreen_enter') }}" title="{{ __('games.free_games.common.fullscreen_enter') }}">
                        <x-menu.icon name="fullscreen-enter" class="fullscreen-icon fullscreen-icon--enter" aria-hidden="true" />
                        <x-menu.icon name="fullscreen-exit" class="fullscreen-icon fullscreen-icon--exit" aria-hidden="true" />
                    </button>
                </div>

                <div class="view-group view-group--background">
                    @include('partials.game-background-picker', ['tailwind' => true, 'direction' => 'up'])
                </div>
            </div>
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

        <div id="modal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="result-title" tabindex="-1">
            <div class="modal-card">
                <button type="button" class="modal-close" data-modal-close aria-label="{{ __('games.free_games.common.close_modal') }}">
                    <x-menu.icon name="x" aria-hidden="true" />
                </button>

                <div class="modal-icon" id="result-icon">
                    <x-menu.icon name="clock" aria-hidden="true" />
                </div>

                <h2 class="modal-title" id="result-title">{{ __('games.free_games.common.result') }}</h2>
                <div class="modal-score" id="result-percent">0%</div>
                <p class="modal-message" id="result-motivation"></p>

                <div class="modal-stats">
                    <div class="modal-stat">
                        <span class="modal-stat-value" id="final-level">1</span>
                        <span class="modal-stat-label">{{ __('games.free_games.common.level') }}</span>
                    </div>
                    <div class="modal-stat">
                        <span class="modal-stat-value" id="final-score">0</span>
                        <span class="modal-stat-label">{{ __('games.free_games.common.score') }}</span>
                    </div>
                    <div class="modal-stat">
                        <span class="modal-stat-value modal-stat-value-gold" id="final-high-score">0</span>
                        <span class="modal-stat-label">{{ __('games.free_games.common.record') }}</span>
                    </div>
                </div>

                <div class="result-feedback-slot">

                    <p class="new-record-text" id="new-record-text"></p>

                    <div class="ma-alert result-save-alert">

                        <span class="ma-alert__icon" aria-hidden="true">

                            <x-menu.icon name="warning" aria-hidden="true" />

                        </span>

                        <p class="ma-alert__text" id="score-save-notice" role="alert" hidden></p>

                    </div>

                </div>

                <div class="modal-buttons">
                    <button class="restart-btn" id="result-restart-btn" type="button">
                        <x-menu.icon name="refresh" aria-hidden="true" />
                        {{ __('games.free_games.common.restart') }}
                    </button>
                    <button class="home-btn" id="result-leaderboard-btn" type="button" aria-haspopup="dialog" aria-controls="leaderboard-modal">
                        <x-menu.icon name="trophy" aria-hidden="true" />
                        {{ __('games.free_games.common.leaderboard_open') }}
                    </button>
                    <a href="{{ $gamesUrl }}" class="home-btn">
                        <x-menu.icon name="home" aria-hidden="true" />
                        {{ __('games.free_games.common.home') }}
                    </a>
                </div>
            </div>
        </div>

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

        <div id="mp-result-modal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="mp-result-title" aria-hidden="true" tabindex="-1" inert>
            <div class="modal-card">
                <div class="modal-icon">
                    <x-menu.icon name="trophy" aria-hidden="true" />
                </div>
                <h2 class="modal-title" id="mp-result-title"></h2>
                <ol class="mp-ranking" id="mp-ranking"></ol>
                <p class="modal-message">{{ __($mp.'not_saved') }}</p>
                <div class="modal-buttons">
                    <button class="restart-btn" id="mp-result-again" type="button">
                        <x-menu.icon name="refresh" aria-hidden="true" />
                        {{ __('games.free_games.common.restart') }}
                    </button>
                    <button class="home-btn" id="mp-result-setup" type="button">
                        <x-menu.icon name="settings" aria-hidden="true" />
                        {{ __($mp.'new_setup') }}
                    </button>
                </div>
            </div>
        </div>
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
