@php
    $seoTitle = __('baraban.title', ['title' => $contentSet->title]).' - EduGames.uz';
    $seoDescription = $seo['description'];
    $locale = app()->getLocale();
    $flagMap = [
        'uz' => 'uz',
        'ru' => 'ru',
        'en' => 'us',
        'de' => 'de',
        'es' => 'es',
    ];
    $localeOptions = collect(config('localization.enabled', []))
        ->map(function (array $language, string $code) use ($contentSet, $flagMap): array {
            return [
                'code' => $code,
                'label' => $language['native'] ?? $language['name'] ?? strtoupper($code),
                'flag' => $flagMap[$code] ?? $code,
            ];
        })
        ->values();
    $currentLocaleOption = $localeOptions->firstWhere('code', $locale) ?? [
        'code' => $locale,
        'label' => strtoupper($locale),
        'flag' => $flagMap[$locale] ?? 'uz',
    ];
    $localeUrl = route(auth()->check() ? 'api.me.locale.update' : 'api.locale.update', [], false);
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

    <script nonce="{{ $cspNonce }}">
        (function () {
            var root = document.documentElement;
            var reveal = function () { root.classList.remove('baraban-loading'); };

            root.classList.add('baraban-loading');
            window.addEventListener('load', reveal, { once: true });
            window.setTimeout(reveal, 4000);
        })();
    </script>

    @vite(['resources/css/baraban.css', 'resources/js/baraban.js'])
    @include('partials.home-cards-play', ['game' => 'baraban'])

    @include('partials.game-background')

    <script nonce="{{ $cspNonce }}">
        window.__BARABAN__ = {
            locale: @json($locale, \App\Support\Json::SCRIPT),
            title: @json($contentSet->title, \App\Support\Json::SCRIPT),
            description: @json($contentSet->description, \App\Support\Json::SCRIPT),
            questionsUrl: @json($questionsUrl, \App\Support\Json::SCRIPT),
            answerUrl: @json(route('games.baraban.answer', ['locale' => $locale]), \App\Support\Json::SCRIPT),
            rostersIndexUrl: @json($rostersIndexUrl, \App\Support\Json::SCRIPT),
            rostersStoreUrl: @json($rostersStoreUrl, \App\Support\Json::SCRIPT),
            rosterUpdateUrlTemplate: @json(route('games.baraban.rosters.update', ['locale' => $locale, 'roster' => '__ROSTER__']), \App\Support\Json::SCRIPT),
            rosterDeleteUrlTemplate: @json(route('games.baraban.rosters.destroy', ['locale' => $locale, 'roster' => '__ROSTER__']), \App\Support\Json::SCRIPT),
            rosterDivideUrlTemplate: @json(route('games.baraban.rosters.divide', ['locale' => $locale, 'roster' => '__ROSTER__']), \App\Support\Json::SCRIPT),
            hubUrl: @json(route('games.baraban.hub', ['locale' => $locale]), \App\Support\Json::SCRIPT),
            setUrl: @json(route('games.show', ['locale' => \App\Support\Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]), \App\Support\Json::SCRIPT),
            homeUrl: @json(\App\Support\Localization::path('/', $locale), \App\Support\Json::SCRIPT),
            localeUrl: @json($localeUrl, \App\Support\Json::SCRIPT),
            i18n: @json(trans('baraban'), \App\Support\Json::SCRIPT),
        };
    </script>
</head>
<body>
    @include('partials.game-play-record')
    @include('partials.game-projection-note')
    @include('partials.analytics-noscript')
    @include('partials.cookie-consent')

    <div id="barabanApp" class="baraban-app" data-guest-gate-seal>
        <audio id="introSound" preload="auto" src="{{ asset('assets/baraban/intro.mp3') }}"></audio>
        <audio id="spinSound" preload="auto" src="{{ asset('assets/baraban/spin.mp3') }}"></audio>
        <audio id="correctSound" preload="auto" src="{{ asset('assets/baraban/correct.mp3') }}"></audio>
        <audio id="incorrectSound" preload="auto" src="{{ asset('assets/baraban/incorrect.mp3') }}"></audio>

        <x-games.play-topbar :brand-href="route('games.baraban.hub', ['locale' => $locale])" :heading="$contentSet->title">
            <x-slot:start>
                <div class="game-play-topbar__group" id="answerDock" role="group" aria-label="{{ __('baraban.answer_summary') }}">
                    <x-games.play-topbar-pill icon="check" tone="success" :label="__('baraban.question_feedback_correct')">
                        <strong data-correct-count>0</strong>
                    </x-games.play-topbar-pill>
                    <x-games.play-topbar-pill icon="x" tone="danger" :label="__('baraban.question_feedback_wrong')">
                        <strong data-wrong-count>0</strong>
                    </x-games.play-topbar-pill>
                </div>
            </x-slot:start>
            <x-slot:end>
                <x-games.play-topbar-pill class="baraban-progress-pill" icon="question-circle" :label="__('baraban.question_progress')">
                    <strong data-used-count>0</strong><span aria-hidden="true">/</span><span data-total-count>0</span>
                </x-games.play-topbar-pill>
                @auth
                    <button type="button" id="rosterManageBtn" class="game-play-topbar__action" title="{{ __('baraban.manage_rosters') }}">
                        <x-menu.icon name="list" aria-hidden="true" />
                        <span class="game-play-topbar__action-label">{{ __('baraban.rosters_short') }}</span>
                    </button>
                @endauth
            </x-slot:end>
        </x-games.play-topbar>

        <div id="barabanShell" class="baraban-shell">
            <div id="barabanStage" class="baraban-stage">
                <main id="barabanBoard" class="baraban-board">
                    @auth
                        <div class="baraban-tabbar">
                            <div class="baraban-tabs" role="tablist" aria-label="{{ __('baraban.page_title') }}">
                                <button type="button" id="tabWheelBtn" class="baraban-tab is-active" role="tab" aria-selected="true" aria-controls="tabWheelPanel" data-tab-target="wheel">
                                    <x-menu.icon name="wheel" aria-hidden="true" />
                                    <span>{{ __('baraban.tab_wheel') }}</span>
                                </button>
                                <button type="button" id="tabGroupsBtn" class="baraban-tab" role="tab" aria-selected="false" aria-controls="groupsPanel" data-tab-target="groups">
                                    <x-menu.icon name="users" aria-hidden="true" />
                                    <span>{{ __('baraban.tab_groups') }}</span>
                                </button>
                            </div>
                            <div class="baraban-source-switch" role="tablist" aria-label="{{ __('baraban.wheel_source') }}">
                                <button type="button" id="sourceQuestionsBtn" class="baraban-source-option is-active" role="tab" aria-selected="true" aria-controls="tabWheelPanel" data-wheel-source="questions">
                                    <x-menu.icon name="clipboard-list" aria-hidden="true" />
                                    <span>{{ __('baraban.wheel_source_questions') }}</span>
                                </button>
                                <button type="button" id="sourceStudentsBtn" class="baraban-source-option" role="tab" aria-selected="false" aria-controls="tabWheelPanel" data-wheel-source="students">
                                    <x-menu.icon name="users" aria-hidden="true" />
                                    <span>{{ __('baraban.wheel_source_students') }}</span>
                                </button>
                            </div>
                        </div>
                    @endauth

                    <div class="baraban-board__body">
                        <section class="baraban-tabpanel baraban-wheel-panel is-active" id="tabWheelPanel" role="tabpanel" aria-labelledby="tabWheelBtn" data-tab-panel="wheel">
                            <div class="baraban-wheel-shell">
                                <div class="baraban-wheel-pointer" aria-hidden="true"></div>
                                <canvas id="wheelCanvas" class="baraban-wheel-canvas"></canvas>
                                <div id="wheelEmptyState" class="baraban-wheel-empty is-hidden" hidden aria-hidden="true">
                                    <strong>{{ __('baraban.empty_wheel_title') }}</strong>
                                    <p>{{ __('baraban.empty_wheel_hint') }}</p>
                                    <button type="button" id="reshuffleQuestionsBtn" class="baraban-btn baraban-btn--primary baraban-btn--rect baraban-wheel-reshuffle" hidden>
                                        <x-menu.icon name="refresh" aria-hidden="true" />
                                        <span>{{ __('baraban.reshuffle_questions') }}</span>
                                    </button>
                                </div>
                                <button type="button" id="spinButton" class="baraban-spin-button" aria-label="{{ __('baraban.spin') }}" title="{{ __('baraban.spin') }}">
                                    <x-menu.icon name="play" aria-hidden="true" />
                                    <span class="sr-only">{{ __('baraban.spin') }}</span>
                                </button>
                            </div>
                        </section>

                        <section class="baraban-panel baraban-panel--groups baraban-tabpanel" id="groupsPanel" role="tabpanel" aria-labelledby="tabGroupsBtn" data-tab-panel="groups" hidden>
                            <div class="baraban-panel__head">
                                <span class="baraban-panel__head-icon" aria-hidden="true">
                                    <x-menu.icon name="users" />
                                </span>
                                <h2
                                    id="groupsPanelTitle"
                                    data-default-title="{{ __('baraban.group_title') }}"
                                    data-result-title="{{ __('baraban.groups_result') }}"
                                >{{ __('baraban.group_title') }}</h2>

                                <div class="baraban-group-toolbar">
                                    <label class="baraban-select-field baraban-select-field--compact">
                                        <span class="sr-only">{{ __('baraban.group_count') }}</span>
                                        <select id="groupCountSelect" title="{{ __('baraban.group_count') }}"></select>
                                    </label>
                                    <button type="button" id="divideGroupsBtn" class="baraban-btn baraban-btn--primary baraban-btn--rect baraban-btn--sm">
                                        <x-menu.icon name="layout-grid" aria-hidden="true" />
                                        <span>{{ __('baraban.divide_groups') }}</span>
                                    </button>
                                    <button type="button" id="shuffleGroupsBtn" class="baraban-btn baraban-btn--ghost baraban-btn--rect baraban-btn--sm" hidden>
                                        <x-menu.icon name="refresh" aria-hidden="true" />
                                        <span>{{ __('baraban.shuffle_groups') }}</span>
                                    </button>
                                </div>
                            </div>

                            <div id="groupsPanelBody" class="baraban-groups-body">
                                <p id="groupsPanelHint" class="baraban-panel__hint baraban-groups-placeholder">{{ __('baraban.group_panel_hint') }}</p>
                                <div id="groupsResult" class="baraban-groups-grid is-empty" hidden></div>
                            </div>
                        </section>
                    </div>
                </main>
            </div>
        </div>

        <div id="rosterModal" class="baraban-modal is-hidden" hidden data-modal>
            <div class="baraban-modal__backdrop" aria-hidden="true"></div>
            <div class="baraban-modal__dialog baraban-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="rosterModalTitle" tabindex="-1">
                <div class="baraban-modal__header">
                    <div class="baraban-modal__heading">
                        <span class="baraban-modal__heading-icon" aria-hidden="true">
                            <x-menu.icon name="users" />
                        </span>
                        <h2 id="rosterModalTitle">{{ __('baraban.manage_rosters') }}</h2>
                    </div>
                    <button type="button" id="closeRosterModalBtn" class="baraban-icon-btn" aria-label="{{ __('baraban.close_modal') }}">
                        <x-menu.icon name="x" aria-hidden="true" />
                    </button>
                </div>

                <div class="baraban-modal__grid">
                    <div class="baraban-roster-library" id="rosterLibraryPanel">
                        <div class="baraban-modal__subhead">
                            <h3>{{ __('baraban.rosters_short') }}</h3>
                            <button type="button" id="newRosterBtn" class="baraban-btn baraban-btn--ghost baraban-btn--sm baraban-btn--rect">
                                <x-menu.icon name="plus" aria-hidden="true" />
                                <span>{{ __('baraban.roster_new') }}</span>
                            </button>
                        </div>
                        <div id="rosterLibrary" class="baraban-roster-library__list"></div>
                    </div>

                    <form id="rosterForm" class="baraban-roster-form">
                        <input type="hidden" id="rosterUuidInput" value="">

                        <label class="baraban-field">
                            <span>
                                <x-menu.icon name="edit" aria-hidden="true" />
                                {{ __('baraban.roster_name') }}
                            </span>
                            <input type="text" class="ym-disable-keys" id="rosterNameInput" placeholder="{{ __('baraban.roster_placeholder') }}" maxlength="120">
                        </label>

                        <label class="baraban-field">
                            <span>
                                <x-menu.icon name="users" aria-hidden="true" />
                                {{ __('baraban.roster_students') }}
                            </span>
                            <textarea class="ym-disable-keys" id="rosterStudentsInput" rows="12" placeholder="{{ __('baraban.roster_students_placeholder') }}"></textarea>
                        </label>

                        <p class="baraban-field__hint">{{ __('baraban.bulk_hint') }}</p>

                        <div class="baraban-modal__actions">
                            <button type="submit" id="saveRosterBtn" class="baraban-btn baraban-btn--primary baraban-btn--rect">
                                <x-menu.icon name="check" aria-hidden="true" />
                                <span>{{ __('baraban.roster_save') }}</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div id="winnerModal" class="baraban-modal is-hidden" hidden data-modal>
            <div class="baraban-modal__backdrop" aria-hidden="true"></div>
            <div class="baraban-modal__dialog baraban-modal__dialog--winner" role="dialog" aria-modal="true" aria-labelledby="winnerModalTitle" tabindex="-1">
                <div class="baraban-modal__header">
                    <div class="baraban-modal__heading">
                        <span class="baraban-modal__heading-icon" aria-hidden="true">
                            <x-menu.icon name="user-profile" id="winnerModalStudentIcon" />
                            <x-menu.icon name="article" id="winnerModalQuestionIcon" hidden />
                        </span>
                        <h2 id="winnerModalTitle">{{ __('baraban.winner_title') }}</h2>
                    </div>
                    <button type="button" id="closeWinnerModalBtn" class="baraban-icon-btn" aria-label="{{ __('baraban.close_modal') }}">
                        <x-menu.icon name="x" aria-hidden="true" />
                    </button>
                </div>
                <div class="baraban-winner-card">
                    <span class="baraban-winner-card__icon" aria-hidden="true">
                        <x-menu.icon name="user-profile" id="winnerCardStudentIcon" />
                        <x-menu.icon name="article" id="winnerCardQuestionIcon" hidden />
                    </span>
                    <p id="winnerCardLabel" class="baraban-winner-card__label">{{ __('baraban.winner_card_label') }}</p>
                    <div id="winnerModalName" class="baraban-winner-modal__name">-</div>
                    <p id="winnerModalDescription" class="baraban-winner-modal__description" hidden></p>
                    <div class="baraban-modal__actions baraban-modal__actions--center">
                        <button type="button" id="openQuestionBtn" class="baraban-btn baraban-btn--primary baraban-btn--rect baraban-btn--lg">
                            <x-menu.icon name="question-circle" aria-hidden="true" />
                            <span>{{ __('baraban.question_open') }}</span>
                        </button>
                        <button type="button" id="removeWinnerModalBtn" class="baraban-btn baraban-btn--danger-ghost baraban-btn--rect">
                            <x-menu.icon name="user-minus" aria-hidden="true" />
                            <span>{{ __('baraban.remove_from_round') }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div id="questionModal" class="baraban-modal is-hidden" hidden data-modal>
            <div class="baraban-modal__backdrop" aria-hidden="true"></div>
            <div class="baraban-modal__dialog baraban-modal__dialog--question" role="dialog" aria-modal="true" aria-labelledby="questionModalTitle" tabindex="-1">
                <div class="baraban-question-modal__header">
                    <div class="baraban-modal__heading">
                        <span class="baraban-modal__heading-icon" aria-hidden="true">
                            <x-menu.icon name="user-profile" id="questionModalStudentIcon" />
                            <x-menu.icon name="article" id="questionModalQuestionIcon" hidden />
                        </span>
                        <h2 id="questionModalTitle" class="baraban-question-modal__student"><span id="questionStudentName"></span></h2>
                    </div>
                    <div class="baraban-question-modal__header-actions">
                        <span class="baraban-question-modal__progress" title="{{ __('baraban.question_progress') }}">
                            <span class="sr-only">{{ __('baraban.question_progress') }}</span>
                            <x-menu.icon name="text-lines" aria-hidden="true" />
                            <strong id="questionProgress">0</strong>
                        </span>
                        <button type="button" id="closeQuestionModalBtn" class="baraban-icon-btn" aria-label="{{ __('baraban.close_modal') }}">
                            <x-menu.icon name="x" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                <div class="baraban-question-modal__body">
                    <div id="questionCard" class="baraban-question-card" aria-busy="false">
                        <p id="questionNumberLabel" class="baraban-question-number" hidden>
                            <x-menu.icon name="sparkles" id="questionEffectIcon" aria-hidden="true" hidden />
                            <span id="questionNumberText"></span>
                        </p>
                        <div id="questionPrompt" class="baraban-question-prompt"></div>
                        <img id="questionImage" class="baraban-question-image" alt="" hidden>
                        <p id="questionImageUnavailable" class="baraban-question-image-unavailable" role="status" hidden>{{ __('uploads.image_unavailable') }}</p>
                        <div id="questionOptions" class="baraban-question-options"></div>
                        <div id="questionAnswerPanel" class="baraban-question-answer-panel" hidden>
                            <label class="sr-only" for="questionAnswerInput">{{ __('baraban.question_answer_placeholder') }}</label>
                            <div class="baraban-question-answer-form">
                                <input
                                    id="questionAnswerInput"
                                    type="text"
                                    class="baraban-question-answer-input"
                                    placeholder="{{ __('baraban.question_answer_placeholder') }}"
                                    autocomplete="off"
                                    spellcheck="false"
                                >
                                <button type="button" id="submitQuestionAnswerBtn" class="baraban-btn baraban-btn--primary baraban-btn--rect">
                                    <span>{{ __('baraban.question_answer_submit') }}</span>
                                </button>
                            </div>
                        </div>
                        <div id="questionCheckingOverlay" class="baraban-question-checking" hidden>
                            <div class="baraban-question-checking__card" role="status" aria-live="polite">
                                <span class="baraban-question-checking__spinner" aria-hidden="true"></span>
                                <span>{{ __('baraban.question_checking') }}</span>
                            </div>
                        </div>
                        <div class="baraban-question-footer">
                            <div class="baraban-question-result">
                                <div id="questionFeedback" class="baraban-question-feedback" role="status" aria-live="polite" hidden>
                                    <span class="baraban-question-feedback__icon baraban-question-feedback__icon--correct" aria-hidden="true">
                                        <x-menu.icon name="check" />
                                    </span>
                                    <span class="baraban-question-feedback__icon baraban-question-feedback__icon--wrong" aria-hidden="true">
                                        <x-menu.icon name="x" />
                                    </span>
                                    <span data-question-feedback-text></span>
                                </div>
                                <button type="button" id="continueQuestionBtn" class="baraban-btn baraban-btn--danger baraban-btn--rect baraban-btn--lg" hidden>
                                    <x-menu.icon name="arrow-right" aria-hidden="true" />
                                    <span>{{ __('baraban.continue_round') }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>


        <div id="confirmModal" class="baraban-modal is-hidden" hidden data-modal>
            <div class="baraban-modal__backdrop" aria-hidden="true"></div>
            <div class="baraban-modal__dialog baraban-modal__dialog--confirm" role="alertdialog" aria-modal="true" aria-labelledby="confirmTitle" aria-describedby="confirmMessage" tabindex="-1">
                <div class="baraban-modal__header">
                    <div class="baraban-modal__heading">
                        <span class="baraban-modal__heading-icon baraban-modal__heading-icon--danger" aria-hidden="true">
                            <x-menu.icon name="warning" />
                        </span>
                        <h2 id="confirmTitle"></h2>
                    </div>
                    <button type="button" id="closeConfirmModalBtn" class="baraban-icon-btn" aria-label="{{ __('baraban.close_modal') }}">
                        <x-menu.icon name="x" aria-hidden="true" />
                    </button>
                </div>
                <p id="confirmMessage" class="baraban-confirm__message"></p>
                <div class="baraban-modal__actions">
                    <button type="button" id="confirmCancelBtn" class="baraban-btn baraban-btn--ghost baraban-btn--rect">
                        <x-menu.icon name="x" aria-hidden="true" />
                        <span>{{ __('common.cancel') }}</span>
                    </button>
                    <button type="button" id="confirmSubmitBtn" class="baraban-btn baraban-btn--danger baraban-btn--rect">
                        <x-menu.icon name="check" aria-hidden="true" />
                        <span>{{ __('baraban.confirm_action') }}</span>
                    </button>
                </div>
            </div>
        </div>

        <div id="toastContainer" class="baraban-toast-stack" aria-live="polite"></div>
    </div>
    <div class="view-controls view-controls--card is-collapsed" id="viewControls" role="group" aria-label="{{ __('baraban.view_controls') }}">
        <div class="view-group view-group--primary">
            <button class="view-home-btn" id="homeBtn" type="button" aria-label="{{ __('baraban.view_home') }}" title="{{ __('baraban.view_home') }}">
                <x-menu.icon name="home-solid" aria-hidden="true" />
            </button>
            <button class="view-settings-btn" id="viewSettingsBtn" type="button" aria-label="{{ __('baraban.view_settings') }}" aria-expanded="false" aria-controls="viewControlsPanel" title="{{ __('baraban.view_settings') }}">
                <x-menu.icon name="settings" aria-hidden="true" />
            </button>
        </div>

        <div class="view-group view-group--language">
            <div class="language-selector">
                <button
                    class="lang-toggle"
                    id="languageMenuBtn"
                    type="button"
                    aria-haspopup="true"
                    aria-expanded="false"
                    aria-controls="languageMenu"
                    aria-label="{{ __('baraban.view_language') }}"
                    title="{{ $currentLocaleOption['label'] }}"
                >
                    <span class="lang-flag">
                        <img
                            src="{{ \App\Support\FlagIcon::url(code: $currentLocaleOption['flag']) }}"
                            alt="{{ $currentLocaleOption['label'] }}"
                            loading="lazy"
                            decoding="async"
                        >
                    </span>
                </button>
                <div class="lang-menu is-hidden" id="languageMenu" role="menu" aria-hidden="true" aria-labelledby="languageMenuBtn">
                    @foreach ($localeOptions as $option)
                        <button
                            type="button"
                            class="lang-btn{{ $option['code'] === $locale ? ' is-active' : '' }}"
                            role="menuitem"
                            data-locale="{{ $option['code'] }}"
                            @if ($option['code'] === $locale) aria-current="true" @endif
                        >
                            <img
                                src="{{ \App\Support\FlagIcon::url(code: $option['flag']) }}"
                                alt="{{ $option['label'] }}"
                                loading="lazy"
                                decoding="async"
                            >
                            <span>{{ $option['label'] }}</span>
                        </button>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="view-group view-group--about">
            <details class="baraban-about" id="barabanAbout" open>
                @php($aboutName = $readable['prompts'] === [] ? $contentSet->title : __('games.demo_about.samples'))
                <summary class="baraban-about__toggle" aria-label="{{ $aboutName }}" title="{{ $aboutName }}" @if ($readable['prompts'] === []) lang="{{ $contentSet->language }}" @endif>
                    <x-menu.icon name="question-circle" aria-hidden="true" />
                </summary>
                <div class="baraban-about__panel asciimath2jax_ignore">
                    <div class="game-settings__head">
                        <h2 class="game-settings__title" lang="{{ $contentSet->language }}">{{ $contentSet->title }}</h2>
                        <button class="game-settings__close" type="button" aria-label="{{ __('game_shell.settings_close') }}" title="{{ __('game_shell.settings_close') }}" hidden>
                            <x-menu.icon name="x" aria-hidden="true" />
                        </button>
                    </div>
                    <p @if ($contentSet->ownerDescription() !== null) lang="{{ $contentSet->language }}" @endif>{{ $seo['description'] }}</p>
                    @if ($readable['count'] > 0)
                        <p>{{ trans_choice('games.questions_count', $readable['count']) }}</p>
                    @endif
                    @if ($readable['prompts'] !== [])
                        <h3>{{ __('games.demo_about.samples') }}</h3>
                        <ol lang="{{ $contentSet->language }}">
                            @foreach ($readable['prompts'] as $prompt)
                                <li>{{ $prompt }}</li>
                            @endforeach
                        </ol>
                    @endif
                    <a href="{{ route('games.show', ['locale' => \App\Support\Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]) }}">{{ __('game_shell.to_set') }}</a>
                </div>
            </details>
            <script nonce="{{ $cspNonce }}">
                document.getElementById('barabanAbout').removeAttribute('open');
                document.querySelector('#barabanAbout .game-settings__close').removeAttribute('hidden');
            </script>
        </div>

        <x-game.settings-card id="viewControlsPanel">
            <x-game.settings-stepper tone="size" icon="magnifying-glass-plus" :label="__('game_shell.size')" value="100%" value-id="zoomLabel">
                <x-slot:down id="zoomOutBtn" aria-label="{{ __('game_shell.zoom_out') }}" title="{{ __('game_shell.zoom_out') }}"></x-slot:down>
                <x-slot:up id="zoomInBtn" aria-label="{{ __('game_shell.zoom_in') }}" title="{{ __('game_shell.zoom_in') }}"></x-slot:up>
            </x-game.settings-stepper>

            <x-game.settings-switch id="fullscreenBtn" tone="screen" icon="fullscreen-enter" :label="__('game_shell.fullscreen')" />

            <x-game.settings-ground />
        </x-game.settings-card>
    </div>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
</body>
</html>



