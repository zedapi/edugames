@php
    use App\Services\Games\GameContentService;
    use App\Support\Localization;

    $locale = app()->getLocale();
    $pairCount = count($cards);
    $seoTitle = __('games.match_pairs_title', ['title' => $contentSet->title]).' - EduGames.uz';
    $seoDescription = $seo['description'];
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
    @include('partials.mathjax-head')

    @include('partials.theme-boot')

    @include('partials.game-play-record')
    @vite(['resources/js/match-pairs.js'])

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

        <div class="view-controls is-collapsed" id="mpViewControls" role="group" aria-label="{{ __('games.match_pairs.play.view_settings') }}">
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

            <div class="view-controls-panel" id="mpViewControlsPanel" aria-hidden="true" hidden>
                <button type="button" id="mpSoundBtn" class="view-btn" aria-pressed="true" data-sound-state="on" aria-label="{{ __('games.match_pairs.play.sound') }}" title="{{ __('games.match_pairs.play.sound_on') }}">
                    <x-menu.icon name="volume-high" class="sound-icon sound-icon--on" aria-hidden="true" />
                    <x-menu.icon name="volume-off" class="sound-icon sound-icon--off" aria-hidden="true" />
                </button>

                <button type="button" id="mpRestartBtn" class="view-btn" aria-label="{{ __('games.match_pairs.play.restart') }}" title="{{ __('games.match_pairs.play.restart') }}">
                    <x-menu.icon name="refresh" aria-hidden="true" />
                </button>

                <span class="view-divider" aria-hidden="true"></span>

                <div class="view-group view-group--zoom" role="group" aria-label="{{ __('games.match_pairs.play.zoom') }}">
                    <button type="button" id="mpZoomOutBtn" class="view-btn" aria-label="{{ __('games.match_pairs.play.zoom_out') }}">
                        <x-menu.icon name="minus" aria-hidden="true" />
                    </button>
                    <span class="view-label" id="mpZoomLabel">100%</span>
                    <button type="button" id="mpZoomInBtn" class="view-btn" aria-label="{{ __('games.match_pairs.play.zoom_in') }}">
                        <x-menu.icon name="plus" aria-hidden="true" />
                    </button>
                    <button type="button" id="mpFullscreenBtn" class="view-btn" aria-label="{{ __('games.match_pairs.play.fullscreen') }}">
                        <x-menu.icon name="fullscreen-enter" class="fullscreen-icon fullscreen-icon--enter" aria-hidden="true" />
                        <x-menu.icon name="fullscreen-exit" class="fullscreen-icon fullscreen-icon--exit" aria-hidden="true" />
                    </button>
                </div>

                <div class="view-group view-group--background" role="group" aria-label="{{ __('game_background.title') }}">
                    @include('partials.game-background-picker', ['tailwind' => true, 'direction' => 'up'])
                </div>
            </div>
        </div>

        <div id="mpWinModal" class="mp-modal" hidden>
            <div class="mp-modal__backdrop" aria-hidden="true"></div>
            <div id="mpConfetti" class="mp-confetti" aria-hidden="true"></div>
            <div class="mp-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="mpWinTitle" tabindex="-1">
                <button type="button" id="mpCloseModalBtn" class="mp-modal__close" aria-label="{{ __('games.match_pairs.play.close') }}">
                    <x-menu.icon name="x" class="h-5 w-5" />
                </button>

                <div class="mp-modal__icon">
                    <x-menu.icon name="shield-check" class="h-7 w-7" />
                </div>
                <h2 id="mpWinTitle">{{ __('games.match_pairs.play.win_title') }}</h2>
                <p id="mpWinText">{{ __('games.match_pairs.play.win_text') }}</p>

                <div class="mp-modal__stats">
                    <article class="mp-modal__stat">
                        <span>{{ __('games.match_pairs.play.score') }}</span>
                        <strong id="mpFinalScore">0</strong>
                    </article>
                    <article class="mp-modal__stat">
                        <span>{{ __('games.match_pairs.play.moves') }}</span>
                        <strong id="mpFinalMoves">0</strong>
                    </article>
                    <article class="mp-modal__stat">
                        <span>{{ __('games.match_pairs.play.timer') }}</span>
                        <strong id="mpFinalTime">00:00</strong>
                    </article>
                    <article class="mp-modal__stat">
                        <span>{{ __('games.match_pairs.play.accuracy') }}</span>
                        <strong id="mpFinalAccuracy">0%</strong>
                    </article>
                </div>

                <div class="mp-modal__actions">
                    <button type="button" id="mpReplayBtn" class="mp-modal__primary">
                        <x-menu.icon name="refresh" class="h-4 w-4" />
                        <span>{{ __('games.match_pairs.play.restart') }}</span>
                    </button>
                    <a href="{{ route('games.show', ['locale' => Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]) }}" class="mp-modal__secondary">
                        <x-menu.icon name="article" class="h-4 w-4" />
                        <span>{{ __('games.match_pairs.play.return_to_set') }}</span>
                    </a>
                </div>
            </div>
        </div>
    </div>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
</body>
</html>
