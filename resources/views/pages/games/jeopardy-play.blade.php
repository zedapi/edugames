@php
    use App\Support\Localization;
    use Illuminate\Support\Js;

    $locale = app()->getLocale();
    $seoTitle = __('jeopardy.play_title', ['title' => $contentSet->title]).' - EduGames.uz';
    $seoDescription = $seo['description'];
    $questionCount = (int) ($board['questionCount'] ?? count($board['questions'] ?? []));
    $playBoot = [
        'subjectName' => $contentSet->title,
        'username' => auth()->check() ? (string) auth()->id() : 'guest',
        'subjectSlug' => (string) $contentSet->uuid,
        'questions' => $board['questions'] ?? [],
        'questionCount' => $questionCount,
        'maxRows' => (int) ($board['maxRows'] ?? $board['rows'] ?? 0),
        'maxCategories' => count($board['categories'] ?? []),
        'pointStep' => (int) ($board['pointStep'] ?? 100),
        'maxTeams' => (int) ($gameConfig['maxTeams'] ?? 6),
        'homeUrl' => route('games.jeopardy.hub', ['locale' => $locale]),
        'soundBaseUrl' => $soundBaseUrl,
        'labels' => array_merge((array) trans('jeopardy.play'), [
            'image_unavailable' => __('uploads.image_unavailable'),
        ]),
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $locale) }}" dir="{{ in_array($locale, config('localization.rtl', []), true) ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content">
    <meta name="color-scheme" content="dark">
    <meta name="description" content="{{ $seoDescription }}">
    <meta name="robots" content="{{ $contentSet->visibility === \App\Services\Games\GameContentService::VISIBILITY_PUBLIC ? 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1' : 'noindex, nofollow' }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $seoTitle }}">
    <meta property="og:description" content="{{ $seoDescription }}">
    <meta property="og:url" content="{{ \App\Support\Localization::configuredAbsoluteUrl(\App\Support\Localization::contentSetCanonicalUrl() ?? url()->current()) }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $seoTitle }}">
    <meta name="twitter:description" content="{{ $seoDescription }}">
    @include('partials.seo-alternates')
    @include('partials.app-icons')
    @include('partials.mathjax-head')
    <title>{{ $seoTitle }}</title>
    @include('partials.analytics-head')
    @include('partials.adsense-head')

    <script nonce="{{ $cspNonce }}">
        window.ZAKOVAT_GAME = {{ Js::from($playBoot) }};
    </script>
    @include('partials.game-play-record')
    @vite('resources/js/jeopardy.js')
</head>
<body>
    @include('partials.game-projection-note')
    @include('partials.analytics-noscript')
    @include('partials.cookie-consent')

    <div class="zk-app">
        <x-games.play-topbar :brand-href="route('games.jeopardy.hub', ['locale' => $locale])" :heading="$contentSet->title" tone="dark">
            <x-slot:start>
                <x-games.play-topbar-pill icon="check" :label="__('jeopardy.play.answered')">
                    <strong id="chipAnswered">0</strong><span aria-hidden="true">/</span><span>{{ $questionCount }}</span>
                </x-games.play-topbar-pill>
                @if (! empty($newBoardUrl))
                    <a href="{{ $newBoardUrl }}" class="game-play-topbar__action" title="{{ __('jeopardy.play.new_board_title') }}" aria-label="{{ __('jeopardy.play.new_board') }}" data-jeopardy-new-board>
                        <x-menu.icon name="refresh" aria-hidden="true" />
                        <span class="game-play-topbar__action-label">{{ __('jeopardy.play.new_board') }}</span>
                    </a>
                @endif
            </x-slot:start>
            <x-slot:end>
                <x-games.play-topbar-pill icon="bolt" :label="__('jeopardy.play.active_team')">
                    <strong id="activeTeamName">{{ __('jeopardy.play.team_default') }} 1</strong>
                </x-games.play-topbar-pill>
            </x-slot:end>
        </x-games.play-topbar>

        <main class="zk-main" data-guest-gate-seal>
            <section class="zk-team-stage">
                <div id="teamList" class="zk-team-list zk-team-list-stage"></div>
            </section>

            <section class="zk-board">
                <div class="zk-grid-scroll">
                    <div id="questionGrid" class="zk-grid"></div>
                </div>
            </section>
        </main>
    </div>

    <div class="view-controls is-collapsed" id="viewControls">
        <div class="view-group view-group--primary">
            <button class="view-home-btn" id="homeBtn" type="button" aria-label="{{ __('jeopardy.play.home_title') }}" title="{{ __('jeopardy.play.home_title') }}">
                <x-menu.icon name="home-solid" aria-hidden="true" />
            </button>
            <button class="view-settings-btn" id="viewSettingsBtn" type="button" aria-expanded="false" aria-controls="viewControlsPanel" aria-label="{{ __('jeopardy.play.view_settings') }}" title="{{ __('jeopardy.play.view_settings') }}">
                <x-menu.icon name="settings" aria-hidden="true" />
            </button>
        </div>

        <div class="view-controls-panel" id="viewControlsPanel" aria-hidden="true" hidden>
            <div class="view-group">
                <button class="view-btn" id="fullscreenBtn" type="button" aria-label="{{ __('jeopardy.play.fullscreen_title') }}" title="{{ __('jeopardy.play.fullscreen_title') }}" data-fullscreen-state="enter">
                    <x-menu.icon name="fullscreen-enter" class="fullscreen-icon fullscreen-icon--enter" aria-hidden="true" />
                    <x-menu.icon name="fullscreen-exit" class="fullscreen-icon fullscreen-icon--exit" aria-hidden="true" />
                </button>
                <button class="view-btn" id="settingsBtn" type="button" aria-haspopup="dialog" aria-expanded="false" aria-controls="settingsModal" aria-label="{{ __('jeopardy.play.settings_title') }}" title="{{ __('jeopardy.play.settings_title') }}">
                    <x-menu.icon name="game" aria-hidden="true" />
                </button>
            </div>
        </div>
    </div>

    <div id="settingsModal" class="zk-modal" hidden>
        <div class="zk-modal-overlay" data-close-settings aria-hidden="true"></div>
        <div class="zk-modal-card zk-modal-card-settings" role="dialog" aria-modal="true" aria-labelledby="settingsModalTitle" tabindex="-1">
            <div class="zk-settings-head">
                <h3 id="settingsModalTitle">
                    <x-menu.icon name="settings" aria-hidden="true" />
                    <span>{{ __('jeopardy.play.settings_title') }}</span>
                </h3>
                <button id="settingsCloseBtn" type="button" class="zk-modal-close" data-close-settings aria-label="{{ __('navigation.close') }}">
                    <x-menu.icon name="x" aria-hidden="true" />
                </button>
            </div>

            <div class="zk-settings-body">
                <section class="zk-section">
                    <h4 class="zk-section-title">
                        <x-menu.icon name="game" aria-hidden="true" />
                        <span>{{ __('jeopardy.play.gameplay_title') }}</span>
                    </h4>
                    <label class="zk-check-row">
                        <input type="checkbox" id="deductWrong">
                        <span>{{ __('jeopardy.play.deduct_wrong') }}</span>
                    </label>
                    <label class="zk-check-row">
                        <input type="checkbox" id="enableTimer">
                        <span>{{ __('jeopardy.play.timer_enabled') }}</span>
                    </label>
                    <div class="zk-field">
                        <label for="timerSeconds">{{ __('jeopardy.play.timer_seconds') }}</label>
                        <input id="timerSeconds" type="number" min="5" max="300" value="30">
                    </div>
                </section>

                <section class="zk-section">
                    <h4 class="zk-section-title">
                        <x-menu.icon name="users" aria-hidden="true" />
                        <span>{{ __('jeopardy.play.team_management') }}</span>
                    </h4>
                    <div class="zk-panel-actions">
                        <button id="addTeamBtn" type="button" class="zk-btn zk-btn-secondary">
                            <x-menu.icon name="plus" aria-hidden="true" />
                            <span>{{ __('jeopardy.play.add_team') }}</span>
                        </button>
                    </div>
                    <div id="settingsTeamList" class="zk-settings-team-list"></div>
                </section>

                <section class="zk-section">
                    <h4 class="zk-section-title">
                        <x-menu.icon name="bar-chart" aria-hidden="true" />
                        <span>{{ __('jeopardy.play.status_title') }}</span>
                    </h4>
                    <div class="zk-stats">
                        <div class="zk-stat">
                            <span>{{ __('jeopardy.play.total_questions') }}</span>
                            <strong id="statsQuestions">0</strong>
                        </div>
                        <div class="zk-stat">
                            <span>{{ __('jeopardy.play.opened_questions') }}</span>
                            <strong id="statsAnswered">0</strong>
                        </div>
                        <div class="zk-stat">
                            <span>{{ __('jeopardy.play.remaining_questions') }}</span>
                            <strong id="statsRemaining">0</strong>
                        </div>
                        <div class="zk-stat">
                            <span>{{ __('jeopardy.play.total_points') }}</span>
                            <strong id="statsPoints">0</strong>
                        </div>
                    </div>
                </section>
            </div>

            <div class="zk-settings-foot">
                <button id="resetBtn" type="button" class="zk-btn zk-btn-light">
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span>{{ __('jeopardy.play.reset') }}</span>
                </button>
            </div>
        </div>
    </div>

    <div id="questionModal" class="zk-modal" hidden>
        <div class="zk-modal-overlay" aria-hidden="true"></div>
        <div class="zk-modal-card" role="dialog" aria-modal="true" aria-labelledby="modalQuestionTitle" tabindex="-1">
            <button type="button" class="zk-modal-close" data-close-modal aria-label="{{ __('navigation.close') }}">
                <x-menu.icon name="x" aria-hidden="true" />
            </button>
            <div class="zk-modal-meta">
                <span class="zk-meta-chip">
                    <x-menu.icon name="layout-grid" aria-hidden="true" />
                    <span id="modalQuestionIndex">{{ __('jeopardy.builder.category_label') }}</span>
                </span>
                <span class="zk-meta-chip">
                    <x-menu.icon name="sparkles" aria-hidden="true" />
                    <span id="modalQuestionPoints">{{ __('jeopardy.board_points', ['points' => 100]) }}</span>
                </span>
                <span id="modalTimer" class="zk-timer zk-meta-chip" hidden>
                    <x-menu.icon name="clock" aria-hidden="true" />
                    <span id="modalTimerValue">30</span>
                    <span class="zk-meta-suffix">{{ __('jeopardy.play.seconds_suffix') }}</span>
                </span>
            </div>
            <h3 id="modalQuestionTitle">{{ __('jeopardy.play.question_title') }}</h3>
            <div id="modalQuestionContent" class="zk-question-content"></div>
            <div id="modalCaption" class="zk-caption"></div>

            <div class="zk-answer-wrap">
                <button id="revealAnswerBtn" type="button" class="zk-btn zk-btn-secondary">
                    <x-menu.icon name="eye" aria-hidden="true" />
                    <span>{{ __('jeopardy.play.show_answer') }}</span>
                </button>
                <div id="answerBlock" class="zk-answer" hidden>
                    <h4>{{ __('jeopardy.play.answer_title') }}</h4>
                    <p id="modalAnswerText"></p>
                </div>
            </div>

            <div class="zk-modal-actions zk-modal-actions-question">
                <button id="markCorrectBtn" type="button" class="zk-btn zk-btn-success" disabled hidden>
                    <x-menu.icon name="check" aria-hidden="true" />
                    <span>{{ __('jeopardy.play.correct') }}</span>
                </button>
                <button id="markWrongBtn" type="button" class="zk-btn zk-btn-danger" disabled hidden>
                    <x-menu.icon name="x" aria-hidden="true" />
                    <span>{{ __('jeopardy.play.wrong') }}</span>
                </button>
            </div>
        </div>
    </div>

    <div id="finishModal" class="zk-modal" hidden>
        <div class="zk-modal-overlay"></div>
        <div class="zk-modal-card zk-modal-card-finish" role="dialog" aria-modal="true" aria-labelledby="finishModalTitle" aria-describedby="finishModalDescription" tabindex="-1">
            <div class="zk-finish-icon">
                <x-menu.icon name="trophy" aria-hidden="true" />
            </div>
            <h3 id="finishModalTitle">{{ __('jeopardy.play.game_finished') }}</h3>
            <p id="finishModalDescription">{{ __('jeopardy.play.game_finished_text') }}</p>
            <div id="finishRanking" class="zk-ranking"></div>
            <div class="zk-modal-actions">
                <button id="playAgainBtn" type="button" class="zk-btn zk-btn-success">
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span>{{ __('jeopardy.play.restart') }}</span>
                </button>
            </div>
        </div>
    </div>

    <div id="confirmModal" class="zk-modal" hidden>
        <div class="zk-modal-overlay"></div>
        <div class="zk-modal-card zk-modal-card-confirm" role="alertdialog" aria-modal="true" aria-labelledby="confirmTitle" aria-describedby="confirmMessage" tabindex="-1">
            <h3 id="confirmTitle">{{ __('jeopardy.play.confirm_title') }}</h3>
            <p id="confirmMessage">{{ __('jeopardy.play.confirm_message') }}</p>
            <div class="zk-modal-actions">
                <button id="confirmCancelBtn" type="button" class="zk-btn zk-btn-light">{{ __('jeopardy.play.confirm_cancel') }}</button>
                <button id="confirmOkBtn" type="button" class="zk-btn zk-btn-danger">{{ __('jeopardy.play.confirm_ok') }}</button>
            </div>
        </div>
    </div>
    {{-- This page runs no theme-boot and pins its own dark chrome, so the dialog is pinned with it. --}}
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" theme="dark" />
</body>
</html>
