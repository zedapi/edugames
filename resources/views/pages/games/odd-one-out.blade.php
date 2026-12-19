@php
    use App\Services\Games\GameContentService;
    use App\Support\Localization;
    use Illuminate\Support\Str;

    $locale = app()->getLocale();
    $questionCount = count($questions);
    $seoTitle = $title.' - EduGames.uz';
    $seoDescription = $seo['description'];
    $suffix = Str::lower(Str::random(8));
    $resultTitleId = 'oddOneOutResultTitle-'.$suffix;
    $reviewTitleId = 'oddOneOutReviewTitle-'.$suffix;
    $boardTitleId = 'oddOneOutBoardTitle-'.$suffix;
    $nameInputId = 'oddOneOutName-'.$suffix;
    $signedInName = auth()->user() ? (string) (auth()->user()->username ?: __('games.free_games.common.leaderboard_anonymous')) : null;
    $hubPath = route('games.odd-one-out.hub', ['locale' => $locale]);
    $notRankedSentence = str_replace(
        ':link',
        '<a class="oo-link" href="'.e($hubPath).'">'.e(__('odd_one_out.play.not_ranked_link')).'</a>',
        e(__('odd_one_out.play.not_ranked')),
    );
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

    <style nonce="{{ $cspNonce }}">
        :root {
            --oo-scene-day: url('{{ asset('images/games/odd-one-out/scene-day.webp') }}');
            --oo-scene-night: url('{{ asset('images/games/odd-one-out/scene-night.webp') }}');
        }

        @media (max-width: 767.98px) {
            :root {
                --oo-scene-day: url('{{ asset('images/games/odd-one-out/scene-day-sm.webp') }}');
                --oo-scene-night: url('{{ asset('images/games/odd-one-out/scene-night-sm.webp') }}');
            }
        }
    </style>

    <script nonce="{{ $cspNonce }}">
        window.__ODD_ONE_OUT__ = {
            locale: @json($locale, \App\Support\Json::SCRIPT),
            title: @json($contentSet->title, \App\Support\Json::SCRIPT),
            questionCount: @json($questionCount),
            questions: @json($questions, \App\Support\Json::SCRIPT),
            checkUrl: @json($checkUrl, \App\Support\Json::SCRIPT),
            resultUrl: @json($resultUrl, \App\Support\Json::SCRIPT),
            rankable: @json($rankable),
            signedIn: @json($signedInName !== null),
            soundBase: @json(asset('assets/odd-one-out/sound'), \App\Support\Json::SCRIPT),
            i18n: {
                soundOn: @json(__('odd_one_out.play.sound_on'), \App\Support\Json::SCRIPT),
                soundOff: @json(__('odd_one_out.play.sound_off'), \App\Support\Json::SCRIPT),
                questionAlt: @json(__('odd_one_out.play.question_alt'), \App\Support\Json::SCRIPT),
                optionPosition: @json(__('odd_one_out.play.option_position'), \App\Support\Json::SCRIPT),
                imageUnavailable: @json(__('uploads.image_unavailable'), \App\Support\Json::SCRIPT),
                correct: @json(__('odd_one_out.play.correct'), \App\Support\Json::SCRIPT),
                wrong: @json(__('odd_one_out.play.wrong'), \App\Support\Json::SCRIPT),
                empty: @json(__('odd_one_out.play.empty'), \App\Support\Json::SCRIPT),
                checkFailed: @json(__('odd_one_out.play.check_failed'), \App\Support\Json::SCRIPT),
                reviewPicked: @json(__('odd_one_out.play.review_picked'), \App\Support\Json::SCRIPT),
                reviewOdd: @json(__('odd_one_out.play.review_odd'), \App\Support\Json::SCRIPT),
                nameRequired: @json(__('odd_one_out.play.name_required'), \App\Support\Json::SCRIPT),
                saveFailed: @json(__('odd_one_out.play.save_failed'), \App\Support\Json::SCRIPT),
                nameRefused: @json(__('odd_one_out.play.name_refused'), \App\Support\Json::SCRIPT),
                saveWait: @json(__('odd_one_out.play.save_wait'), \App\Support\Json::SCRIPT),
                alreadySaved: @json(__('odd_one_out.play.already_saved'), \App\Support\Json::SCRIPT),
                saved: @json(__('odd_one_out.play.saved'), \App\Support\Json::SCRIPT),
                keptBest: @json(__('odd_one_out.play.kept_best'), \App\Support\Json::SCRIPT),
                bestLine: @json(__('odd_one_out.play.best_line'), \App\Support\Json::SCRIPT),
                reasonNoCorrect: @json(__('odd_one_out.play.reason_no_correct'), \App\Support\Json::SCRIPT),
                reasonTooFast: @json(__('odd_one_out.play.reason_too_fast'), \App\Support\Json::SCRIPT),
                reasonNotRanked: @json(__('odd_one_out.play.reason_not_ranked'), \App\Support\Json::SCRIPT),
                rank: @json(__('games.free_games.rankings.rank'), \App\Support\Json::SCRIPT),
                player: @json(__('games.free_games.rankings.player'), \App\Support\Json::SCRIPT),
                you: @json(__('games.free_games.rankings.you'), \App\Support\Json::SCRIPT),
                scoreLabel: @json(__('games.free_games.common.score'), \App\Support\Json::SCRIPT),
                timeLabel: @json(__('games.free_games.common.time'), \App\Support\Json::SCRIPT),
                anonymous: @json(__('games.free_games.common.leaderboard_anonymous'), \App\Support\Json::SCRIPT),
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
    <template data-icon-template="question"><x-menu.icon name="question-circle" aria-hidden="true" /></template>

    <div class="zoom-wrapper" id="stageWrapper">
        <main class="game-container" data-guest-gate-seal>
            <div class="game-wrapper" id="questionStage"></div>
        </main>
    </div>

    <div class="view-controls is-collapsed" id="viewCluster">
        <div class="view-group view-group--primary">
            <button class="view-home-btn" id="homeBtn" type="button" aria-label="{{ __('odd_one_out.play.home') }}" title="{{ __('odd_one_out.play.home') }}">
                <x-menu.icon name="home-solid" aria-hidden="true" />
                <span class="view-btn__label" aria-hidden="true">{{ __('odd_one_out.play.home') }}</span>
            </button>
            <button class="view-settings-btn" id="viewSettingsBtn" type="button" aria-expanded="false" aria-controls="viewControls" aria-label="{{ __('odd_one_out.play.settings') }}" title="{{ __('odd_one_out.play.settings') }}">
                <x-menu.icon name="settings" aria-hidden="true" />
                <span class="view-btn__label" aria-hidden="true">{{ __('odd_one_out.play.settings') }}</span>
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
                <button class="view-btn" id="soundBtn" type="button" data-sound-state="on" aria-pressed="true" aria-label="{{ __('odd_one_out.play.sound_on') }}" title="{{ __('odd_one_out.play.sound_on') }}">
                    <x-menu.icon name="volume-high" class="sound-icon sound-icon--on" aria-hidden="true" />
                    <x-menu.icon name="volume-off" class="sound-icon sound-icon--off" aria-hidden="true" />
                </button>
            </div>
        </div>
    </div>

    <div class="oo-result" id="resultLayer" hidden>
        <div class="oo-result__dim" aria-hidden="true"></div>
        <div class="oo-result__dialog" id="resultDialog" role="dialog" aria-modal="true" aria-labelledby="{{ $resultTitleId }}" tabindex="-1">
            <div class="oo-result__icon">
                <x-menu.icon name="trophy" aria-hidden="true" />
            </div>
            <h2 id="{{ $resultTitleId }}" tabindex="-1" data-initial-focus>{{ __('odd_one_out.play.result_title') }}</h2>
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
            <section class="oo-section" aria-labelledby="{{ $reviewTitleId }}">
                <h3 class="oo-section__title" id="{{ $reviewTitleId }}">
                    <x-menu.icon name="list" aria-hidden="true" />
                    {{ __('odd_one_out.play.review_title') }}
                </h3>
                <ol class="oo-review" data-review-list hidden></ol>
                <p class="oo-note oo-note--ok" data-review-empty hidden>
                    <x-menu.icon name="check" aria-hidden="true" />
                    <span>{{ __('odd_one_out.play.review_none') }}</span>
                </p>
            </section>
            @if ($rankable)
                <section class="oo-section" data-rank aria-labelledby="{{ $boardTitleId }}">
                    <h3 class="oo-section__title" id="{{ $boardTitleId }}">
                        <x-menu.icon name="bar-chart" aria-hidden="true" />
                        {{ __('odd_one_out.play.board_title') }}
                    </h3>
                    <p class="oo-note">{{ __('odd_one_out.play.board_hint') }}</p>
                    <form class="oo-form" data-rank-form novalidate>
                        <label class="oo-form__label" for="{{ $nameInputId }}">{{ __('odd_one_out.play.name_label') }}</label>
                        <div class="oo-form__row">
                            <input class="oo-input" id="{{ $nameInputId }}" name="username" type="text" maxlength="64" autocomplete="nickname" value="{{ $signedInName }}" placeholder="{{ __('odd_one_out.play.name_placeholder') }}" @readonly($signedInName !== null)>
                            <button class="oo-btn oo-btn--primary" type="submit" data-rank-submit>
                                <x-menu.icon name="check" aria-hidden="true" />
                                {{ __('odd_one_out.play.save') }}
                            </button>
                        </div>
                    </form>
                    <p class="oo-note" role="status" aria-live="polite" tabindex="-1" data-rank-status></p>
                    <div class="oo-board" data-rank-board hidden></div>
                    <p class="oo-note oo-note--best" data-rank-best hidden>
                        <x-menu.icon name="trophy" aria-hidden="true" />
                        <span></span>
                    </p>
                </section>
            @else
                <p class="oo-note oo-note--info" data-unranked>
                    <x-menu.icon name="info" aria-hidden="true" />
                    <span>{!! $notRankedSentence !!}</span>
                </p>
            @endif
            <div class="oo-result__actions">
                <button class="oo-btn oo-btn--primary" id="replayBtn" type="button">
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
