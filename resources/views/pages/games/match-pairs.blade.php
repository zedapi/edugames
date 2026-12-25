@php
    use App\Support\Localization;

    $locale = app()->getLocale();
    $pairCount = count($cards);
    $seoTitle = __('games.match_pairs_title', ['title' => $contentSet->title]).' - EduGames.uz';
    $seoDescription = $seo['description'];
    $resultFacts = [
        'moves' => ['label' => __('game_shell.moves'), 'icon' => 'tap'],
        'time' => ['label' => __('game_shell.time'), 'icon' => 'clock'],
        'accuracy' => ['label' => __('game_shell.accuracy'), 'icon' => 'trending-up'],
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $locale) }}" dir="{{ in_array($locale, config('localization.rtl', []), true) ? 'rtl' : 'ltr' }}" class="match-pairs-loading">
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
    @vite(['resources/js/match-pairs.js'])
    @include('partials.home-cards-play', ['game' => 'match_pairs'])

    @include('partials.game-background')

    <script nonce="{{ $cspNonce }}">
        window.__MATCH_PAIRS__ = {
            locale: @json($locale, \App\Support\Json::SCRIPT),
            title: @json($contentSet->title, \App\Support\Json::SCRIPT),
            description: @json($contentSet->description, \App\Support\Json::SCRIPT),
            pairCount: @json($pairCount),
            pairs: @json($cards, \App\Support\Json::SCRIPT),
            cardBackIconUrl: @json(asset('images/logo/icon-w.svg'), \App\Support\Json::SCRIPT),
            homeUrl: @json(Localization::path('/', $locale), \App\Support\Json::SCRIPT),
            hubUrl: @json(route('games.match-pairs.hub', ['locale' => $locale]), \App\Support\Json::SCRIPT),
            setUrl: @json(route('games.show', ['locale' => Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]), \App\Support\Json::SCRIPT),
            i18n: @json(array_merge((array) trans('games.match_pairs.play'), ['image_unavailable' => __('uploads.image_unavailable')]), \App\Support\Json::SCRIPT),
        };
    </script>
</head>
<body>
    @include('partials.game-projection-note')
    @include('partials.analytics-noscript')
    @include('partials.cookie-consent')

    <div id="matchPairsApp" class="mp-app">
        <div id="mpStatus" class="mp-a11y-status" role="status" aria-live="polite" aria-atomic="true"></div>

        <x-games.play-topbar :brand-href="route('games.match-pairs.hub', ['locale' => $locale])" :heading="$contentSet->title">
            <x-slot:start>
                <x-games.play-topbar-pill icon="clock" :label="__('games.match_pairs.play.timer')">
                    <strong id="mpTimerValue">00:00</strong>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill icon="layout-grid" :label="__('games.match_pairs.play.matches')">
                    <strong id="mpMatchesValue">0 / {{ $pairCount }}</strong>
                </x-games.play-topbar-pill>
            </x-slot:start>
            <x-slot:end>
                <x-games.play-topbar-pill icon="trending-up" :label="__('games.match_pairs.play.accuracy')">
                    <strong id="mpAccuracyValue">100%</strong>
                </x-games.play-topbar-pill>
                <button type="button" id="mpPreviewBtn" class="game-play-topbar__action" aria-label="{{ __('games.match_pairs.play.preview') }}" title="{{ __('games.match_pairs.play.preview_title') }}">
                    <x-menu.icon name="eye" aria-hidden="true" />
                </button>
            </x-slot:end>
        </x-games.play-topbar>

        <main class="mp-shell" data-guest-gate-seal>
            <section class="mp-stage">
                <div class="mp-board-shell">
                    <div id="mpEmptyState" class="mp-empty-state" @if ($pairCount > 0) hidden @endif>
                        <div class="mp-empty-state__icon">
                            <x-menu.icon name="game" class="h-7 w-7" />
                        </div>
                        <h2>{{ __('games.match_pairs.play.empty_title') }}</h2>
                        <p>{{ __('games.match_pairs.play.empty_text') }}</p>
                        <div class="mp-empty-state__actions">
                            <a href="{{ route('games.show', ['locale' => Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]) }}" class="mp-inline-link">
                                <x-menu.icon name="article" class="h-4 w-4" />
                                <span>{{ __('games.match_pairs.play.return_to_set') }}</span>
                            </a>
                            <a href="{{ route('games.match-pairs.hub', ['locale' => $locale]) }}" class="mp-inline-link mp-inline-link--ghost">
                                <x-menu.icon name="chevron-left" class="h-4 w-4" />
                                <span>{{ __('games.match_pairs.play.return_to_hub') }}</span>
                            </a>
                        </div>
                    </div>

                    <div id="mpBoard" class="mp-board" role="group" aria-label="{{ __('games.match_pairs_hub_title') }}" @if ($pairCount === 0) hidden @endif></div>
                </div>
            </section>
        </main>

        <div class="view-controls view-controls--card is-collapsed" id="mpViewControls" role="group" aria-label="{{ __('games.match_pairs.play.view_settings') }}">
            <div class="view-group view-group--primary">
                <button type="button" id="mpHomeBtn" class="view-home-btn" aria-label="{{ __('games.match_pairs.play.home') }}" title="{{ __('games.match_pairs.play.home') }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                </button>

                <button
                    type="button"
                    id="mpViewSettingsBtn"
                    class="view-settings-btn"
                    aria-label="{{ __('games.match_pairs.play.view_settings') }}"
                    aria-expanded="false"
                    aria-controls="mpViewControlsPanel"
                >
                    <x-menu.icon name="settings" aria-hidden="true" />
                </button>
            </div>

            <x-game.settings-card id="mpViewControlsPanel">
                <x-game.settings-switch id="mpSoundBtn" tone="sound" icon="volume-high" icon-off="volume-off" :label="__('game_shell.sound')" checked />

                <x-game.settings-stepper tone="size" icon="magnifying-glass-plus" :label="__('game_shell.size')" value="100%" value-id="mpZoomLabel">
                    <x-slot:down id="mpZoomOutBtn" aria-label="{{ __('game_shell.zoom_out') }}" title="{{ __('game_shell.zoom_out') }}"></x-slot:down>
                    <x-slot:up id="mpZoomInBtn" aria-label="{{ __('game_shell.zoom_in') }}" title="{{ __('game_shell.zoom_in') }}"></x-slot:up>
                </x-game.settings-stepper>

                <x-game.settings-switch id="mpFullscreenBtn" tone="screen" icon="fullscreen-enter" :label="__('game_shell.fullscreen')" />

                <x-game.settings-action id="mpRestartBtn" tone="restart" icon="refresh" :label="__('game_shell.restart')" />

                <x-game.settings-ground />
            </x-game.settings-card>
        </div>

        <x-game.result-window id="mpWinModal" :eyebrow="__('game_shell.result_over')" :score="__('game_shell.score')" :facts="$resultFacts" :close-label="__('games.match_pairs.play.close')" copy>
            <x-slot:actions>
                <button class="game-result__action game-result__action--main" id="mpReplayBtn" type="button" data-result-main>
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span>{{ __('game_shell.play_again') }}</span>
                </button>
                <a class="game-result__action" href="{{ route('games.show', ['locale' => Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]) }}">
                    <x-menu.icon name="article" aria-hidden="true" />
                    <span>{{ __('game_shell.to_set') }}</span>
                </a>
            </x-slot:actions>
        </x-game.result-window>
    </div>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
</body>
</html>
