@php
    use App\Support\Localization;

    $locale = app()->getLocale();
    $questionCount = count($questions);
    $seoTitle = __('true_false.play_title', ['title' => $contentSet->title]).' - EduGames.uz';
    $seoDescription = $seo['description'];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $locale) }}" dir="{{ in_array($locale, config('localization.rtl', []), true) ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="light dark">
    <title>{{ $seoTitle }}</title>
    <meta name="description" content="{{ $seoDescription }}">
    <meta name="robots" content="{{ \App\Support\ContentSetRobots::for($contentSet) }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $seoTitle }}">
    <meta property="og:description" content="{{ $seoDescription }}">
    <meta property="og:url" content="{{ \App\Support\Localization::configuredAbsoluteUrl(\App\Support\Localization::contentSetCanonicalUrl() ?? url()->current()) }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $seoTitle }}">
    <meta name="twitter:description" content="{{ $seoDescription }}">
    @include('partials.seo-alternates')
    @include('partials.app-icons')
    @include('partials.service-worker')

    @include('partials.analytics-head')
    @include('partials.mathjax-head')

    @include('partials.theme-boot')

    @include('partials.game-play-record')
    @vite(['resources/js/true-false.js'])
    @include('partials.home-cards-play', ['game' => 'true_false'])

    @include('partials.game-background')

    <script nonce="{{ $cspNonce }}">
        window.__TRUE_FALSE__ = {
            locale: @json($locale, \App\Support\Json::SCRIPT),
            title: @json($contentSet->title, \App\Support\Json::SCRIPT),
            questionCount: @json($questionCount),
            questions: @json($questions, \App\Support\Json::SCRIPT),
            checkUrl: @json($checkUrl, \App\Support\Json::SCRIPT),
            restartUrl: @json($restartUrl, \App\Support\Json::SCRIPT),
            statementDay: @json($statementDay, \App\Support\Json::SCRIPT),
            i18n: {
                answerTrue: @json(__('true_false.play.answer_true'), \App\Support\Json::SCRIPT),
                answerFalse: @json(__('true_false.play.answer_false'), \App\Support\Json::SCRIPT),
                questionAlt: @json(__('true_false.play.question_alt'), \App\Support\Json::SCRIPT),
                imageUnavailable: @json(__('uploads.image_unavailable'), \App\Support\Json::SCRIPT),
                checkFailed: @json(__('true_false.play.check_failed'), \App\Support\Json::SCRIPT),
                checkStale: @json(__('true_false.play.check_stale'), \App\Support\Json::SCRIPT),
            },
            soundBase: @json(asset('assets/true-false/sound'), \App\Support\Json::SCRIPT),
            homeUrl: @json(Localization::path('/', $locale), \App\Support\Json::SCRIPT),
            hubUrl: @json(route('games.true-false.hub', ['locale' => $locale]), \App\Support\Json::SCRIPT),
            setUrl: @json(route('games.show', ['locale' => Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]), \App\Support\Json::SCRIPT),
        };
    </script>
</head>
<body>
    @include('partials.game-projection-note')
    @include('partials.analytics-noscript')
    @include('partials.cookie-consent')

    <x-games.play-topbar :brand-href="route('games.true-false.hub', ['locale' => $locale])" :heading="$contentSet->title">
        <x-slot:start>
            <x-games.play-topbar-pill icon="clock" :label="__('true_false.play.time')">
                <strong id="timerValue">00:00</strong>
            </x-games.play-topbar-pill>
        </x-slot:start>
        <x-slot:end>
            <x-games.play-topbar-pill icon="question-circle" :label="__('true_false.play.progress')">
                <strong id="currentRound">1</strong><span aria-hidden="true">/</span><span id="totalRounds">{{ max(1, $questionCount) }}</span>
            </x-games.play-topbar-pill>
            <x-games.play-topbar-pill icon="sparkles" :label="__('true_false.play.score')">
                <strong id="scoreValueMini">0</strong>
            </x-games.play-topbar-pill>
        </x-slot:end>
    </x-games.play-topbar>

    {{-- Outside .zoom-wrapper: a transformed ancestor becomes the containing
         block for position:fixed, which would scale this alert with the zoom. --}}
    <div class="check-status" id="checkStatus" role="status" aria-live="polite" hidden>
        <x-menu.icon name="warning" aria-hidden="true" />
        <span data-check-status-text></span>
        <button type="button" class="check-status__reload" data-check-status-reload hidden>{{ __('true_false.play.reload') }}</button>
    </div>

    <template data-icon-template="x"><x-menu.icon name="x" aria-hidden="true" /></template>
    <template data-icon-template="check"><x-menu.icon name="check" aria-hidden="true" /></template>

    <div class="zoom-wrapper">
        <main class="game-container" data-guest-gate-seal>
            <div class="game-wrapper" id="cardStack"></div>
        </main>
    </div>

    <div class="view-controls is-collapsed" id="viewCluster">
        <div class="view-group view-group--primary">
            <button class="view-home-btn" id="homeBtn" type="button" aria-label="{{ __('true_false.play.home') }}" title="{{ __('true_false.play.home') }}">
                <x-menu.icon name="home-solid" aria-hidden="true" />
            </button>
            <button class="view-settings-btn" id="viewSettingsBtn" type="button" aria-expanded="false" aria-controls="viewControls" aria-label="{{ __('true_false.play.settings') }}" title="{{ __('true_false.play.settings') }}">
                <x-menu.icon name="settings" aria-hidden="true" />
            </button>
        </div>

        <div class="view-controls-panel" id="viewControls" aria-hidden="true" hidden>
            <div class="view-group view-group--zoom">
                <button class="view-btn" id="zoomOutBtn" type="button" aria-label="{{ __('true_false.play.zoom_out') }}">
                    <x-menu.icon name="minus" aria-hidden="true" />
                </button>
                <span class="view-label" id="zoomLabel">100%</span>
                <button class="view-btn" id="zoomInBtn" type="button" aria-label="{{ __('true_false.play.zoom_in') }}">
                    <x-menu.icon name="plus" aria-hidden="true" />
                </button>
                <button class="view-btn" id="fullscreenBtn" type="button" aria-label="{{ __('true_false.play.fullscreen') }}" data-fullscreen-state="enter">
                    <x-menu.icon name="fullscreen-enter" class="fullscreen-icon fullscreen-icon--enter" aria-hidden="true" />
                    <x-menu.icon name="fullscreen-exit" class="fullscreen-icon fullscreen-icon--exit" aria-hidden="true" />
                </button>
            </div>

            <div class="view-group view-group--background">
                @include('partials.game-background-picker', ['direction' => 'up'])
            </div>
        </div>
    </div>

    <div class="overlay" id="overlay">
        <div class="win-modal" id="winModal">
            <div class="confetti" id="confetti"></div>
            <div class="trophy-icon">
                <x-menu.icon name="trophy" aria-hidden="true" />
            </div>
            <h2>{{ __('true_false.play.win_title') }}</h2>
            <div class="stats-grid">
                <div class="stat-item">
                    <x-menu.icon name="sparkles" aria-hidden="true" />
                    <div class="stat-info">
                        <span class="stat-label">{{ __('true_false.play.score') }}</span>
                        <span class="stat-value" id="finalScore">0</span>
                    </div>
                </div>
                <div class="stat-item">
                    <x-menu.icon name="clock" aria-hidden="true" />
                    <div class="stat-info">
                        <span class="stat-label">{{ __('true_false.play.time') }}</span>
                        <span class="stat-value" id="finalTime">00:00</span>
                    </div>
                </div>
            </div>
            <button class="replay-btn" id="replayBtn">
                <x-menu.icon name="refresh" aria-hidden="true" />
                {{ __('true_false.play.replay') }}
            </button>
        </div>
        <div class="game-over-modal" id="gameOverModal">
            <div class="game-over-icon">
                <x-menu.icon name="x" aria-hidden="true" />
            </div>
            <h2>{{ __('true_false.play.finished') }}</h2>
            <p class="game-over-text">{{ __('true_false.play.no_correct') }}</p>
            <div class="stats-grid">
                <div class="stat-item">
                    <x-menu.icon name="clock" aria-hidden="true" />
                    <div class="stat-info">
                        <span class="stat-label">{{ __('true_false.play.time') }}</span>
                        <span class="stat-value" id="gameOverTime">00:00</span>
                    </div>
                </div>
            </div>
            <button class="replay-btn" id="gameOverReplayBtn">
                <x-menu.icon name="refresh" aria-hidden="true" />
                {{ __('true_false.play.replay') }}
            </button>
        </div>
    </div>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
</body>
</html>
