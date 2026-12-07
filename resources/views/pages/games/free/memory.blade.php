@extends('layouts.app')

@php
    use App\Support\Localization;
    use App\Support\StructuredData;

    $title = __('games.memory_title');
    $gameImage = asset((string) ($gameConfig['image'] ?? 'images/games/d622881f-09d9-5ce2-ae0d-9b575a7bf957.webp'));
    $gamesUrl = Localization::path('/games');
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
    ];
@endphp

@push('head')
    @vite('resources/free-games/memory/entry.js')
@endpush

@section('content')
    <div class="free-game-page" data-free-game-page data-game="memory" data-active-panel="play">
        <h1 class="sr-only">{{ $title }}</h1>

        <template data-icon-template="rank-top"><x-menu.icon name="ranking-star" aria-hidden="true" /></template>
        <template data-icon-template="rank-plain"><x-menu.icon name="hashtag" aria-hidden="true" /></template>
        <template data-icon-template="result-trophy"><x-menu.icon name="trophy" aria-hidden="true" /></template>
        <template data-icon-template="result-medal"><x-menu.icon name="ranking-star" aria-hidden="true" /></template>
        <template data-icon-template="result-map"><x-menu.icon name="map" aria-hidden="true" /></template>
        <template data-icon-template="result-retry"><x-menu.icon name="refresh" aria-hidden="true" /></template>
        <template data-icon-template="result-neutral"><x-menu.icon name="clock" aria-hidden="true" /></template>

        <div class="free-game-switcher" role="tablist" aria-label="{{ $title }}">
            <button type="button" data-panel-target="play" aria-controls="memory-play-panel" aria-selected="true">
                {{ __('games.play_tug_of_war') }}
            </button>
            <button type="button" data-panel-target="leaderboard" aria-controls="memory-leaderboard-panel" aria-selected="false">
                {{ __('games.free_games.common.leaderboard_title') }}
            </button>
        </div>

        <div class="free-game-workspace">
            <div class="free-game-main" data-panel="play" id="memory-play-panel">
                <section class="game-surface" data-guest-gate-seal>
                    <div class="game-topbar">
                        <a href="{{ $gamesUrl }}" class="free-game-back" aria-label="{{ __('games.back_to_games') }}" title="{{ __('games.back_to_games') }}">
                            <x-menu.icon name="chevron-left" aria-hidden="true" />
                            <span class="free-game-back__label">{{ __('games.back_to_games') }}</span>
                        </a>

                        <div class="stats-bar" role="group" aria-label="{{ __('games.free_games.common.score') }}">
                            <div class="stat-item">
                                <span class="stat-label">{{ __('games.free_games.common.level') }}</span>
                                <div class="stat-value-wrap">
                                    <span class="stat-value" id="level-val">1</span>
                                    <span class="stat-max">/ 10</span>
                                </div>
                            </div>
                            <div class="stat-item">
                                <span class="stat-label">{{ __('games.free_games.common.score') }}</span>
                                <div class="stat-value-wrap">
                                    <span class="stat-value" id="score-val">0</span>
                                </div>
                            </div>
                            <div class="stat-item">
                                <span class="stat-label">{{ __('games.free_games.common.record') }}</span>
                                <div class="stat-value-wrap">
                                    <span class="stat-value stat-value-gold" id="high-score-val">0</span>
                                </div>
                            </div>
                        </div>

                        <div class="identity-card">
                            <div class="identity-card__controls">
                                <button type="button" class="player-identity-btn" id="edit-name-btn" aria-haspopup="dialog" aria-controls="name-modal">
                                    <span class="player-identity-btn__leading">
                                        <x-menu.icon name="user-profile" aria-hidden="true" />
                                    </span>
                                    <span class="player-identity-btn__content">
                                        <span class="player-identity-btn__label">{{ __('games.free_games.common.name') }}</span>
                                        <span class="player-identity-btn__name" id="player-display-name">{{ $currentUsername ?: __('games.free_games.common.name_placeholder') }}</span>
                                    </span>
                                    <span class="player-identity-btn__edit" aria-hidden="true">
                                        <x-menu.icon name="edit" aria-hidden="true" />
                                    </span>
                                </button>

                                <button id="ready-btn" class="ready-btn" type="button" data-guest-gate-play>
                                    <x-menu.icon name="check" aria-hidden="true" />
                                    {{ __('games.free_games.common.start') }}
                                </button>
                            </div>

                            <div class="ma-alert free-game-start-notice">
                                <span class="ma-alert__icon" aria-hidden="true">
                                    <x-menu.icon name="warning" aria-hidden="true" />
                                </span>
                                <p class="ma-alert__text" id="start-notice" role="alert" hidden></p>
                            </div>
                        </div>
                    </div>

                    <div class="game-container is-start">
                        <div class="game-play" id="game-play">
                            <div class="timer-section hidden">
                                <div class="timer-info">
                                    <span id="status-text">{{ __('games.free_games.memory.status_memorize') }}</span>
                                    <div class="timer-controls">
                                        <span class="timer-badge" id="timer-display">10</span>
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
                                <input type="text" id="player-name" aria-describedby="player-name-hint" value="{{ $currentUsername }}" placeholder="{{ __('games.free_games.common.name_placeholder') }}" maxlength="64" autocomplete="nickname">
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
                                <a href="{{ $gamesUrl }}" class="home-btn">
                                    <x-menu.icon name="home" aria-hidden="true" />
                                    {{ __('games.free_games.common.home') }}
                                </a>
                            </div>
                        </div>
                    </div>
                </section>
            </div>

            <aside class="free-game-sidebar" data-panel="leaderboard" id="memory-leaderboard-panel">
                <section class="leaderboard-card" id="leaderboard-card">
                    <div class="leaderboard-head">
                        <div>
                            <div class="leaderboard-title">
                                <x-menu.icon name="trophy" aria-hidden="true" />
                                {{ __('games.free_games.common.leaderboard_title') }}
                            </div>
                            <div class="leaderboard-subtitle">{{ __('games.free_games.memory.leaderboard_subtitle') }}</div>
                        </div>
                        <div class="leaderboard-pill">
                            <x-menu.icon name="ranking-star" aria-hidden="true" />
                            {{ __('games.free_games.common.leaderboard_top') }}
                        </div>
                    </div>

                    <div class="leaderboard-status-slot"><div class="leaderboard-status" id="leaderboard-status" role="status">{{ __('games.free_games.common.leaderboard_loading') }}</div></div>
                    <div class="leaderboard-scroll" style="--lb-rows: {{ count($leaderboardSnapshot['rankings'] ?? []) }}">
                        <div class="leaderboard-list" id="leaderboard-list"></div>
                        <div @class(['leaderboard-empty', 'hidden' => count($leaderboardSnapshot['rankings'] ?? []) > 0]) id="leaderboard-empty">{{ __('games.free_games.common.leaderboard_empty') }}</div>
                    </div>
                </section>
            </aside>
        </div>
    </div>

    <section class="mt-8 rounded-2xl border border-gray-100 bg-gray-50/70 p-4 dark:border-gray-800 dark:bg-white/[0.02]">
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
