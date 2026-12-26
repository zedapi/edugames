@extends('layouts.fullscreen-layout')

@php
    use App\Support\Localization;
    use App\Support\StructuredData;

    $title = __('games.flags_title');
    $flags = 'games.free_games.flags.';
    $gameImage = asset((string) ($gameConfig['image'] ?? 'images/games/feef7752-34fb-5a27-a7e9-bf0adc141454.webp'));
    $gamesUrl = Localization::path('/games');
    $homeUrl = Localization::path('/');
    $questionCountLabels = [
        20 => __('games.free_games.flags.count_fast'),
        30 => __('games.free_games.flags.count_standard'),
        50 => __('games.free_games.flags.count_extended'),
        200 => __('games.free_games.flags.count_marathon'),
    ];
    $stripFlags = ['uz' => [100, 50], 'jp' => [75, 50], 'br' => [100, 70], 'ke' => [75, 50], 'ca' => [100, 50]];
    $pictures = array_column($flagDataset, 'image', 'code');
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
        'leaderboardTop' => __('games.free_games.common.leaderboard_top'),
        'leaderboardQuestions' => __('games.free_games.flags.leaderboard_questions'),
        'newRecord' => __('games.free_games.common.new_record'),
        'prompt' => __('games.free_games.flags.prompt'),
        'emptyDataset' => __('games.free_games.flags.empty_dataset'),
        'resultTitle' => __('games.free_games.flags.result_title'),
        'resultPerfect' => __('games.free_games.flags.result_perfect'),
        'resultGreat' => __('games.free_games.flags.result_great'),
        'resultGood' => __('games.free_games.flags.result_good'),
        'resultRetry' => __('games.free_games.flags.result_retry'),
        'leaderboardSubtitle' => __('games.free_games.flags.leaderboard_subtitle'),
        'startFailed' => __('games.free_games.flags.start_failed'),
        'answerRight' => __($flags.'answer_right'),
        'answerWrong' => __($flags.'answer_wrong'),
        'loadFailed' => __($flags.'load_failed'),
    ];
    $resultFacts = [
        'time' => ['label' => __('game_shell.time'), 'icon' => 'clock'],
        'record' => ['label' => __('game_shell.record'), 'icon' => 'trophy'],
        'streak' => ['label' => __('games.free_games.flags.streak'), 'icon' => 'fire'],
    ];
@endphp

@push('head')
    @vite('resources/free-games/flags/entry.js')
    @include('partials.home-cards-play', ['game' => 'flags'])
    <meta name="color-scheme" content="light dark">
    @include('partials.game-background')
@endpush

@section('content')
    <div class="free-game-app free-game-page free-game-fullscreen" data-free-game-page data-game="flags" data-screen="settings" data-guest-gate-seal>
        <h1 class="sr-only">{{ $title }}</h1>

        <template data-icon-template="rank-top"><x-menu.icon name="ranking-star" aria-hidden="true" /></template>
        <template data-icon-template="rank-plain"><x-menu.icon name="hashtag" aria-hidden="true" /></template>
        <template data-icon-template="answer-right"><x-menu.icon name="check" class="flag-option__right" aria-hidden="true" /></template>
        <template data-icon-template="answer-wrong"><x-menu.icon name="x" class="flag-option__wrong" aria-hidden="true" /></template>

        <x-games.play-topbar :brand-href="$homeUrl">
            <x-slot:start>
                <a href="{{ $gamesUrl }}" class="game-play-topbar__action"
                    aria-label="{{ __('games.back_to_games') }}" title="{{ __('games.back_to_games') }}">
                    <x-menu.icon name="chevron-left" aria-hidden="true" />
                </a>

                <x-games.play-topbar-pill class="flags-stat flags-stat--total" icon="hashtag" :label="__('games.free_games.flags.total')">
                    <strong id="total-val">{{ $initialQuestionCount }}</strong>
                </x-games.play-topbar-pill>
            </x-slot:start>
            <x-slot:end>
                <x-games.play-topbar-pill class="flags-stat flags-stat--correct" icon="check" :label="__('games.free_games.flags.correct')">
                    <strong id="correct-val">0</strong>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill class="flags-stat flags-stat--record" icon="trophy" :label="__('games.free_games.common.record')">
                    <strong id="high-score-val">0/0</strong>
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

        <div class="free-game-shell" id="flags-shell" tabindex="-1">
            <x-game.setup-steps class="flags-setup" id="flags-setup" :title="$title" :subtitle="__($flags.'setup_subtitle')" :steps="[]">
                <div class="flags-strip" aria-hidden="true">
                    @foreach ($stripFlags as $code => [$width, $height])
                        <img src="{{ $pictures[$code] }}" alt="" width="{{ $width }}" height="{{ $height }}" style="flex-grow: {{ round($width / $height, 3) }}" decoding="async" draggable="false">
                    @endforeach
                </div>

                <x-game.setup-step name="count" :ask="__($flags.'ask_count')">
                    <x-game.setup-options class="flags-counts" step="count">
                        @foreach ($questionCounts as $count)
                            <x-game.setup-option class="flags-count" name="flags-count" :value="$count" :checked="$count === $initialQuestionCount">
                                <span class="flags-count__num">{{ $count }}</span>
                                <span class="flags-count__name">{{ $questionCountLabels[$count] ?? __($flags.'count_marathon') }}</span>
                                <span class="flags-count__about">{{ __($flags.'about_minutes', ['count' => max(2, (int) ceil($count * 6 / 60))]) }}</span>
                            </x-game.setup-option>
                        @endforeach
                    </x-game.setup-options>
                </x-game.setup-step>

                <x-slot:alert id="flags-empty-state" role="alert" hidden></x-slot:alert>
                <x-slot:finish>
                    <button type="button" class="setup-steps__main" id="ready-btn" data-guest-gate-play>
                        <x-menu.icon name="play" aria-hidden="true" />
                        {{ __('games.free_games.common.start') }}
                    </button>
                </x-slot:finish>
            </x-game.setup-steps>

            <div class="game-stage flags-stage" id="game-screen" hidden>
                <div class="flags-play" id="flags-play">
                    <x-game.stage-line bar="timer-bar" id="flags-line">
                        <span id="q-number">1 / {{ $initialQuestionCount }}</span>
                        <span class="flags-streak" id="flags-streak" hidden>
                            <x-menu.icon name="fire" aria-hidden="true" />
                            <span class="sr-only">{{ __($flags.'streak') }}</span>
                            <span id="streak-val">0</span>
                        </span>
                        <x-slot:end>
                            <span class="sr-only">{{ __('game_shell.time') }}</span>
                            <span class="game-line__time" id="timer-text">7</span>
                        </x-slot:end>
                    </x-game.stage-line>

                    <h2 class="flags-ask" id="flags-ask">{{ __($flags.'prompt') }}</h2>

                    <div class="flags-picture" id="flags-picture" data-state="waiting">
                        <img class="flags-picture__image" id="flag-image" alt="{{ __($flags.'prompt') }}" decoding="async" draggable="false">
                    </div>

                    <div class="flags-options" id="flag-options" role="group" aria-labelledby="flags-ask"></div>
                </div>

                <div class="flags-stopped" id="flags-stopped" hidden>
                    <x-menu.icon name="warning" class="flags-stopped__icon" aria-hidden="true" />
                    <p class="flags-stopped__text" id="flags-stopped-text" role="alert"></p>
                    <button type="button" class="setup-steps__main" id="flags-stopped-restart">
                        <x-menu.icon name="refresh" aria-hidden="true" />
                        {{ __('game_shell.restart') }}
                    </button>
                </div>

                <p class="sr-only" id="flags-live" role="status"></p>
            </div>
        </div>

        <div class="view-controls view-controls--card is-collapsed" id="flags-view-controls">
            <div class="view-group view-group--primary">
                <a class="view-home-btn" href="{{ $gamesUrl }}" aria-label="{{ __('games.free_games.common.home') }}" title="{{ __('games.free_games.common.home') }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                </a>
                <button type="button" class="view-settings-btn" id="flags-view-settings" aria-expanded="false" aria-controls="flags-view-panel" aria-label="{{ __('games.free_games.common.view_settings') }}" title="{{ __('games.free_games.common.view_settings') }}">
                    <x-menu.icon name="settings" aria-hidden="true" />
                </button>
            </div>

            <x-game.settings-card id="flags-view-panel">
                <x-game.settings-switch id="sound-toggle-btn" tone="sound" icon="volume-high" icon-off="volume-off" :label="__('game_shell.sound')" checked />

                <x-game.settings-switch id="flags-fullscreen" tone="screen" icon="fullscreen-enter" :label="__('game_shell.fullscreen')" />

                <x-game.settings-action id="flags-setup-btn" tone="ground" icon="game" :label="__('game_shell.game_settings')" hidden />

                <x-game.settings-action id="flags-leaderboard-btn" tone="music" icon="trophy" :label="__('game_shell.leaderboard')" aria-haspopup="dialog" aria-controls="leaderboard-modal" />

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

        <x-game.result-window id="resultWindow" :eyebrow="__('game_shell.result_over')" :score="__('game_shell.correct')" :facts="$resultFacts" copy>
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
                    <div class="leaderboard-subtitle">{{ __('games.free_games.flags.leaderboard_subtitle') }}</div>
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
