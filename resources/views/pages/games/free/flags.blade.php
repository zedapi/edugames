@extends('layouts.app')

@php
    use App\Support\Localization;
    use App\Support\StructuredData;

    $title = __('games.flags_title');
    $gameImage = asset((string) ($gameConfig['image'] ?? 'images/games/feef7752-34fb-5a27-a7e9-bf0adc141454.webp'));
    $gamesUrl = Localization::path('/games');
    $questionCountLabels = [
        20 => __('games.free_games.flags.count_fast'),
        30 => __('games.free_games.flags.count_standard'),
        50 => __('games.free_games.flags.count_extended'),
        200 => __('games.free_games.flags.count_marathon'),
    ];
    $streakLabel = trans('games.free_games.flags.streak');
    if ($streakLabel === 'games.free_games.flags.streak') {
        $streakLabel = match (app()->getLocale()) {
            'uz' => 'Ketma-ket',
            'ru' => 'Серия',
            'de' => 'Serie',
            'es' => 'Racha',
            default => 'Streak',
        };
    }
    $initialQuestionCount = $questionCounts[0] ?? 20;
    $seo = [
        'title' => $title.' - EduGames.uz',
        'description' => __('games.flags_description'),
        'canonical' => url()->current(),
        'robots' => 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
        'image' => $gameImage,
        'json_ld' => [
            [
                '@context' => 'https://schema.org',
                '@type' => 'Game',
                'name' => $title,
                'description' => __('games.flags_description'),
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
        'leaderboardTop' => __('games.free_games.common.leaderboard_top'),
        'leaderboardQuestions' => __('games.free_games.flags.leaderboard_questions'),
        'newRecord' => __('games.free_games.common.new_record'),
        'prompt' => __('games.free_games.flags.prompt'),
        'pickerLabel' => __('games.free_games.flags.picker_label'),
        'readyText' => __('games.free_games.flags.ready_text'),
        'emptyDataset' => __('games.free_games.flags.empty_dataset'),
        'resultTitle' => __('games.free_games.flags.result_title'),
        'resultPerfect' => __('games.free_games.flags.result_perfect'),
        'resultGreat' => __('games.free_games.flags.result_great'),
        'resultGood' => __('games.free_games.flags.result_good'),
        'resultRetry' => __('games.free_games.flags.result_retry'),
        'correct' => __('games.free_games.flags.correct'),
        'total' => __('games.free_games.flags.total'),
        'elapsed' => __('games.free_games.common.time'),
        'best' => __('games.free_games.common.record'),
        'streak' => $streakLabel,
        'leaderboardSubtitle' => __('games.free_games.flags.leaderboard_subtitle'),
        'resultScore' => __('games.free_games.flags.result_score'),
        'questionStatus' => __('games.free_games.flags.question_status'),
        'soundOn' => __('games.free_games.flags.sound_on'),
        'soundOff' => __('games.free_games.flags.sound_off'),
        'startFailed' => __('games.free_games.flags.start_failed'),
        'imageFallback' => __('games.free_games.flags.image_fallback'),
    ];
@endphp

@push('head')
    @vite('resources/free-games/flags/entry.js')
@endpush

@section('content')
    <div class="free-game-page" data-free-game-page data-game="flags">
        <h1 class="sr-only">{{ $title }}</h1>

        <template data-icon-template="rank-top"><x-menu.icon name="ranking-star" aria-hidden="true" /></template>
        <template data-icon-template="rank-plain"><x-menu.icon name="hashtag" aria-hidden="true" /></template>
        <template data-icon-template="sound-on"><x-menu.icon name="volume-high" aria-hidden="true" /></template>
        <template data-icon-template="sound-off"><x-menu.icon name="volume-off" aria-hidden="true" /></template>
        <template data-icon-template="result-trophy"><x-menu.icon name="trophy" aria-hidden="true" /></template>
        <template data-icon-template="result-medal"><x-menu.icon name="ranking-star" aria-hidden="true" /></template>
        <template data-icon-template="result-map"><x-menu.icon name="map" aria-hidden="true" /></template>
        <template data-icon-template="result-retry"><x-menu.icon name="refresh" aria-hidden="true" /></template>
        <template data-icon-template="result-neutral"><x-menu.icon name="globe" aria-hidden="true" /></template>

        <div class="flags-shell">
            <section class="game-surface flags-surface" data-guest-gate-seal>
                <div class="game-topbar flags-surface__topbar">
                    <a href="{{ $gamesUrl }}" class="free-game-back" aria-label="{{ __('games.back_to_games') }}" title="{{ __('games.back_to_games') }}">
                        <x-menu.icon name="chevron-left" aria-hidden="true" />
                        <span class="free-game-back__label">{{ __('games.back_to_games') }}</span>
                    </a>

                    <div class="stats-bar" role="group" aria-label="{{ __('games.free_games.common.score') }}">
                        <div class="stat-item">
                            <span class="stat-label">{{ __('games.free_games.flags.correct') }}</span>
                            <div class="stat-value-wrap">
                                <span class="stat-value" id="correct-val">0</span>
                            </div>
                        </div>
                        <div class="stat-item">
                            <span class="stat-label">{{ __('games.free_games.flags.total') }}</span>
                            <div class="stat-value-wrap">
                                <span class="stat-value" id="total-val">{{ $initialQuestionCount }}</span>
                            </div>
                        </div>
                        <div class="stat-item">
                            <span class="stat-label">{{ __('games.free_games.common.record') }}</span>
                            <div class="stat-value-wrap">
                                <span class="stat-value stat-value-gold" id="high-score-val">0/0</span>
                            </div>
                        </div>
                    </div>

                    <div class="flags-toolbar">
                        <div class="identity-card flags-identity-card">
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
                            </div>
                        </div>

                        <button type="button" class="flags-sound-toggle" id="sound-toggle-btn" aria-pressed="true" aria-label="{{ __('games.free_games.flags.sound_on') }}">
                            <x-menu.icon name="volume-high" data-sound-icon aria-hidden="true" />
                            <span id="sound-toggle-label">{{ __('games.free_games.flags.sound_on') }}</span>
                        </button>
                    </div>
                </div>

                    <div class="flags-stage">
                        <div class="flags-intro" id="intro-screen">
                            <div class="flags-intro__panel">
                                <div class="flags-intro__copy">
                                    <h2 class="flags-intro__title">{{ __('games.free_games.flags.picker_label') }}</h2>
                                    <p class="flags-intro__text">{{ __('games.free_games.flags.ready_text') }}</p>
                                </div>

                                <div class="question-count-picker">
                                    <div class="question-count-grid">
                                        @foreach ($questionCounts as $count)
                                            <button type="button" class="question-count-btn{{ $count === $initialQuestionCount ? ' is-active' : '' }}" data-question-count="{{ $count }}" aria-pressed="{{ $count === $initialQuestionCount ? 'true' : 'false' }}">
                                            <span class="question-count-btn__count">{{ $count }}</span>
                                            <span class="question-count-btn__label">{{ $questionCountLabels[$count] ?? __('games.free_games.flags.count_marathon') }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            </div>

                            <p class="flags-empty-state hidden" id="flags-empty-state">{{ __('games.free_games.flags.empty_dataset') }}</p>
                        </div>

                        <section class="leaderboard-card" id="leaderboard-card">
                            <div class="leaderboard-head">
                                <div>
                                    <div class="leaderboard-title">
                                        <x-menu.icon name="trophy" aria-hidden="true" />
                                        {{ __('games.free_games.common.leaderboard_title') }}
                                    </div>
                                    <div class="leaderboard-subtitle">{{ __('games.free_games.flags.leaderboard_subtitle') }}</div>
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
                        </div>

                    <div class="flags-game hidden" id="game-screen">
                        <div class="flags-livebar">
                            <div class="flags-livebar__group">
                                <span class="flags-pill" id="q-number">1 / {{ $initialQuestionCount }}</span>
                                <span class="flags-pill flags-pill--streak">
                                    <x-menu.icon name="fire" aria-hidden="true" />
                                    <span id="streak-val">0</span>
                                </span>
                            </div>
                            <span class="flags-pill flags-pill--time" id="timer-display">
                                <x-menu.icon name="clock" aria-hidden="true" />
                                <span id="timer-text">7</span>s
                            </span>
                        </div>

                        <div class="flags-meter" aria-hidden="true">
                            <div class="flags-meter__fill" id="progress-bar"></div>
                        </div>
                        <div class="flags-meter flags-meter--timer" aria-hidden="true">
                            <div class="flags-meter__fill flags-meter__fill--timer" id="timer-bar"></div>
                        </div>

                        <div class="flags-card">
                            <h2 class="flags-card__prompt">{{ __('games.free_games.flags.prompt') }}</h2>
                            <div class="flags-card__flag">
                                <div class="flags-card__flag-frame" aria-live="polite">
                                    <img id="flag-image" class="flags-board__flag-image hidden" alt="{{ __('games.free_games.flags.prompt') }}">
                                    <div id="flag-fallback" class="flags-board__flag-fallback hidden" aria-hidden="true"></div>
                                </div>
                            </div>

                            <div class="flags-card__body">
                                <div class="flags-options" id="flag-options"></div>
                            </div>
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
                    <div class="modal-card flags-result-modal">
                        <button type="button" class="modal-close" data-modal-close aria-label="{{ __('games.free_games.common.close_modal') }}">
                            <x-menu.icon name="x" aria-hidden="true" />
                        </button>

                        <div class="modal-icon" id="result-icon">
                            <x-menu.icon name="globe" aria-hidden="true" />
                        </div>

                        <h2 class="modal-title" id="result-title">{{ __('games.free_games.flags.result_title') }}</h2>
                        <div class="flags-result-score" id="result-percent">0 / 0</div>
                        <p class="flags-result-copy" id="result-motivation"></p>

                        <div class="flags-result-grid">
                            <div class="flags-result-stat">
                                <span class="flags-result-stat__value" id="final-score">0</span>
                                <span class="flags-result-stat__label">{{ __('games.free_games.flags.correct') }}</span>
                            </div>
                            <div class="flags-result-stat">
                                <span class="flags-result-stat__value" id="final-total">0</span>
                                <span class="flags-result-stat__label">{{ __('games.free_games.flags.total') }}</span>
                            </div>
                            <div class="flags-result-stat">
                                <span class="flags-result-stat__value" id="final-time">0s</span>
                                <span class="flags-result-stat__label">{{ __('games.free_games.common.time') }}</span>
                            </div>
                            <div class="flags-result-stat">
                                <span class="flags-result-stat__value" id="final-best">0/0</span>
                                <span class="flags-result-stat__label">{{ __('games.free_games.common.record') }}</span>
                            </div>
                            <div class="flags-result-stat">
                                <span class="flags-result-stat__value" id="final-streak">0</span>
                                <span class="flags-result-stat__label">{{ $streakLabel }}</span>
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
    </div>

    <section class="mt-8 rounded-2xl border border-gray-100 bg-gray-50/70 p-4 dark:border-gray-800 dark:bg-white/[0.02]">
        <div class="flex items-start gap-2">
            <x-menu.icon name="info" class="mt-0.5 h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
            <h2 class="min-w-0 text-base font-semibold text-gray-900 dark:text-white/90">{{ __('games.free_game_about.flags.title') }}</h2>
        </div>

        <div class="mt-3 max-w-3xl space-y-3 text-sm leading-7 text-gray-500 dark:text-gray-400">
            <p>{{ __('games.free_game_about.flags.what') }}</p>
            <p>{{ __('games.free_game_about.flags.who') }}</p>
        </div>
    </section>
    <x-game.guest-gate :state="$guestGate ?? null" />

@endsection

@push('scripts')
    <script nonce="{{ $cspNonce }}">
        window.__FREE_GAME_CONFIG__ = {
            leaderboardUrl: @json(route('games.free.rankings', ['locale' => app()->getLocale(), 'game' => 'flags']), \App\Support\Json::SCRIPT),
            roundUrl: @json(route('games.free.rounds', ['locale' => app()->getLocale(), 'game' => 'flags']), \App\Support\Json::SCRIPT),
            progressUrl: @json(route('games.free.progress', ['locale' => app()->getLocale(), 'game' => 'flags']), \App\Support\Json::SCRIPT),
            analyticsUrl: @json(route('games.free.analytics', ['locale' => app()->getLocale(), 'game' => 'flags']), \App\Support\Json::SCRIPT),
            playTokenUrl: @json(route('games.free.play-token', ['locale' => app()->getLocale(), 'game' => 'flags']), \App\Support\Json::SCRIPT),
            badWordsUrl: @json(route('games.free.bad-words', ['locale' => app()->getLocale()]), \App\Support\Json::SCRIPT),
            assetBase: @json(asset($gameConfig['asset_base']), \App\Support\Json::SCRIPT),
            securityEnabled: @json((bool) config('edugames.security.frontend_enabled', false)),
            dataset: @json($flagDataset, \App\Support\Json::SCRIPT),
            questionCounts: @json($questionCounts, \App\Support\Json::SCRIPT),
            initialLeaderboard: @json($leaderboardSnapshot, \App\Support\Json::SCRIPT),
            i18n: @json($i18n, \App\Support\Json::SCRIPT),
        };
        const CURRENT_USER = @json($currentUsername, \App\Support\Json::SCRIPT);
        const CSRF_TOKEN = @json(csrf_token(), \App\Support\Json::SCRIPT);
        const LEADERBOARD_API = @json(route('games.free.rankings', ['locale' => app()->getLocale(), 'game' => 'flags']), \App\Support\Json::SCRIPT);
        let FLAGS_PLAY_TOKEN = @json($playToken, \App\Support\Json::SCRIPT);
    </script>
@endpush
