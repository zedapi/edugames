@php
    use App\Services\Games\GameContentService;
    use App\Support\Localization;
    use Illuminate\Support\Str;

    $locale = app()->getLocale();
    $questionCount = count($questions);
    $seoTitle = $title.' - EduGames.uz';
    $seoDescription = $seo['description'];
    $resultTitleId = 'oddOneOutResultTitle-'.Str::lower(Str::random(8));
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
    <meta name="robots" content="{{ $contentSet->visibility === GameContentService::VISIBILITY_PUBLIC ? 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1' : 'noindex, nofollow' }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $seoTitle }}">
    <meta property="og:description" content="{{ $seoDescription }}">
    <meta property="og:url" content="{{ \App\Support\Localization::configuredAbsoluteUrl(\App\Support\Localization::contentSetCanonicalUrl() ?? url()->current()) }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $seoTitle }}">
    <meta name="twitter:description" content="{{ $seoDescription }}">
    @include('partials.seo-alternates')
    @include('partials.app-icons')

    @include('partials.analytics-head')
    @include('partials.adsense-head')

    @include('partials.theme-boot')

    @include('partials.game-play-record')
    @vite(['resources/js/odd-one-out.js'])

    @include('partials.game-background')

    <script nonce="{{ $cspNonce }}">
        window.__ODD_ONE_OUT__ = {
            locale: @json($locale, \App\Support\Json::SCRIPT),
            title: @json($contentSet->title, \App\Support\Json::SCRIPT),
            questionCount: @json($questionCount),
            questions: @json($questions, \App\Support\Json::SCRIPT),
            checkUrl: @json($checkUrl, \App\Support\Json::SCRIPT),
            i18n: {
                questionAlt: @json(__('odd_one_out.play.question_alt'), \App\Support\Json::SCRIPT),
                imageUnavailable: @json(__('uploads.image_unavailable'), \App\Support\Json::SCRIPT),
                correct: @json(__('odd_one_out.play.correct'), \App\Support\Json::SCRIPT),
                wrong: @json(__('odd_one_out.play.wrong'), \App\Support\Json::SCRIPT),
                empty: @json(__('odd_one_out.play.empty'), \App\Support\Json::SCRIPT),
                checkFailed: @json(__('odd_one_out.play.check_failed'), \App\Support\Json::SCRIPT),
            },
            homeUrl: @json(Localization::path('/', $locale), \App\Support\Json::SCRIPT),
            hubUrl: @json(route('games.odd-one-out.hub', ['locale' => $locale]), \App\Support\Json::SCRIPT),
            setUrl: @json(route('games.show', ['locale' => Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]), \App\Support\Json::SCRIPT),
        };
    </script>
</head>
<body>
    @include('partials.analytics-noscript')
    @include('partials.cookie-consent')

    <x-games.play-topbar :brand-href="route('games.odd-one-out.hub', ['locale' => $locale])" :heading="$contentSet->title">
        <x-slot:start>
            <x-games.play-topbar-pill icon="clock" :label="__('odd_one_out.play.time')">
                <strong id="timerValue">00:00</strong>
            </x-games.play-topbar-pill>
        </x-slot:start>
        <x-slot:end>
            <x-games.play-topbar-pill icon="question-circle" :label="__('odd_one_out.play.progress')">
                <strong id="currentRound">1</strong><span aria-hidden="true">/</span><span id="totalRounds">{{ max(1, $questionCount) }}</span>
            </x-games.play-topbar-pill>
            <x-games.play-topbar-pill icon="sparkles" :label="__('odd_one_out.play.score')">
                <strong id="scoreValueMini">0</strong>
            </x-games.play-topbar-pill>
        </x-slot:end>
    </x-games.play-topbar>

    <div class="check-status" id="checkStatus" role="status" aria-live="polite" hidden>
        <x-menu.icon name="warning" aria-hidden="true" />
        <span data-check-status-text></span>
    </div>

    <div class="sr-only" id="verdictStatus" role="status" aria-live="polite"></div>

    <template data-icon-template="x"><x-menu.icon name="x" aria-hidden="true" /></template>
    <template data-icon-template="check"><x-menu.icon name="check" aria-hidden="true" /></template>

    <div class="zoom-wrapper" id="stageWrapper">
        <main class="game-container" data-guest-gate-seal>
            <div class="game-wrapper" id="questionStage"></div>
        </main>
    </div>

    <div class="view-controls is-collapsed" id="viewCluster">
        <div class="view-group view-group--primary">
            <button class="view-home-btn" id="homeBtn" type="button" aria-label="{{ __('odd_one_out.play.home') }}" title="{{ __('odd_one_out.play.home') }}">
                <x-menu.icon name="home-solid" aria-hidden="true" />
            </button>
            <button class="view-settings-btn" id="viewSettingsBtn" type="button" aria-expanded="false" aria-controls="viewControls" aria-label="{{ __('odd_one_out.play.settings') }}" title="{{ __('odd_one_out.play.settings') }}">
                <x-menu.icon name="settings" aria-hidden="true" />
            </button>
        </div>

        <div class="view-controls-panel" id="viewControls" aria-hidden="true" hidden>
            <div class="view-group view-group--zoom">
                <button class="view-btn" id="zoomOutBtn" type="button" aria-label="{{ __('odd_one_out.play.zoom_out') }}">
                    <x-menu.icon name="minus" aria-hidden="true" />
                </button>
                <span class="view-label" id="zoomLabel">100%</span>
                <button class="view-btn" id="zoomInBtn" type="button" aria-label="{{ __('odd_one_out.play.zoom_in') }}">
                    <x-menu.icon name="plus" aria-hidden="true" />
                </button>
                <button class="view-btn" id="fullscreenBtn" type="button" aria-label="{{ __('odd_one_out.play.fullscreen') }}" data-fullscreen-state="enter">
                    <x-menu.icon name="fullscreen-enter" class="fullscreen-icon fullscreen-icon--enter" aria-hidden="true" />
                    <x-menu.icon name="fullscreen-exit" class="fullscreen-icon fullscreen-icon--exit" aria-hidden="true" />
                </button>
            </div>

            <div class="view-group view-group--background">
                @include('partials.game-background-picker', ['direction' => 'up'])
            </div>
        </div>
    </div>

    <div class="oo-result" id="resultLayer" hidden>
        <div class="oo-result__dim" aria-hidden="true"></div>
        <div class="oo-result__dialog" id="resultDialog" role="dialog" aria-modal="true" aria-labelledby="{{ $resultTitleId }}" tabindex="-1">
            <div class="oo-result__icon">
                <x-menu.icon name="trophy" aria-hidden="true" />
            </div>
            <h2 id="{{ $resultTitleId }}">{{ __('odd_one_out.play.result_title') }}</h2>
            <div class="oo-result__rows" data-result-rows>
                <div class="oo-stat">
                    <x-menu.icon name="sparkles" aria-hidden="true" />
                    <div class="oo-stat__info">
                        <span class="oo-stat__label">{{ __('odd_one_out.play.score') }}</span>
                        <span class="oo-stat__value" id="finalScore">0/{{ max(1, $questionCount) }}</span>
                    </div>
                </div>
                <div class="oo-stat">
                    <x-menu.icon name="clock" aria-hidden="true" />
                    <div class="oo-stat__info">
                        <span class="oo-stat__label">{{ __('odd_one_out.play.time') }}</span>
                        <span class="oo-stat__value" id="finalTime">00:00</span>
                    </div>
                </div>
            </div>
            <div class="oo-result__actions">
                <button class="oo-btn oo-btn--primary" id="replayBtn" type="button" data-initial-focus>
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    {{ __('odd_one_out.play.replay') }}
                </button>
                <a class="oo-btn oo-btn--secondary" id="hubLink" href="{{ route('games.odd-one-out.hub', ['locale' => $locale]) }}">
                    <x-menu.icon name="arrow-left" aria-hidden="true" />
                    {{ __('odd_one_out.play.to_hub') }}
                </a>
            </div>
        </div>
    </div>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
</body>
</html>
