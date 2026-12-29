@php
    use App\Support\Localization;

    $locale = app()->getLocale();
    $questionCount = count($questions);
    $seoTitle = __('true_false.play_title', ['title' => $contentSet->title]).' - EduGames.uz';
    $seoDescription = $seo['description'];
    $resultFacts = [
        'time' => ['label' => __('game_shell.time'), 'icon' => 'clock'],
        'correct' => ['label' => __('game_shell.correct'), 'icon' => 'check'],
    ];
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
                verdictRight: @json(__('true_false.play.verdict_right'), \App\Support\Json::SCRIPT),
                verdictWrong: @json(__('true_false.play.verdict_wrong'), \App\Support\Json::SCRIPT),
                checkFailed: @json(__('true_false.play.check_failed'), \App\Support\Json::SCRIPT),
                checkStale: @json(__('true_false.play.check_stale'), \App\Support\Json::SCRIPT),
                roundOver: @json(__('true_false.play.round_over'), \App\Support\Json::SCRIPT),
                noCorrect: @json(__('game_shell.no_correct'), \App\Support\Json::SCRIPT),
                streak: @json(__('true_false.play.streak'), \App\Support\Json::SCRIPT),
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

    <x-games.play-topbar :brand-href="route('games.true-false.hub', ['locale' => $locale])" :heading="$contentSet->title"></x-games.play-topbar>

    {{-- Outside .zoom-wrapper: a transformed ancestor becomes the containing
         block for position:fixed, which would scale this alert with the zoom. --}}
    <div class="check-status" id="checkStatus" role="status" aria-live="polite" hidden>
        <x-menu.icon name="warning" aria-hidden="true" />
        <span data-check-status-text></span>
        <button type="button" class="check-status__reload" data-check-status-reload hidden>{{ __('true_false.play.reload') }}</button>
    </div>

    <div class="zoom-wrapper">
        <main class="game-container" data-guest-gate-seal>
            <div class="tf-board">
                <div class="tf-hud">
                    <div class="tf-disc tf-disc--time" id="timeDisc">
                        <svg class="tf-disc__ring" viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="50" r="46" pathLength="100"></circle><circle cx="50" cy="50" r="46" pathLength="100"></circle></svg>
                        <x-menu.icon name="clock" class="tf-disc__icon" aria-hidden="true" />
                        <strong id="timerValue">00:00</strong>
                        <span class="sr-only">{{ __('true_false.play.time') }}</span>
                    </div>
                    <div class="tf-disc tf-disc--round" id="roundDisc">
                        <svg class="tf-disc__ring" viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="50" r="46" pathLength="100"></circle><circle cx="50" cy="50" r="46" pathLength="100"></circle></svg>
                        <x-menu.icon name="layer-group" class="tf-disc__icon" aria-hidden="true" />
                        <strong><span id="currentRound">1</span><span class="tf-disc__of" aria-hidden="true">/</span><span id="totalRounds">{{ max(1, $questionCount) }}</span></strong>
                        <span class="sr-only">{{ __('true_false.play.progress') }}</span>
                        <span class="tf-streak" id="streakChip" role="status" hidden></span>
                    </div>
                    <div class="tf-disc tf-disc--score" id="scoreDisc">
                        <svg class="tf-disc__ring" viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="50" r="46" pathLength="100"></circle><circle cx="50" cy="50" r="46" pathLength="100"></circle></svg>
                        <x-menu.icon name="star-solid" class="tf-disc__icon" aria-hidden="true" />
                        <strong id="scoreValueMini">0</strong>
                        <span class="sr-only">{{ __('true_false.play.score') }}</span>
                        <span class="tf-gain" id="scoreGain" aria-hidden="true"></span>
                    </div>
                </div>
                <button class="answer-btn no-btn" id="noBtn" type="button" aria-label="{{ __('true_false.play.answer_false') }}">
                    <span class="answer-btn__disc"><x-menu.icon name="x" aria-hidden="true" /></span>
                    <span class="answer-btn__word">{{ __('true_false.play.answer_false') }}</span>
                </button>
                <div class="game-wrapper" id="cardStack" aria-live="polite"></div>
                <span class="sr-only" id="answerVerdict" role="status"></span>
                <button class="answer-btn yes-btn" id="yesBtn" type="button" aria-label="{{ __('true_false.play.answer_true') }}">
                    <span class="answer-btn__disc"><x-menu.icon name="check" aria-hidden="true" /></span>
                    <span class="answer-btn__word">{{ __('true_false.play.answer_true') }}</span>
                </button>
            </div>
        </main>
    </div>

    <div class="view-controls view-controls--card is-collapsed" id="viewCluster">
        <div class="view-group view-group--primary">
            <button class="view-home-btn" id="homeBtn" type="button" aria-label="{{ __('true_false.play.home') }}" title="{{ __('true_false.play.home') }}">
                <x-menu.icon name="home-solid" aria-hidden="true" />
            </button>
            <button class="view-settings-btn" id="viewSettingsBtn" type="button" aria-expanded="false" aria-controls="viewControls" aria-label="{{ __('true_false.play.settings') }}" title="{{ __('true_false.play.settings') }}">
                <x-menu.icon name="settings" aria-hidden="true" />
            </button>
        </div>

        <x-game.settings-card id="viewControls">
            <x-game.settings-stepper tone="size" icon="magnifying-glass-plus" :label="__('game_shell.size')" value="100%" value-id="zoomLabel">
                <x-slot:down id="zoomOutBtn" aria-label="{{ __('game_shell.zoom_out') }}" title="{{ __('game_shell.zoom_out') }}"></x-slot:down>
                <x-slot:up id="zoomInBtn" aria-label="{{ __('game_shell.zoom_in') }}" title="{{ __('game_shell.zoom_in') }}"></x-slot:up>
            </x-game.settings-stepper>

            <x-game.settings-switch id="fullscreenBtn" tone="screen" icon="fullscreen-enter" :label="__('game_shell.fullscreen')" />

            <x-game.settings-ground />
        </x-game.settings-card>
    </div>

    <x-game.result-window id="resultWindow" :eyebrow="__('game_shell.result_over')" :score="__('game_shell.score')" :facts="$resultFacts" copy>
        <x-slot:actions>
            <button class="game-result__action game-result__action--main" id="replayBtn" type="button" data-result-main>
                <x-menu.icon name="refresh" aria-hidden="true" />
                <span>{{ __('game_shell.play_again') }}</span>
            </button>
            <button class="game-result__action" id="toGamesBtn" type="button">
                <x-menu.icon name="home-solid" aria-hidden="true" />
                <span>{{ __('game_shell.to_games') }}</span>
            </button>
        </x-slot:actions>
    </x-game.result-window>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
</body>
</html>
