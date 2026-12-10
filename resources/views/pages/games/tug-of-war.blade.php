@php
    use App\Services\Games\GameContentService;

    $ownsSet = auth()->check() && (int) $contentSet->owner_id === (int) auth()->id();
    $setIsUnpublished = $ownsSet && $contentSet->visibility !== GameContentService::VISIBILITY_PUBLIC;
    $setBelowPublicMinimum = (int) $contentSet->items_count < GameContentService::PUBLIC_MIN_ITEMS;
    $seoTitle = __('games.tug_of_war_title', ['title' => $contentSet->title]).' - EduGames.uz';
    $seoDescription = $seo['description'];
    $socialLinks = config('edugames.social_links', []);
    $telegramUrl = trim((string) data_get($socialLinks, 'telegram.href', 'https://t.me/edugamesuz'));
    $instagramUrl = trim((string) data_get($socialLinks, 'instagram.href', ''));
    $flags = [
        'uz' => 'uz',
        'ru' => 'ru',
        'en' => 'gb',
        'de' => 'de',
        'es' => 'es',
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="light">
    <title id="pageTitle">{{ $seoTitle }}</title>
    <meta name="description" content="{{ $seoDescription }}">
    <meta name="robots" content="{{ $contentSet->visibility === \App\Services\Games\GameContentService::VISIBILITY_PUBLIC ? 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1' : 'noindex, nofollow' }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $seoTitle }}">
    <meta property="og:description" content="{{ $seoDescription }}">
    <meta property="og:url" content="{{ \App\Support\Localization::configuredAbsoluteUrl(\App\Support\Localization::contentSetCanonicalUrl() ?? url()->current()) }}">
    <meta property="twitter:card" content="summary_large_image">
    <meta property="twitter:title" content="{{ $seoTitle }}">
    <meta property="twitter:description" content="{{ $seoDescription }}">
    @include('partials.seo-alternates')
    @include('partials.app-icons')
    @include('partials.mathjax-head')
    @include('partials.analytics-head')
    @include('partials.adsense-head')

    @include('partials.theme-boot', ['forceTheme' => 'light'])

    @vite('resources/js/tug-of-war.js')

    @include('partials.game-background')

    <script nonce="{{ $cspNonce }}">
        window.__EDUGAMES_SECURITY__ = {
            enabled: @json((bool) config('edugames.security.frontend_enabled', false)),
            threshold: 160,
        };
        window.__GAME_CONFIG__ = {
            questionsUrl: @json($questionsUrl, \App\Support\Json::SCRIPT),
            homeUrl: @json(\App\Support\Localization::path('/'), \App\Support\Json::SCRIPT),
            playToken: @json($gameConfig['playToken'] ?? null, \App\Support\Json::SCRIPT),
            playTokenUrl: @json($gameConfig['playTokenUrl'] ?? null, \App\Support\Json::SCRIPT),
            startRoundUrl: @json($gameConfig['startRoundUrl'] ?? null, \App\Support\Json::SCRIPT),
            submitResultUrl: @json($gameConfig['submitResultUrl'] ?? null, \App\Support\Json::SCRIPT),
            roundTtlSeconds: @json($gameConfig['roundTtlSeconds'] ?? null, \App\Support\Json::SCRIPT),
            resultViewer: @json($gameConfig['resultViewer'] ?? null, \App\Support\Json::SCRIPT),
            previousResultViewers: @json($gameConfig['previousResultViewers'] ?? [], \App\Support\Json::SCRIPT),
            securityEnabled: @json((bool) config('edugames.security.frontend_enabled', false)),
            mode: @json($gameConfig['mode'] ?? 'quiz', \App\Support\Json::SCRIPT),
            demoSlug: @json($gameConfig['demoSlug'] ?? null, \App\Support\Json::SCRIPT),
            feedbackSounds: {
                correct: @json(\App\Support\MediaAsset::url('tug-of-war/true.mp3'), \App\Support\Json::SCRIPT),
                wrong: @json(\App\Support\MediaAsset::url('tug-of-war/false.mp3'), \App\Support\Json::SCRIPT),
            },
        };
        window.__TUG_AUDIO_PANEL__ = @json($audioConfig, \App\Support\Json::SCRIPT);
        window.__TUG_I18N__ = @json($tugI18n, \App\Support\Json::SCRIPT);
@isset($demoAboutI18n)
        window.__TUG_DEMO_I18N__ = @json($demoAboutI18n, \App\Support\Json::SCRIPT);
@endisset
    </script>
</head>
<body data-game-mode="{{ $gameConfig['mode'] ?? 'quiz' }}">
    @include('partials.game-projection-note')
    {{-- The audio panel builds its markup in JS; these give it the canonical
         icons instead of a second icon set loaded just for that panel. --}}
    <div hidden>
        @foreach (['music', 'x', 'check', 'volume-high', 'play', 'pause'] as $iconName)
            <template data-icon-template="{{ $iconName }}"><x-menu.icon :name="$iconName" aria-hidden="true" /></template>
        @endforeach
    </div>

    @include('partials.analytics-noscript')
    @include('partials.cookie-consent')

    <audio id="backgroundMusic" src="{{ \App\Support\MediaAsset::url('tug-of-war/audio.mp3') }}" loop preload="none"></audio>

    <div id="startScreen" class="modal-overlay" aria-hidden="false">
        <div class="modal-content start-modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle" tabindex="-1">
            <header class="setup-header">
                <span class="setup-header__icon" aria-hidden="true"><x-menu.icon name="settings" /></span>
                <div class="setup-header__text">
                    <h2 id="modalTitle">{{ __('tug_of_war.modalTitle') }}</h2>
                    <p id="setupHeaderSubtitle">{{ __('tug_of_war.setupStepsAria') }}</p>
                </div>
            </header>

            <div class="setup-stepper" id="setupStepper" role="group" aria-label="{{ __('tug_of_war.setupStepsAria') }}">
                <div class="stepper-item active" data-step="0">
                    <div class="stepper-dot">
                        <span class="stepper-number">1</span>
                        <span class="stepper-icon" aria-hidden="true"><x-menu.icon name="clock" /></span>
                        <span class="stepper-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                    </div>
                    <div class="stepper-label" id="stepPrimary">{{ __('tug_of_war.stepTime') }}</div>
                </div>
                <div class="stepper-line" data-step="1" aria-hidden="true"></div>
                <div class="stepper-item" data-step="1">
                    <div class="stepper-dot">
                        <span class="stepper-number">2</span>
                        <span class="stepper-icon" aria-hidden="true"><x-menu.icon :name="($gameConfig['mode'] ?? 'quiz') === 'math' ? 'calculator' : 'users'" /></span>
                        <span class="stepper-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                    </div>
                    <div class="stepper-label" id="stepSecondary">
                        {{ ($gameConfig['mode'] ?? 'quiz') === 'math' ? __('tug_of_war.stepOperations') : __('tug_of_war.stepTeams') }}
                    </div>
                </div>
                <div class="stepper-line" data-step="2" aria-hidden="true"></div>
                <div class="stepper-item" data-step="2">
                    <div class="stepper-dot">
                        <span class="stepper-number">3</span>
                        <span class="stepper-icon" aria-hidden="true"><x-menu.icon name="hashtag" /></span>
                        <span class="stepper-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                    </div>
                    <div class="stepper-label" id="stepTertiary">{{ __('tug_of_war.stepDigits') }}</div>
                </div>
                <div class="stepper-line" data-step="3" aria-hidden="true"></div>
                <div class="stepper-item" data-step="3">
                    <div class="stepper-dot">
                        <span class="stepper-number">4</span>
                        <span class="stepper-icon" aria-hidden="true"><x-menu.icon name="users" /></span>
                        <span class="stepper-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                    </div>
                    <div class="stepper-label" id="stepTeams">{{ __('tug_of_war.stepTeams') }}</div>
                </div>
            </div>

            <div class="setup-steps" id="setupSteps">
                <section class="setup-step active" data-step="0">
                    <div class="setup-mode-panel" data-mode="all">
                        <div class="setup-section-title"><x-menu.icon name="clock" aria-hidden="true" /><h3 id="timeSelectLabel">{{ __('tug_of_war.timeSelectLabel') }}</h3></div>

                        <div class="difficulty-buttons" role="group" aria-labelledby="timeSelectLabel">
                            <button type="button" class="difficulty-btn time-btn active" data-time="60">
                                <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                                <x-menu.icon name="clock" aria-hidden="true" />
                                <span id="time1Text">{{ __('tug_of_war.time1Text') }}</span>
                            </button>
                            <button type="button" class="difficulty-btn time-btn" data-time="180">
                                <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                                <x-menu.icon name="clock" aria-hidden="true" />
                                <span id="time3Text">{{ __('tug_of_war.time3Text') }}</span>
                            </button>
                            <button type="button" class="difficulty-btn time-btn" data-time="300">
                                <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                                <x-menu.icon name="clock" aria-hidden="true" />
                                <span id="time5Text">{{ __('tug_of_war.time5Text') }}</span>
                            </button>
                            <button type="button" class="difficulty-btn time-btn" data-time="600">
                                <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                                <x-menu.icon name="clock" aria-hidden="true" />
                                <span id="time10Text">{{ __('tug_of_war.time10Text') }}</span>
                            </button>
                            <button type="button" class="difficulty-btn time-btn difficulty-btn--infinite" data-time="0">
                                <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                                <x-menu.icon name="infinity" aria-hidden="true" />
                                <span id="timeInfiniteText">{{ __('tug_of_war.timeInfiniteText') }}</span>
                            </button>
                        </div>
                    </div>
                </section>

                <section class="setup-step" data-step="1">
                    <div class="setup-mode-panel" data-mode="quiz">
                        <div class="team-setup">
                            <div class="team-box team-left">
                                <div class="team-box__top">
                                    <div class="team-icon"><x-menu.icon name="users" aria-hidden="true" /></div>
                                    <span class="team-color-dot" aria-hidden="true"></span>
                                </div>
                                <h3 id="team1Label">{{ __('tug_of_war.team1Label') }}</h3>
                                <input type="text" id="teamLeftName" placeholder="{{ __('tug_of_war.teamPlaceholder') }}" maxlength="20" minlength="3" autocomplete="off" aria-labelledby="team1Label">
                            </div>

                            <div class="vs-divider"><span>VS</span></div>

                            <div class="team-box team-right">
                                <div class="team-box__top">
                                    <div class="team-icon"><x-menu.icon name="users" aria-hidden="true" /></div>
                                    <span class="team-color-dot" aria-hidden="true"></span>
                                </div>
                                <h3 id="team2Label">{{ __('tug_of_war.team2Label') }}</h3>
                                <input type="text" id="teamRightName" placeholder="{{ __('tug_of_war.teamPlaceholder') }}" maxlength="20" minlength="3" autocomplete="off" aria-labelledby="team2Label">
                            </div>
                        </div>
                    </div>

                    <div class="setup-mode-panel" data-mode="math" hidden>
                        <div class="setup-section-title"><x-menu.icon name="calculator" aria-hidden="true" /><h3 id="operationLabel">{{ __('tug_of_war.operationLabel') }}</h3></div>
                        <p class="setup-hint" id="operationHint">{{ __('tug_of_war.operationHint') }}</p>

                        <div class="operation-buttons" role="group" aria-labelledby="operationLabel">
                            <button type="button" class="operation-btn active" data-op="+">
                                <span class="op-symbol" aria-hidden="true"><x-menu.icon name="plus" /></span>
                                <span class="op-text" id="opAddText">{{ __('tug_of_war.opAddText') }}</span>
                                <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                            </button>
                            <button type="button" class="operation-btn" data-op="-">
                                <span class="op-symbol" aria-hidden="true"><x-menu.icon name="minus" /></span>
                                <span class="op-text" id="opSubText">{{ __('tug_of_war.opSubText') }}</span>
                                <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                            </button>
                            <button type="button" class="operation-btn" data-op="*">
                                <span class="op-symbol" aria-hidden="true"><x-menu.icon name="x" /></span>
                                <span class="op-text" id="opMulText">{{ __('tug_of_war.opMulText') }}</span>
                                <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                            </button>
                            <button type="button" class="operation-btn" data-op="/">
                                <span class="op-symbol" aria-hidden="true"><x-menu.icon name="math-divide" /></span>
                                <span class="op-text" id="opDivText">{{ __('tug_of_war.opDivText') }}</span>
                                <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                            </button>
                            <button type="button" class="operation-btn operation-btn--compare" data-op="compare">
                                <span class="op-symbol" aria-hidden="true"><x-menu.icon name="math-compare" /></span>
                                <span class="op-text" id="opCompareText">{{ __('tug_of_war.opCompareText') }}</span>
                                <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                            </button>
                        </div>
                    </div>
                </section>

                <section class="setup-step" data-step="2">
                    <div class="setup-mode-panel" data-mode="math" hidden>
                        <div class="difficulty-selector">
                            <div class="setup-section-title"><x-menu.icon name="hashtag" aria-hidden="true" /><h3 id="digitSelectLabel">{{ __('tug_of_war.digitSelectLabel') }}</h3></div>
                            <p class="setup-hint" id="digitSelectHint">{{ __('tug_of_war.digitSelectHint') }}</p>

                            <div class="difficulty-buttons difficulty-buttons--digits">
                                <button type="button" class="difficulty-btn digit-btn active" data-digit="1">
                                    <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                                    <x-menu.icon name="hashtag" aria-hidden="true" />
                                    <span class="digit-range" id="digit1Range">{{ __('tug_of_war.digit1Range') }}</span>
                                    <span class="digit-label" id="digit1Text">{{ __('tug_of_war.digit1Text') }}</span>
                                </button>
                                <button type="button" class="difficulty-btn digit-btn" data-digit="2">
                                    <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                                    <x-menu.icon name="hashtag" aria-hidden="true" />
                                    <span class="digit-range" id="digit2Range">{{ __('tug_of_war.digit2Range') }}</span>
                                    <span class="digit-label" id="digit2Text">{{ __('tug_of_war.digit2Text') }}</span>
                                </button>
                                <button type="button" class="difficulty-btn digit-btn" data-digit="3">
                                    <span class="setup-card-check" aria-hidden="true"><x-menu.icon name="check" /></span>
                                    <x-menu.icon name="hashtag" aria-hidden="true" />
                                    <span class="digit-range" id="digit3Range">{{ __('tug_of_war.digit3Range') }}</span>
                                    <span class="digit-label" id="digit3Text">{{ __('tug_of_war.digit3Text') }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </section>

                <section class="setup-step" data-step="3">
                    <div class="setup-mode-panel" data-mode="math" hidden>
                        <div class="team-setup">
                            <div class="team-box team-left">
                                <div class="team-box__top">
                                    <div class="team-icon"><x-menu.icon name="users" aria-hidden="true" /></div>
                                    <span class="team-color-dot" aria-hidden="true"></span>
                                </div>
                                <h3 id="team1LabelMath">{{ __('tug_of_war.team1Label') }}</h3>
                                <input type="text" id="teamLeftNameMath" placeholder="{{ __('tug_of_war.teamPlaceholder') }}" maxlength="20" minlength="3" autocomplete="off" aria-labelledby="team1LabelMath">
                            </div>

                            <div class="vs-divider"><span>VS</span></div>

                            <div class="team-box team-right">
                                <div class="team-box__top">
                                    <div class="team-icon"><x-menu.icon name="users" aria-hidden="true" /></div>
                                    <span class="team-color-dot" aria-hidden="true"></span>
                                </div>
                                <h3 id="team2LabelMath">{{ __('tug_of_war.team2Label') }}</h3>
                                <input type="text" id="teamRightNameMath" placeholder="{{ __('tug_of_war.teamPlaceholder') }}" maxlength="20" minlength="3" autocomplete="off" aria-labelledby="team2LabelMath">
                            </div>
                        </div>
                    </div>
                </section>
            </div>

            <p class="setup-status-hint" id="setupStatusHint" hidden aria-live="polite"></p>

            <div class="setup-nav">
                <button type="button" id="setupBackBtn" class="secondary-btn" disabled>
                    <x-menu.icon name="chevron-left" aria-hidden="true" />
                    <span id="backBtnText">{{ __('tug_of_war.backBtnText') }}</span>
                </button>

                <button type="button" id="setupNextBtn" class="primary-btn nav-btn">
                    <span id="nextBtnText">{{ __('tug_of_war.nextBtnText') }}</span>
                    <x-menu.icon name="arrow-right" aria-hidden="true" />
                </button>

                <button id="startGameBtn" class="primary-btn nav-btn" type="button" style="display:none;" data-guest-gate-play>
                    <x-menu.icon name="play-circle" aria-hidden="true" />
                    <span id="startBtnText">{{ __('tug_of_war.startBtnText') }}</span>
                </button>
            </div>

            @if (! empty($demoAbout))
                <details class="demo-about">
                    <summary class="demo-about__summary">
                        <span class="demo-about__summary-icon" aria-hidden="true"><x-menu.icon name="info" /></span>
                        <span id="demoAboutTitle" class="demo-about__title">{{ __('games.demo_about.title', ['subject' => $demoAbout['title']]) }}</span>
                        <span class="demo-about__chevron" aria-hidden="true"><x-menu.icon name="chevron-down" /></span>
                    </summary>
                    <div class="demo-about__body">
                        <p id="demoAboutLead" class="demo-about__lead">{{ $demoAbout['description'] }}</p>

                        @if ($demoAbout['questions'] !== [])
                            <p id="demoAboutMeta" class="demo-about__meta">{{ __('games.demo_about.meta', ['count' => count($demoAbout['questions']), 'language' => $demoAbout['language']]) }}</p>
                            <details class="demo-about__samples">
                                <summary id="demoAboutSamples" class="demo-about__subtitle">{{ __('games.demo_about.samples') }}</summary>
                                <ol class="demo-about__list">
                                    @foreach ($demoAbout['questions'] as $demoQuestion)
                                        <li class="demo-about__item">
                                            <span class="demo-about__question">{{ $demoQuestion['question'] }}</span>
                                            <span class="demo-about__options">{{ implode(' · ', $demoQuestion['options']) }}</span>
                                        </li>
                                    @endforeach
                                </ol>
                            </details>
                        @endif
                    </div>
                </details>
            @endif
        </div>
    </div>

    <div id="countdown" class="countdown-overlay"></div>

    <x-games.play-topbar :brand-href="\App\Support\Localization::path('/games')" :heading="$contentSet->title">
        <x-slot:start>
            <div class="topbar-team topbar-team--left">
                <h2 class="topbar-team__name" id="leftTeamHeader">{{ __('tug_of_war.leftTeamDefault') }}</h2>
                <span class="score-result" id="leftResultChip" role="img" aria-label="{{ __('tug_of_war.winnerStatus') }}" title="{{ __('tug_of_war.winnerStatus') }}" hidden>
                    <x-menu.icon name="trophy" aria-hidden="true" />
                    <span id="leftResultText"></span>
                </span>
                <span class="score-badge" id="leftScore">0</span>
            </div>
        </x-slot:start>
        <x-slot:end>
            <div class="topbar-team topbar-team--right">
                <span class="score-badge" id="rightScore">0</span>
                <span class="score-result" id="rightResultChip" role="img" aria-label="{{ __('tug_of_war.winnerStatus') }}" title="{{ __('tug_of_war.winnerStatus') }}" hidden>
                    <x-menu.icon name="trophy" aria-hidden="true" />
                    <span id="rightResultText"></span>
                </span>
                <h2 class="topbar-team__name" id="rightTeamHeader">{{ __('tug_of_war.rightTeamDefault') }}</h2>
            </div>
        </x-slot:end>
    </x-games.play-topbar>

    <main class="game-shell">
        <div class="game-stage" id="gameStage">
            <div class="game-board" id="gameBoard" data-guest-gate-seal>
                <div class="calculator-panel panel-left">
                    <div class="problem-display" id="leftProblem">
                        <span id="leftProblemText">Savol...</span>
                        <img id="leftProblemImage" class="problem-image" src="" alt="" style="display:none;" loading="lazy">
                        <p id="leftProblemImageUnavailable" class="problem-image-unavailable" role="status" hidden>{{ __('uploads.image_unavailable') }}</p>
                    </div>
                    <div class="quiz-keypad" id="leftQuizKeypad" role="group" aria-label="Answer options"></div>
                    <div class="math-answer-display is-empty" id="leftMathAnswerDisplay" hidden></div>
                    <div class="math-keypad" id="leftMathKeypad" hidden role="group" aria-label="Math keypad">
                        <button class="key-btn" data-side="left" data-value="1" type="button">1</button>
                        <button class="key-btn" data-side="left" data-value="2" type="button">2</button>
                        <button class="key-btn" data-side="left" data-value="3" type="button">3</button>
                        <button class="key-btn" data-side="left" data-value="4" type="button">4</button>
                        <button class="key-btn" data-side="left" data-value="5" type="button">5</button>
                        <button class="key-btn" data-side="left" data-value="6" type="button">6</button>
                        <button class="key-btn" data-side="left" data-value="7" type="button">7</button>
                        <button class="key-btn" data-side="left" data-value="8" type="button">8</button>
                        <button class="key-btn" data-side="left" data-value="9" type="button">9</button>
                        <button class="key-btn key-clear" data-side="left" data-action="clear" type="button">
                            <x-menu.icon name="x" aria-hidden="true" />
                        </button>
                        <button class="key-btn" data-side="left" data-value="0" type="button">0</button>
                        <button class="key-btn key-submit" data-side="left" data-action="submit" type="button">
                            <x-menu.icon name="check" aria-hidden="true" />
                        </button>
                    </div>
                    <div class="panel-result" id="leftPanelResult" hidden aria-live="polite">
                        <x-menu.icon name="trophy" aria-hidden="true" />
                        <strong class="panel-result__team" id="leftPanelResultTeam"></strong>
                        <span class="panel-result__status" id="leftPanelResultStatus"></span>
                    </div>
                    <div class="compare-keypad" id="leftCompareKeypad" hidden role="group" aria-label="Compare options">
                        <button class="compare-btn" data-side="left" data-compare="<" type="button">&lt;</button>
                        <button class="compare-btn" data-side="left" data-compare="=" type="button">=</button>
                        <button class="compare-btn" data-side="left" data-compare=">" type="button">&gt;</button>
                    </div>
                </div>

                <div class="arena-container">
                    <div class="a11y-live" id="gameA11yStatus" role="status" aria-live="polite" aria-atomic="true"></div>

                    <div class="timer-display">
                        <x-menu.icon name="clock" aria-hidden="true" />
                        <span id="gameTimer">00:00</span>
                    </div>

                    <div class="arena">
                        <div class="center-line"></div>
                        <div class="rope-container" id="ropeContainer">
                            <video id="ropeVideo" autoplay loop muted playsinline>
                                <source src="{{ \App\Support\MediaAsset::url('tug-of-war/main.mp4') }}" type="video/mp4">
                            </video>
                        </div>

                        <div id="win-video" class="win-video-wrap" style="display:none;" aria-hidden="true">
                            <video id="blueWinVideo" class="win-video" style="display:none;" preload="none" loop muted playsinline>
                                <source src="{{ \App\Support\MediaAsset::url('tug-of-war/win_blue.mp4') }}" type="video/mp4">
                            </video>
                            <video id="redWinVideo" class="win-video" style="display:none;" preload="none" loop muted playsinline>
                                <source src="{{ \App\Support\MediaAsset::url('tug-of-war/win_red.mp4') }}" type="video/mp4">
                            </video>
                        </div>
                    </div>
                </div>

                <div class="calculator-panel panel-right">
                    <div class="problem-display" id="rightProblem">
                        <span id="rightProblemText">Savol...</span>
                        <img id="rightProblemImage" class="problem-image" src="" alt="" style="display:none;" loading="lazy">
                        <p id="rightProblemImageUnavailable" class="problem-image-unavailable" role="status" hidden>{{ __('uploads.image_unavailable') }}</p>
                    </div>
                    <div class="quiz-keypad" id="rightQuizKeypad" role="group" aria-label="Answer options"></div>
                    <div class="math-answer-display is-empty" id="rightMathAnswerDisplay" hidden></div>
                    <div class="math-keypad" id="rightMathKeypad" hidden role="group" aria-label="Math keypad">
                        <button class="key-btn" data-side="right" data-value="1" type="button">1</button>
                        <button class="key-btn" data-side="right" data-value="2" type="button">2</button>
                        <button class="key-btn" data-side="right" data-value="3" type="button">3</button>
                        <button class="key-btn" data-side="right" data-value="4" type="button">4</button>
                        <button class="key-btn" data-side="right" data-value="5" type="button">5</button>
                        <button class="key-btn" data-side="right" data-value="6" type="button">6</button>
                        <button class="key-btn" data-side="right" data-value="7" type="button">7</button>
                        <button class="key-btn" data-side="right" data-value="8" type="button">8</button>
                        <button class="key-btn" data-side="right" data-value="9" type="button">9</button>
                        <button class="key-btn key-clear" data-side="right" data-action="clear" type="button">
                            <x-menu.icon name="x" aria-hidden="true" />
                        </button>
                        <button class="key-btn" data-side="right" data-value="0" type="button">0</button>
                        <button class="key-btn key-submit" data-side="right" data-action="submit" type="button">
                            <x-menu.icon name="check" aria-hidden="true" />
                        </button>
                    </div>
                    <div class="panel-result" id="rightPanelResult" hidden aria-live="polite">
                        <x-menu.icon name="trophy" aria-hidden="true" />
                        <strong class="panel-result__team" id="rightPanelResultTeam"></strong>
                        <span class="panel-result__status" id="rightPanelResultStatus"></span>
                    </div>
                    <div class="compare-keypad" id="rightCompareKeypad" hidden role="group" aria-label="Compare options">
                        <button class="compare-btn" data-side="right" data-compare="<" type="button">&lt;</button>
                        <button class="compare-btn" data-side="right" data-compare="=" type="button">=</button>
                        <button class="compare-btn" data-side="right" data-compare=">" type="button">&gt;</button>
                    </div>
                </div>
            </div>
        </div>

        {{-- Kept outside .game-stage: that element is scaled with transform,
             which would make a fixed overlay resolve against the stage box
             instead of the viewport. --}}
        <div id="winnerDisplay" class="winner-overlay" aria-live="polite">
                <div class="winner-card">
                    <div class="winner-card__shell">
                        <div class="winner-team-grid">
                            <div class="winner-card__main">
                                <div class="winner-card__hero">
                                    <div class="trophy-animation"><x-menu.icon name="trophy" aria-hidden="true" /></div>
                                    <div class="winner-card__copy">
                                        <span class="winner-eyebrow" id="winnerGameOverLabel">O'yin tugadi</span>
                                        <h2 id="winnerName" class="winner-title"></h2>
                                        <p id="winnerMessage" class="winner-message">{{ __('tug_of_war.winnerMessage') }}</p>
                                    </div>
                                </div>

                                <div class="winner-scoreline" aria-live="polite">
                                    <div class="winner-scoreline__team winner-scoreline__team--left">
                                        <span class="winner-scoreline__value" id="winnerScoreLeft">0</span>
                                        <small class="winner-scoreline__label" id="winnerScoreLeftName">Ko'k jamoa</small>
                                    </div>
                                    <span class="winner-scoreline__divider" aria-hidden="true">:</span>
                                    <div class="winner-scoreline__team winner-scoreline__team--right">
                                        <span class="winner-scoreline__value" id="winnerScoreRight">0</span>
                                        <small class="winner-scoreline__label" id="winnerScoreRightName">Qizil jamoa</small>
                                    </div>
                                </div>

                                @if ($setIsUnpublished)
                                    <div class="winner-share-warning" id="privateShareNotice">
                                        <p class="winner-share-warning__text" id="privateShareNoticeText">
                                            {{ $setBelowPublicMinimum
                                                ? __('games.public_requires_min', ['min' => GameContentService::PUBLIC_MIN_ITEMS])
                                                : __('games.private_share.notice_text') }}
                                        </p>
                                        @if (! $setBelowPublicMinimum)
                                            <button
                                                class="secondary-btn winner-action-btn winner-share-warning__btn"
                                                id="privateSharePublishBtn"
                                                type="button"
                                                data-visibility-url="{{ route('games.visibility.update', ['locale' => app()->getLocale(), 'contentSet' => $contentSet]) }}"
                                                data-published-text="{{ __('games.private_share.published') }}"
                                                data-failed-text="{{ __('games.copy_failed') }}"
                                            >
                                                <x-menu.icon name="globe" aria-hidden="true" />
                                                <span>{{ __('games.private_share.publish') }}</span>
                                            </button>
                                        @endif
                                    </div>
                                @endif

                                <div class="winner-actions">
                                    <button class="primary-btn winner-action-btn" id="playAgainBtn" type="button">
                                        <x-menu.icon name="refresh" aria-hidden="true" />
                                        <span id="playAgainText">{{ __('tug_of_war.playAgainText') }}</span>
                                    </button>
                                    <button class="secondary-btn winner-action-btn" id="openSettingsBtn" type="button">
                                        <x-menu.icon name="settings" aria-hidden="true" />
                                        <span id="settingsBtnText">{{ __('tug_of_war.settingsBtnText') }}</span>
                                    </button>
                                    <button class="secondary-btn secondary-btn--ghost winner-action-btn" id="copyGameLinkBtn" type="button">
                                        <x-menu.icon name="copy" aria-hidden="true" />
                                        <span id="copyGameLinkText">{{ __('tug_of_war.copyGameLinkText') }}</span>
                                    </button>
                                    <a
                                        class="secondary-btn winner-action-btn winner-action-btn--link"
                                        id="telegramActionBtn"
                                        href="{{ $telegramUrl }}"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        aria-label="Telegram"
                                    >
                                        <x-menu.icon name="telegram" aria-hidden="true" />
                                        <span id="telegramActionText">Telegram</span>
                                    </a>
                                    @if ($instagramUrl !== '')
                                        <a
                                            class="secondary-btn winner-action-btn winner-action-btn--link winner-action-btn--full"
                                            id="instagramActionBtn"
                                            href="{{ $instagramUrl }}"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            aria-label="Instagram"
                                        >
                                            <x-menu.icon name="instagram" aria-hidden="true" />
                                            <span id="instagramActionText">Instagram</span>
                                        </a>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                    <p id="winnerSaveNotice" class="winner-save-notice" role="status" data-state="failed" hidden>
                        <span class="winner-save-notice__state winner-save-notice__state--pending">
                            <x-menu.icon name="clock" aria-hidden="true" />
                            <span id="winnerSavePendingText" data-save-pending-text>{{ __('tug_of_war.resultSaving') }}</span>
                        </span>
                        <span class="winner-save-notice__state winner-save-notice__state--failed">
                            <x-menu.icon name="warning" aria-hidden="true" />
                            <span id="winnerSaveNoticeText" data-save-notice-text>{{ __('tug_of_war.resultSaveFailed') }}</span>
                        </span>
                        <span class="winner-save-notice__state winner-save-notice__state--earlier">
                            <x-menu.icon name="warning" aria-hidden="true" />
                            <span id="winnerSaveEarlierText" data-save-earlier-text>{{ __('tug_of_war.resultEarlierFailed') }}</span>
                        </span>
                    </p>
                </div>
            </div>
    </main>

    <div class="view-controls is-collapsed" id="viewControls" role="group" aria-label="View controls">
        <div class="view-group view-group--primary">
            <button class="view-home-btn" id="homeBtn" type="button" aria-label="Home">
                <x-menu.icon name="home-solid" aria-hidden="true" />
            </button>
            <button class="view-settings-btn" id="viewSettingsBtn" type="button" aria-label="View settings" aria-expanded="false" aria-controls="viewControlsPanel">
                <x-menu.icon name="settings" aria-hidden="true" />
            </button>
        </div>

        <div class="view-group view-group--language">
            <div class="language-selector" id="languageSelector">
                <button class="lang-toggle" id="langToggle" type="button" aria-haspopup="listbox" aria-expanded="false" aria-label="{{ config('localization.enabled.'.app()->getLocale().'.native', strtoupper(app()->getLocale())) }}" title="{{ config('localization.enabled.'.app()->getLocale().'.native', strtoupper(app()->getLocale())) }}">
                    <span class="lang-flag">
                        <img id="langToggleFlag" src="{{ \App\Support\FlagIcon::url(code: $flags[app()->getLocale()] ?? 'uz') }}" alt="{{ app()->getLocale() }}">
                    </span>
                </button>
                <div class="lang-menu" id="langMenu" role="listbox">
                    @foreach (config('localization.enabled', []) as $locale => $language)
                        <button class="lang-btn" data-lang="{{ $locale }}" data-short="{{ strtoupper($locale) }}" type="button" role="option" aria-label="{{ $language['native'] ?? strtoupper($locale) }}">
                            <img src="{{ \App\Support\FlagIcon::url(code: $flags[$locale] ?? $locale) }}" alt="{{ $locale }}">
                            <span>{{ $language['native'] ?? strtoupper($locale) }}</span>
                        </button>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="view-controls-panel" id="viewControlsPanel" hidden>
            <span class="view-divider" aria-hidden="true"></span>

            <div class="view-group view-group--audio" id="audioControlsGroup" role="group" aria-label="Sound controls">
                <button class="view-btn" id="audioToggleBtn" type="button" aria-label="Mute sound" aria-expanded="false" title="Mute / Unmute">
                    <x-menu.icon name="volume-high" class="audio-icon audio-icon--on" aria-hidden="true" />
                    <x-menu.icon name="volume-off" class="audio-icon audio-icon--off" aria-hidden="true" />
                </button>
                <button class="view-btn audio-inline-item" id="volumeDownBtn" type="button" aria-label="Volume down" title="Volume down">
                    <x-menu.icon name="minus" aria-hidden="true" />
                </button>
                <span class="view-label view-label--audio audio-inline-item" id="volumeLabel">80%</span>
                <button class="view-btn audio-inline-item" id="volumeUpBtn" type="button" aria-label="Volume up" title="Volume up">
                    <x-menu.icon name="plus" aria-hidden="true" />
                </button>
            </div>

            <span class="view-divider" aria-hidden="true"></span>

            <div class="view-group view-group--zoom" id="zoomControlsGroup" role="group" aria-label="Zoom controls">
                <button class="view-btn" id="zoomOutBtn" type="button" aria-label="Zoom out" title="Zoom out">
                    <x-menu.icon name="minus" aria-hidden="true" />
                </button>
                <span class="view-label" id="zoomLabel">100%</span>
                <button class="view-btn" id="zoomInBtn" type="button" aria-label="Zoom in" title="Zoom in">
                    <x-menu.icon name="plus" aria-hidden="true" />
                </button>
                <button class="view-btn" id="fullscreenBtn" type="button" aria-label="Toggle fullscreen" title="Fullscreen">
                    <x-menu.icon name="fullscreen-enter" class="fullscreen-icon fullscreen-icon--enter" aria-hidden="true" />
                    <x-menu.icon name="fullscreen-exit" class="fullscreen-icon fullscreen-icon--exit" aria-hidden="true" />
                </button>
            </div>

            <span class="view-divider" aria-hidden="true"></span>

            <div class="view-group view-group--background" role="group" aria-label="{{ __('game_background.title') }}">
                @include('partials.game-background-picker', ['direction' => 'up'])
            </div>
        </div>
    </div>

    <script nonce="{{ $cspNonce }}">
        (function () {
            var button = document.getElementById('privateSharePublishBtn');

            if (!button) {
                return;
            }

            button.addEventListener('click', function () {
                var text = document.getElementById('privateShareNoticeText');
                var token = document.querySelector('meta[name=csrf-token]');

                button.disabled = true;

                fetch(button.dataset.visibilityUrl, {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': token ? token.content : '',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: JSON.stringify({ visibility: 'public' })
                }).then(function (response) {
                    return response.json().catch(function () {
                        return {};
                    }).then(function (payload) {
                        if (!response.ok) {
                            throw new Error(payload.message || button.dataset.failedText);
                        }

                        return payload;
                    });
                }).then(function () {
                    if (text) {
                        text.textContent = button.dataset.publishedText;
                    }

                    button.hidden = true;
                }).catch(function (error) {
                    if (text) {
                        text.textContent = (error && error.message) || button.dataset.failedText;
                    }

                    button.disabled = false;
                });
            });
        })();
    </script>

    <script nonce="{{ $cspNonce }}">
        (function () {
            function init() {
                var live = document.getElementById('gameA11yStatus');
                if (!live) return;
                var leftScoreEl = document.getElementById('leftScore');
                var rightScoreEl = document.getElementById('rightScore');
                var leftNameEl = document.getElementById('leftTeamHeader');
                var rightNameEl = document.getElementById('rightTeamHeader');
                if (!leftScoreEl && !rightScoreEl) return;
                var scoreTimer = null;
                var lastScoreMsg = '';

                function readText(el) {
                    return el ? String(el.textContent || '').replace(/\s+/g, ' ').trim() : '';
                }

                function announceScore() {
                    scoreTimer = null;
                    var msg = readText(leftNameEl) + ': ' + readText(leftScoreEl)
                        + ', ' + readText(rightNameEl) + ': ' + readText(rightScoreEl);
                    if (msg !== lastScoreMsg) {
                        lastScoreMsg = msg;
                        live.textContent = msg;
                    }
                }

                function scheduleScore() {
                    if (scoreTimer) { clearTimeout(scoreTimer); }
                    scoreTimer = setTimeout(announceScore, 250);
                }

                var scoreObserver = new MutationObserver(scheduleScore);
                [leftScoreEl, rightScoreEl].forEach(function (el) {
                    if (el) { scoreObserver.observe(el, { childList: true, characterData: true, subtree: true }); }
                });
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', init);
            } else {
                init();
            }
        })();
    </script>
    <x-game.guest-gate :state="$gameConfig['guestGate'] ?? null" />
</body>
</html>
