@extends('layouts.fullscreen-layout')

@php
    $currentUser = $currentUser ?? null;
    $isAuthenticated = (bool) $currentUser;
@endphp

@push('head')
    @vite('resources/online-quiz/entry.js')
    @include('partials.game-background', ['scope' => 'page'])
    <script nonce="{{ $cspNonce }}">
        window.__ONLINE_QUIZ__ = {
            authToken: @json($wsAuthToken, \App\Support\Json::SCRIPT),
            socketUrl: @json($wsSocketUrl, \App\Support\Json::SCRIPT),
            socketPath: @json($wsSocketPath, \App\Support\Json::SCRIPT),
            tokenRefreshUrl: @json($tokenRefreshUrl, \App\Support\Json::SCRIPT),
            subjectsUrl: @json($subjectsUrl, \App\Support\Json::SCRIPT),
            csrfToken: @json(csrf_token(), \App\Support\Json::SCRIPT),
            isAuthenticated: @json($isAuthenticated),
            username: @json((string) ($currentUser['username'] ?? $currentUser['name'] ?? ''), \App\Support\Json::SCRIPT),
            userId: @json((int) ($currentUser['id'] ?? 0)),
            loginUrl: @json(route('login', ['locale' => app()->getLocale()]), \App\Support\Json::SCRIPT),
            homeUrl: @json($homeUrl, \App\Support\Json::SCRIPT),
            roomUrl: @json($roomUrl, \App\Support\Json::SCRIPT),
            hostUrl: @json($hostUrl, \App\Support\Json::SCRIPT),
            backUrl: @json($backUrl, \App\Support\Json::SCRIPT),
            joinPin: @json($joinPin, \App\Support\Json::SCRIPT),
            prefillSubjectId: @json($prefillSubjectId),
            minQuestions: @json($minQuestions),
            soundBaseUrl: @json(rtrim(asset('assets/online-quiz/sounds'), '/').'/', \App\Support\Json::SCRIPT),
            avatarOptions: @json($avatarOptions, \App\Support\Json::SCRIPT),
            themePresets: @json($themePresets ?? [], \App\Support\Json::SCRIPT),
            showHostPanel: @json($hostOnly),
            showJoinPanel: @json($joinOnly),
            bootError: @json($bootError, \App\Support\Json::SCRIPT),
            translations: @json(\Illuminate\Support\Facades\Lang::get('online-quiz.js'), \App\Support\Json::SCRIPT),
        };
    </script>
@endpush

@section('content')
    <main class="{{ $joinOnly ? 'oq-join-page-main' : 'oq-host-page-main' }}">
        <div class="{{ $joinOnly ? 'oq-join-page-wrap' : 'oq-host-page-wrap' }}">
            <div class="space-y-6 online-quiz-app" id="oqAppShell">
                <h1 class="sr-only">
                    {{ $joinOnly ? __('online-quiz.live.join_page_title') : __('online-quiz.live.page_title') }}
                </h1>
                <p class="sr-only" id="oqRoomExpiryLive" role="status" aria-live="polite" aria-atomic="true"></p>

                {{-- Cloned by script.js for the markup it builds at runtime, so the
                     dynamic nodes use the same icon set as the server-rendered UI. --}}
                <template data-icon-template="toast-success"><x-menu.icon name="check" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="toast-info"><x-menu.icon name="info" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="toast-error"><x-menu.icon name="warning" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="toast-close"><x-menu.icon name="x" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="toast-warning"><x-menu.icon name="hourglass" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="keep-open"><x-menu.icon name="clock" class="h-4 w-4" aria-hidden="true" /></template>
                <template data-icon-template="avatar-check"><x-menu.icon name="check" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="avatar-edit"><x-menu.icon name="edit" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="kick"><x-menu.icon name="user-minus" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="board-participants"><x-menu.icon name="users" class="oq-icon oq-board-icon" aria-hidden="true" /></template>
                <template data-icon-template="board-leaderboard"><x-menu.icon name="trophy" class="oq-icon oq-board-icon is-leaderboard" aria-hidden="true" /></template>
                <template data-icon-template="board-expand"><x-menu.icon name="plus" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="board-collapse"><x-menu.icon name="minus" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="rank-1"><x-menu.icon name="crown" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="rank-2"><x-menu.icon name="trophy" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="rank-3"><x-menu.icon name="ranking-star" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="top5-star"><x-menu.icon name="sparkles" class="oq-icon oq-top5-name-star" aria-hidden="true" /></template>
                <template data-icon-template="answer-timeout"><x-menu.icon name="clock" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="answer-correct"><x-menu.icon name="check" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="answer-wrong"><x-menu.icon name="x" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="next"><x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" /></template>
                <template data-icon-template="media"><x-menu.icon name="image" class="h-4 w-4" aria-hidden="true" /></template>
                <template data-icon-template="leave"><x-menu.icon name="logout" class="h-4 w-4" aria-hidden="true" /></template>
                <template data-icon-template="finish-session"><x-menu.icon name="logout" class="h-4 w-4" aria-hidden="true" /></template>
                <template data-icon-template="finish-game"><x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" /></template>
                <template data-icon-template="pin-verify"><x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" /></template>
                <template data-icon-template="pin-checking"><x-menu.icon name="refresh" class="h-4 w-4 oq-spin" aria-hidden="true" /></template>
                <template data-icon-template="copy"><x-menu.icon name="copy" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="copied"><x-menu.icon name="check" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="empty-participants"><x-menu.icon name="users" class="oq-icon" aria-hidden="true" /></template>
                <template data-icon-template="empty-waiting"><x-menu.icon name="clock" class="oq-icon" aria-hidden="true" /></template>

                <x-games.play-topbar id="oqPageHeader" :brand-href="$backUrl">
                    <x-slot:start>
                        <a
                            href="{{ $backUrl }}"
                            class="game-play-topbar__action"
                            aria-label="{{ __('online-quiz.live.back_to_games') }}"
                            title="{{ __('online-quiz.live.back_to_games') }}"
                        >
                            <x-menu.icon name="chevron-left" aria-hidden="true" />
                        </a>
                    </x-slot:start>
                    <x-slot:end>
                        <span class="oq-conn" id="oqConnState" role="status">{{ __('online-quiz.live.connection_loading') }}</span>
                    </x-slot:end>
                </x-games.play-topbar>

                <section class="oq-surface oq-page-card">
                    <div class="oq-live-page">
                        <section class="oq-lobby" id="oqLobby">
                        <div class="oq-hero">
                            <div class="oq-hero-copy">
                                <span class="oq-hero-kicker">{{ $joinOnly ? __('online-quiz.live.join_title') : __('online-quiz.live.host_title') }}</span>
                                <h2>{{ $joinOnly ? __('online-quiz.live.join_page_title') : __('online-quiz.live.page_title') }}</h2>
                                <p>{{ $joinOnly ? __('online-quiz.live.join_page_description') : __('online-quiz.live.page_description') }}</p>
                            </div>
                        </div>

                    @if ($bootError !== '')
                        <div class="oq-static-alert oq-static-alert--error">
                            <x-menu.icon name="warning" class="oq-static-alert__icon" aria-hidden="true" />
                            <span>{{ $bootError }}</span>
                        </div>
                    @endif

                    <div class="oq-lobby-grid is-single">
                        @if ($hostOnly)
                            <article class="oq-pane oq-pane--host">
                                @unless ($isAuthenticated)
                                    <div class="oq-auth-note">
                                        <span>
                                            <x-menu.icon name="lock" class="oq-icon" aria-hidden="true" />
                                            {{ __('online-quiz.live.auth_required') }}
                                        </span>
                                        <a href="{{ route('login', ['locale' => app()->getLocale()]) }}">{{ __('auth.sign_in') }}</a>
                                    </div>
                                @endunless

                                @unless ($isAuthenticated)
                                    <label>
                                        <span><x-menu.icon name="user-profile" class="oq-icon" aria-hidden="true" /> {{ __('online-quiz.live.host_name') }}</span>
                                        <input
                                            id="oqHostName"
                                            type="text"
                                            class="ym-disable-keys"
                                            maxlength="24"
                                            placeholder="{{ __('online-quiz.live.host_name_placeholder') }}"
                                            value=""
                                        >
                                    </label>
                                @endunless

                                <label>
                                    <span><x-menu.icon name="layer-group" class="oq-icon" aria-hidden="true" /> {{ __('online-quiz.live.host_subject') }}</span>
                                    <input
                                        id="oqHostSubjectSearch"
                                        type="search"
                                        autocomplete="off"
                                        class="oq-subject-search"
                                        placeholder="{{ __('online-quiz.live.host_subject_search_placeholder') }}"
                                        aria-controls="oqHostSubject"
                                    >
                                    <select id="oqHostSubject">
                                        <option value="">{{ __('online-quiz.live.host_subject_placeholder') }}</option>
                                    </select>
                                    <small id="oqHostSubjectHint" class="oq-subject-hint" hidden></small>
                                </label>

                                <button id="oqCreateRoomBtn" class="oq-btn oq-btn-primary" type="button">
                                    <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                                    <span>{{ __('online-quiz.live.host_create') }}</span>
                                </button>

                                <div class="oq-pane-links">
                                    @if ($isAuthenticated)
                                        <a href="{{ $manageUrl }}" class="oq-text-link">
                                            {{ __('online-quiz.live.manage_subjects') }}
                                        </a>
                                    @endif

                                    <a href="{{ $roomUrl }}" class="oq-text-link">
                                        {{ __('online-quiz.live.open_join_page') }}
                                    </a>
                                </div>
                            </article>
                        @endif

                        @if ($joinOnly)
                            <article class="oq-pane oq-pane--join">
                                <div id="oqJoinStep1" class="oq-join-step-panel">
                                    <div class="oq-join-step-head">
                                        <span class="oq-step-badge">{{ __('online-quiz.live.join_step_pin') }}</span>
                                        <strong>{{ __('online-quiz.live.join_step_pin_title') }}</strong>
                                    </div>

                                    <label>
                                        <span><x-menu.icon name="hashtag" class="oq-icon" aria-hidden="true" /> {{ __('online-quiz.live.join_pin') }}</span>
                                        <input
                                            id="oqJoinPin"
                                            type="text"
                                            inputmode="numeric"
                                            maxlength="6"
                                            placeholder="{{ __('online-quiz.live.join_pin_placeholder') }}"
                                            value="{{ $joinPin }}"
                                        >
                                    </label>

                                    <div class="oq-join-actions oq-join-actions-step1">
                                        <button id="oqPinNextBtn" class="oq-btn oq-btn-primary oq-join-submit" type="button">
                                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                            <span>{{ __('online-quiz.live.join_pin_submit') }}</span>
                                        </button>

                                        <button id="oqScanBtn" class="oq-btn oq-btn-ghost oq-join-side-btn" type="button" title="{{ __('online-quiz.live.join_scan') }}">
                                            <x-menu.icon name="qr-code" class="h-4 w-4" aria-hidden="true" />
                                            <span>{{ __('online-quiz.live.join_scan') }}</span>
                                        </button>
                                    </div>

                                    <div class="oq-scan hidden" id="oqScanPanel">
                                        <video id="oqScanVideo" playsinline muted></video>
                                        <div class="oq-scan-actions">
                                            <span id="oqScanStatus">{{ __('online-quiz.live.join_scan_status') }}</span>
                                            <button id="oqScanStopBtn" class="oq-btn oq-btn-ghost" type="button">
                                                <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                                                <span>{{ __('online-quiz.live.join_scan_close') }}</span>
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <div id="oqJoinStep2" class="oq-join-step-panel hidden">
                                    <div class="oq-join-step-head">
                                        <span class="oq-step-badge">{{ __('online-quiz.live.join_step_profile') }}</span>
                                        <strong>{{ __('online-quiz.live.join_step_profile_title') }}</strong>
                                    </div>

                                    <div class="oq-join-verified hidden" id="oqJoinVerified"></div>

                                    <label>
                                        <span><x-menu.icon name="user-profile" class="oq-icon" aria-hidden="true" /> {{ __('online-quiz.live.join_name') }}</span>
                                        <input id="oqPlayerName" type="text" class="ym-disable-keys" minlength="1" maxlength="24" placeholder="{{ __('online-quiz.live.join_name_placeholder') }}">
                                        <small class="oq-field-note hidden" id="oqJoinNameHint" aria-live="polite">{{ __('online-quiz.live.join_name_hint') }}</small>
                                    </label>

                                    <div class="oq-avatar-group">
                                        <span class="oq-avatar-title">{{ __('online-quiz.live.join_avatar') }}</span>
                                        <div class="oq-avatar-grid" id="oqAvatarGrid"></div>
                                    </div>

                                    <div class="oq-join-actions oq-join-actions-step2">
                                        <button id="oqJoinRoomBtn" class="oq-btn oq-btn-primary oq-join-submit" type="button">
                                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                            <span>{{ __('online-quiz.live.join_submit') }}</span>
                                        </button>

                                        <button id="oqJoinBackBtn" class="oq-btn oq-btn-ghost oq-join-side-btn" type="button" title="{{ __('online-quiz.live.join_back') }}">
                                            <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                                            <span>{{ __('online-quiz.live.join_back') }}</span>
                                        </button>
                                    </div>
                                </div>

                                <div class="oq-pane-links">
                                    <a href="{{ $hostUrl }}" class="oq-text-link">
                                        {{ __('online-quiz.live.open_host_page') }}
                                    </a>

                                    @if ($isAuthenticated)
                                        <a href="{{ $manageUrl }}" class="oq-text-link">
                                            {{ __('online-quiz.live.manage_subjects') }}
                                        </a>
                                    @endif
                                </div>
                            </article>
                        @endif
                    </div>

                    <div class="oq-alert hidden" id="oqLobbyAlert" role="status" aria-live="polite"></div>
                </section>

                <section class="oq-room hidden" id="oqRoom">
                    <div class="oq-room-top">
                        <div class="oq-room-left">
                            <h2 id="oqSubjectName">{{ __('online-quiz.live.host_subject') }}</h2>
                            <p id="oqRoomStatus">{{ __('online-quiz.live.connection_loading') }}</p>
                        </div>

                        <a href="{{ $homeUrl }}" class="oq-room-logo" aria-label="EduGames.uz">
                            <img
                                src="{{ asset('images/logo/logo-horizontal-b.svg') }}"
                                alt="EduGames.uz"
                                class="oq-room-logo-light"
                                width="2204"
                                height="355"
                            >
                            <img
                                src="{{ asset('images/logo/logo-horizontal-w.svg') }}"
                                alt=""
                                aria-hidden="true"
                                class="oq-room-logo-dark"
                                width="2204"
                                height="355"
                            >
                        </a>

                        <div class="oq-room-right">
                            <div class="oq-room-flow-actions">
                                <button
                                    id="oqTopStartBtn"
                                    class="oq-btn oq-btn-primary oq-btn-start hidden"
                                    type="button"
                                    aria-label="{{ __('online-quiz.live.room_start') }}"
                                >
                                    <x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />
                                    <span>{{ __('online-quiz.live.room_start') }}</span>
                                </button>

                                <button
                                    id="oqTopNextBtn"
                                    class="oq-btn oq-btn-secondary hidden"
                                    type="button"
                                    aria-label="{{ __('online-quiz.live.room_next') }}"
                                >
                                    <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                    <span>{{ __('online-quiz.live.room_next') }}</span>
                                </button>

                                <button
                                    id="oqTopMediaBtn"
                                    class="oq-btn oq-btn-secondary hidden"
                                    type="button"
                                    aria-label="{{ __('online-quiz.live.room_show_media') }}"
                                >
                                    <x-menu.icon name="image" class="h-4 w-4" aria-hidden="true" />
                                    <span>{{ __('online-quiz.live.room_show_media') }}</span>
                                </button>
                            </div>

                            <button
                                id="oqSettingsBtn"
                                class="oq-btn oq-btn-ghost oq-btn-icon"
                                type="button"
                                data-oq-settings
                                aria-haspopup="dialog"
                                aria-label="{{ __('online-quiz.live.settings_title') }}"
                                title="{{ __('online-quiz.live.settings_title') }}"
                            >
                                <x-menu.icon name="settings" class="h-5 w-5" aria-hidden="true" />
                            </button>

                            <button
                                class="oq-btn oq-btn-secondary hidden"
                                type="button"
                                data-replay-room
                                aria-label="{{ __('online-quiz.live.room_replay') }}"
                            >
                                <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                                <span>{{ __('online-quiz.live.room_replay') }}</span>
                            </button>

                            <button
                                id="oqLeaveBtn"
                                class="oq-btn oq-btn-danger"
                                type="button"
                                aria-label="{{ __('online-quiz.live.room_leave') }}"
                            >
                                <x-menu.icon name="logout" class="h-4 w-4" aria-hidden="true" />
                                <span>{{ __('online-quiz.live.room_leave') }}</span>
                            </button>
                        </div>
                    </div>

                    <span id="oqRoomPin" class="hidden" aria-hidden="true">000000</span>
                    <span id="oqTimer" class="hidden" aria-hidden="true">00</span>
                    <div class="oq-player-timer-bar hidden" id="oqPlayerTimerBar" aria-hidden="true">
                        <span id="oqPlayerTimerFill"></span>
                    </div>

                    <div class="oq-room-body" id="oqRoomBody">
                        <div class="oq-stage" id="oqStage">
                            <div class="oq-stage-head" id="oqStageHead">
                                <span id="oqQuestionProgress"></span>
                                <span id="oqRoleBadge"></span>
                            </div>

                            <div class="oq-question-card" id="oqQuestionCard">
                                <div class="oq-timer-circle hidden" id="oqTimerCircle" aria-hidden="true">
                                    <span id="oqTimerCircleValue">00</span>
                                </div>

                                <div class="oq-waiting-panel hidden" id="oqWaitingPanel">
                                    <span class="oq-waiting-badge" id="oqWaitingBadge">{{ __('online-quiz.manage.ready') }}</span>
                                    <h3 class="oq-waiting-title" id="oqWaitingTitle">{{ __('online-quiz.live.room_waiting_title') }}</h3>
                                    <p class="oq-waiting-note" id="oqWaitingNote">{{ __('online-quiz.live.room_waiting_note') }}</p>

                                    <div class="oq-waiting-grid">
                                        <div class="oq-waiting-join-card">
                                            <div class="oq-waiting-join-copy">
                                                <span>{{ __('online-quiz.live.room_waiting_join_label') }}</span>
                                                <strong>{{ parse_url($roomUrl, PHP_URL_HOST) ?: 'edugames.uz' }}</strong>
                                                <span>{{ __('online-quiz.live.room_waiting_join_alt') }}</span>
                                            </div>

                                            <div class="oq-waiting-pin-card">
                                                <span>{{ __('online-quiz.live.room_game_pin') }}</span>
                                                <strong id="oqWaitingPin"></strong>
                                                <small class="oq-waiting-pin-help">
                                                    <span id="oqWaitingRoomUrl">{{ $roomUrl }}</span>
                                                </small>
                                            </div>
                                        </div>

                                        <button
                                            type="button"
                                            class="oq-waiting-qr-card"
                                            id="oqWaitingQrWrap"
                                            aria-haspopup="dialog"
                                            aria-label="{{ __('online-quiz.live.qr_open') }}"
                                            title="{{ __('online-quiz.live.qr_open') }}"
                                        >
                                            <div id="oqWaitingQrLegacy" class="hidden" aria-hidden="true"></div>
                                            <canvas id="oqWaitingQrCanvas" width="280" height="280" aria-hidden="true"></canvas>
                                        </button>
                                    </div>

                                    <div class="oq-waiting-participants hidden" id="oqWaitingParticipants" data-player-lobby-grid aria-live="polite"></div>
                                </div>

                                <div class="oq-distribution-strip hidden" id="oqDistributionStrip" aria-live="polite"></div>

                                <div class="oq-question-media hidden" id="oqQuestionMediaWrap">
                                    <img id="oqQuestionMedia" src="" alt="{{ __('online-quiz.live.question_media_alt') }}">
                                </div>
                                <p class="oq-question-media-unavailable hidden" id="oqQuestionMediaUnavailable" role="status">{{ __('uploads.image_unavailable') }}</p>
                                <h3 id="oqQuestionText">{{ __('online-quiz.live.room_question_fallback') }}</h3>
                                <p id="oqPlayerHint" class="hidden">{{ __('online-quiz.live.room_joining_help') }}</p>

                                <div class="oq-options" id="oqOptions">
                                    <button type="button" class="oq-option" data-option="0">
                                        <span class="oq-option-key">A</span>
                                        <span class="oq-option-text">A</span>
                                    </button>
                                    <button type="button" class="oq-option" data-option="1">
                                        <span class="oq-option-key">B</span>
                                        <span class="oq-option-text">B</span>
                                    </button>
                                    <button type="button" class="oq-option" data-option="2">
                                        <span class="oq-option-key">C</span>
                                        <span class="oq-option-text">C</span>
                                    </button>
                                    <button type="button" class="oq-option" data-option="3">
                                        <span class="oq-option-key">D</span>
                                        <span class="oq-option-text">D</span>
                                    </button>
                                </div>

                                <div class="oq-answer-wait hidden" id="oqAnswerWait" aria-live="polite">
                                    <div class="oq-answer-wait-spinner" aria-hidden="true"></div>
                                    <div class="oq-answer-wait-copy">
                                        <strong id="oqAnswerWaitTitle">{{ __('online-quiz.js.answers_waiting_title') }}</strong>
                                        <p id="oqAnswerWaitText">{{ __('online-quiz.js.answers_waiting_subtitle') }}</p>
                                    </div>
                                </div>

                                <div class="oq-result hidden" id="oqQuestionResult"></div>
                            </div>
                        </div>

                        <aside class="oq-board" id="oqBoard">
                            <div class="oq-board-head">
                                <div class="oq-board-head-main">
                                    <h4 id="oqBoardTitle">
                                        <x-menu.icon name="users" class="oq-icon oq-board-icon" aria-hidden="true" />
                                        {{ __('online-quiz.live.room_players_title') }}
                                    </h4>
                                    <span id="oqPlayersCount">{{ __('online-quiz.live.room_players_count', ['count' => 0]) }}</span>
                                </div>

                                <button id="oqBoardToggleBtn" class="oq-board-toggle" type="button" aria-expanded="true" aria-controls="oqPlayers">
                                    <x-menu.icon name="minus" class="oq-icon" aria-hidden="true" />
                                </button>
                            </div>

                            <div class="oq-players" id="oqPlayers"></div>
                        </aside>
                    </div>

                    <div class="oq-room-actions">
                        <button id="oqStartBtn" class="oq-btn oq-btn-primary oq-btn-start hidden" type="button">
                            <x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ __('online-quiz.live.room_start') }}</span>
                        </button>

                        <button id="oqNextBtn" class="oq-btn oq-btn-secondary hidden" type="button">
                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ __('online-quiz.live.room_next') }}</span>
                        </button>

                        <button id="oqMediaBtn" class="oq-btn oq-btn-ghost hidden" type="button">
                            <x-menu.icon name="image" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ __('online-quiz.live.room_show_media') }}</span>
                        </button>
                    </div>

                    <div class="oq-alert hidden" id="oqRoomAlert" role="status" aria-live="polite"></div>
                    <div class="oq-expiry hidden" id="oqRoomExpiry"></div>

                    <div class="oq-final hidden" id="oqFinal">
                        <div class="oq-final-main">
                            <div class="oq-final-intro">
                                <div class="oq-final-emoji">
                                    <x-menu.icon name="trophy" class="oq-icon" aria-hidden="true" />
                                </div>
                                <div class="oq-final-copy">
                                    <h3>{{ __('online-quiz.live.room_final_title') }}</h3>
                                    <p class="oq-final-reason hidden" id="oqFinalReason"></p>
                                    <p class="oq-final-suspense hidden" id="oqFinalSuspense"></p>
                                    <p class="oq-final-winnerline hidden" id="oqWinnerText">-</p>
                                </div>
                            </div>

                            <div class="oq-final-feedback hidden" id="oqFinalFeedback"></div>
                            <div id="oqPodium"></div>
                            <div class="oq-final-actions">
                                <button class="oq-btn oq-btn-secondary hidden" type="button" data-replay-room>
                                    <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                                    <span>{{ __('online-quiz.live.room_replay') }}</span>
                                </button>

                                <button id="oqFinalCloseBtn" class="oq-btn oq-btn-primary" type="button">
                                    <x-menu.icon name="home-solid" class="h-4 w-4" aria-hidden="true" />
                                    <span>{{ __('online-quiz.live.room_final_close') }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </section>
            </div>

            <canvas id="oqConfettiCanvas"></canvas>

            <div class="oq-modal hidden" id="oqTop5Modal" aria-hidden="true">
                <div class="oq-modal-overlay"></div>
                <div class="oq-modal-card oq-top5-card" id="oqTop5Wrap" role="dialog" aria-modal="true" aria-labelledby="oqTop5Title" tabindex="-1">
                    <div class="oq-top5-head">
                        <div class="oq-top5-head-main">
                            <strong id="oqTop5Title">{{ __('online-quiz.live.room_top5_title') }}</strong>
                            <span id="oqTop5Meta">{{ __('online-quiz.live.room_top5_meta') }}</span>
                        </div>

                        <div class="oq-top5-head-side">
                            <div class="oq-top5-ring" id="oqTop5Ring" aria-hidden="true">
                                <span id="oqTop5RingText">5</span>
                            </div>
                        </div>
                    </div>

                    <div class="oq-top5-progress"><span id="oqTop5Progress"></span></div>
                    <div class="oq-top5-list" id="oqTop5List"></div>

                    <div class="oq-top5-actions">
                        <button id="oqTop5NextBtn" class="oq-btn oq-btn-primary oq-top5-next hidden" type="button">
                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ __('online-quiz.live.room_next') }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <div class="oq-modal oq-settings-modal hidden" id="oqSettingsModal" aria-hidden="true">
                <div class="oq-modal-overlay" data-close-settings aria-hidden="true"></div>
                <div class="oq-modal-card oq-settings-card" role="dialog" aria-modal="true" aria-labelledby="oqSettingsTitle" tabindex="-1">
                    <div class="oq-modal-head">
                        <h3 id="oqSettingsTitle">
                            <x-menu.icon name="settings" aria-hidden="true" />
                            {{ __('online-quiz.live.settings_title') }}
                        </h3>
                        <button id="oqSettingsCloseBtn" type="button" data-close-settings aria-label="{{ __('online-quiz.live.settings_close') }}">
                            <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </div>

                    <div class="oq-settings-grid">
                        <p class="oq-settings-note">{{ __('online-quiz.live.settings_local_note') }}</p>
                        @if ($isAuthenticated)
                            <p class="oq-settings-note">{{ __('online-quiz.live.settings_room_note') }}</p>
                        @endif
                        <label class="oq-setting-row">
                            <span><x-menu.icon name="volume-off" class="oq-setting-icon" aria-hidden="true" />{{ __('online-quiz.live.settings_mute') }}</span>
                            <input id="oqMuteToggle" type="checkbox">
                        </label>

                        <label class="oq-setting-row is-volume">
                            <span><x-menu.icon name="volume-high" class="oq-setting-icon" aria-hidden="true" />{{ __('online-quiz.live.settings_volume') }}</span>
                            <div class="oq-volume-wrap">
                                <button id="oqVolumeDownBtn" type="button" aria-label="{{ __('online-quiz.live.volume_down') }}" title="{{ __('online-quiz.live.volume_down') }}">
                                    <x-menu.icon name="minus" class="h-4 w-4" aria-hidden="true" />
                                </button>
                                <input id="oqVolumeRange" type="range" min="0" max="100" step="1" value="80" aria-label="{{ __('online-quiz.live.settings_volume') }}">
                                <strong id="oqVolumeValue"></strong>
                                <button id="oqVolumeUpBtn" type="button" aria-label="{{ __('online-quiz.live.volume_up') }}" title="{{ __('online-quiz.live.volume_up') }}">
                                    <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                                </button>
                            </div>
                        </label>

                        <label class="oq-setting-row">
                            <span><x-menu.icon name="device-mobile" class="oq-setting-icon" aria-hidden="true" />{{ __('online-quiz.live.settings_show_questions') }}</span>
                            <input id="oqShowQuestionsToggle" type="checkbox">
                        </label>

                        <div class="oq-setting-row is-room-theme" id="oqSettingsThemeSection">
                            <div class="oq-setting-copy">
                                <span><x-menu.icon name="shapes" class="oq-setting-icon" aria-hidden="true" />{{ __('online-quiz.manage.theme_title') }}</span>
                                <small id="oqSettingsThemeBadge">{{ __('online-quiz.manage.theme_color_badge') }}</small>
                            </div>

                            <div class="oq-theme-preview oq-theme-preview--compact" id="oqSettingsThemePreview" aria-hidden="true">
                                <div class="oq-theme-preview-swatches">
                                    <span class="is-surface"></span>
                                    <span class="is-accent"></span>
                                    <span class="is-panel"></span>
                                </div>
                            </div>

                            <div class="oq-theme-grid">
                                @foreach (($themePresets ?? []) as $preset)
                                    <button
                                        type="button"
                                        class="oq-theme-option"
                                        data-room-theme-preset="{{ $preset['id'] }}"
                                        style="--oq-theme-bg: {{ $preset['background_color'] }}; --oq-theme-accent: {{ $preset['accent_color'] }}; --oq-theme-surface: {{ $preset['surface_color'] }};"
                                    >
                                        <span class="oq-theme-option-preview" aria-hidden="true"></span>
                                        <strong>{{ $preset['label'] ?? ucfirst($preset['id']) }}</strong>
                                    </button>
                                @endforeach
                            </div>

                            <label class="oq-theme-toggle oq-theme-toggle--compact">
                                <input id="oqSettingsCoverToggle" type="checkbox">
                                <span>
                                    <strong>{{ __('online-quiz.manage.theme_use_cover_image') }}</strong>
                                </span>
                            </label>
                        </div>
                    </div>

                    <div class="oq-settings-actions">
                        <div class="oq-alert hidden" id="oqSettingsAlert" role="alert" aria-live="assertive"></div>
                        <button id="oqSettingsCancelBtn" class="oq-btn oq-btn-ghost" type="button" data-discard-settings>
                            {{ __('online-quiz.live.settings_cancel') }}
                        </button>
                        <button id="oqSettingsSaveBtn" class="oq-btn oq-btn-primary" type="button">
                            {{ __('online-quiz.live.settings_save') }}
                        </button>
                    </div>
                </div>
            </div>

            <div class="oq-modal hidden" id="oqCreateConfirmModal" aria-hidden="true">
                <div class="oq-modal-overlay" aria-hidden="true"></div>
                <div class="oq-modal-card" role="dialog" aria-modal="true" aria-labelledby="oqCreateConfirmTitle" tabindex="-1">
                    <div class="oq-modal-head">
                        <h3 id="oqCreateConfirmTitle">{{ __('online-quiz.live.create_confirm_title') }}</h3>
                        <button id="oqCreateConfirmCloseBtn" type="button" aria-label="{{ __('online-quiz.live.settings_close') }}">
                            <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </div>
                    <p id="oqCreateConfirmText">{{ __('online-quiz.live.create_confirm_body') }}</p>
                    <div class="oq-settings-actions">
                        <button id="oqCreateConfirmCancel" class="oq-btn oq-btn-ghost" type="button">{{ __('online-quiz.live.settings_cancel') }}</button>
                        <button id="oqCreateConfirmAccept" class="oq-btn oq-btn-primary" type="button">{{ __('online-quiz.live.create_confirm_accept') }}</button>
                    </div>
                </div>
            </div>

            <div class="oq-modal hidden" id="oqSettingsDiscardModal" aria-hidden="true">
                <div class="oq-modal-overlay" aria-hidden="true"></div>
                <div class="oq-modal-card" role="dialog" aria-modal="true" aria-labelledby="oqSettingsDiscardTitle" tabindex="-1">
                    <div class="oq-modal-head">
                        <h3 id="oqSettingsDiscardTitle">{{ __('online-quiz.live.settings_discard_title') }}</h3>
                        <button id="oqSettingsDiscardCloseBtn" type="button" aria-label="{{ __('online-quiz.live.settings_close') }}">
                            <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </div>
                    <p>{{ __('online-quiz.live.settings_discard_body') }}</p>
                    <div class="oq-settings-actions">
                        <button id="oqSettingsDiscardContinue" class="oq-btn oq-btn-ghost" type="button">{{ __('online-quiz.live.settings_discard_continue') }}</button>
                        <button id="oqSettingsDiscardAccept" class="oq-btn oq-btn-primary" type="button">{{ __('online-quiz.live.settings_discard_accept') }}</button>
                    </div>
                </div>
            </div>

            <div class="oq-modal hidden" id="oqAvatarModal" aria-hidden="true">
                <div class="oq-modal-overlay" aria-hidden="true"></div>
                <div class="oq-modal-card oq-avatar-modal-card" role="dialog" aria-modal="true" aria-labelledby="oqAvatarModalTitle" tabindex="-1">
                    <div class="oq-modal-head">
                        <h3 id="oqAvatarModalTitle">{{ __('online-quiz.live.waiting_avatar_action') }}</h3>
                        <button id="oqAvatarModalCloseBtn" type="button" data-close-avatar-modal aria-label="{{ __('online-quiz.live.settings_close') }}">
                            <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </div>

                    <div class="oq-waiting-avatar-picker oq-waiting-avatar-picker--modal" id="oqAvatarModalGrid"></div>
                </div>
            </div>

            <div class="oq-modal hidden" id="oqMediaModal" aria-hidden="true">
                <div class="oq-modal-overlay" aria-hidden="true"></div>
                <div class="oq-modal-card oq-media-card" role="dialog" aria-modal="true" aria-labelledby="oqMediaTitle" tabindex="-1">
                    <div class="oq-modal-head">
                        <h3 id="oqMediaTitle">{{ __('online-quiz.live.room_show_media') }}</h3>
                        <button type="button" data-close-media aria-label="{{ __('online-quiz.live.settings_close') }}">
                            <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </div>

                    <div class="oq-media-body">
                        <img id="oqMediaImage" src="" alt="{{ __('online-quiz.live.question_media_alt') }}">
                    </div>
                </div>
            </div>

            <div class="oq-modal hidden" id="oqEndConfirmModal" aria-hidden="true">
                <div class="oq-modal-overlay" aria-hidden="true"></div>
                <div class="oq-modal-card oq-end-confirm-card" role="alertdialog" aria-modal="true" aria-labelledby="oqEndConfirmTitle" aria-describedby="oqEndConfirmText" tabindex="-1">
                    <div class="oq-modal-head">
                        <h3 id="oqEndConfirmTitle">{{ __('online-quiz.live.end_title') }}</h3>
                        <button id="oqEndConfirmCloseBtn" type="button" data-close-end-confirm aria-label="{{ __('online-quiz.live.settings_close') }}">
                            <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </div>

                    <p class="oq-end-confirm-text" id="oqEndConfirmText">{{ __('online-quiz.live.end_text') }}</p>

                    <div class="oq-end-confirm-actions">
                        <button id="oqEndConfirmCancelBtn" class="oq-btn oq-btn-ghost" type="button" data-close-end-confirm>
                            {{ __('online-quiz.live.end_cancel') }}
                        </button>
                        <button id="oqEndConfirmYesBtn" class="oq-btn oq-btn-danger" type="button">
                            {{ __('online-quiz.live.end_confirm') }}
                        </button>
                    </div>
                </div>
            </div>

            <div class="oq-modal hidden" id="oqKickConfirmModal" aria-hidden="true">
                <div class="oq-modal-overlay" aria-hidden="true"></div>
                <div class="oq-modal-card oq-end-confirm-card oq-kick-confirm-card" role="alertdialog" aria-modal="true" aria-labelledby="oqKickConfirmTitle" aria-describedby="oqKickConfirmText" tabindex="-1">
                    <div class="oq-modal-head">
                        <h3 id="oqKickConfirmTitle">{{ __('online-quiz.live.kick_modal_title') }}</h3>
                        <button id="oqKickConfirmCloseBtn" type="button" data-close-kick-confirm aria-label="{{ __('online-quiz.live.settings_close') }}">
                            <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </div>

                    <p class="oq-end-confirm-text" id="oqKickConfirmText">{{ __('online-quiz.live.kick_confirm') }}</p>

                    <div class="oq-end-confirm-actions">
                        <button id="oqKickConfirmCancelBtn" class="oq-btn oq-btn-ghost" type="button" data-close-kick-confirm>
                            {{ __('online-quiz.live.end_cancel') }}
                        </button>
                        <button id="oqKickConfirmYesBtn" class="oq-btn oq-btn-danger" type="button">
                            {{ __('online-quiz.live.kick_confirm_action') }}
                        </button>
                    </div>
                </div>
            </div>

            <div class="oq-modal hidden" id="oqQrModal" aria-hidden="true">
                <div class="oq-modal-overlay" aria-hidden="true"></div>
                <div class="oq-modal-card oq-qr-card" role="dialog" aria-modal="true" aria-labelledby="oqQrTitle" tabindex="-1">
                    <div class="oq-modal-head">
                        <h3 id="oqQrTitle">{{ __('online-quiz.live.qr_title') }}</h3>
                        <button type="button" data-close-qr aria-label="{{ __('online-quiz.live.settings_close') }}">
                            <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </div>

                    <div id="oqQrLegacy" class="hidden" aria-hidden="true"></div>
                    <canvas id="oqQrCanvas" width="300" height="300"></canvas>
                    <div class="oq-qr-link-row">
                        <input id="oqJoinLink" type="text" readonly aria-label="{{ __('online-quiz.live.join_link_label') }}">
                        <button
                            type="button"
                            class="oq-qr-copy-btn"
                            id="oqQrCopyBtn"
                            title="{{ __('online-quiz.live.copy_link') }}"
                            aria-label="{{ __('online-quiz.live.copy_link') }}"
                        >
                            <x-menu.icon name="copy" class="oq-icon" aria-hidden="true" />
                        </button>
                    </div>
                </div>
            </div>
                </section>
            </div>

            <div class="view-controls is-collapsed" data-oq-view-controls>
                <div class="view-group view-group--primary">
                    <a
                        href="{{ \App\Support\Localization::path('/', app()->getLocale()) }}"
                        class="view-home-btn"
                        aria-label="{{ __('online-quiz.live.home') }}"
                        title="{{ __('online-quiz.live.home') }}"
                    >
                        <x-menu.icon name="home-solid" aria-hidden="true" />
                    </a>
                    <button
                        type="button"
                        class="view-settings-btn"
                        data-oq-view-settings
                        aria-expanded="false"
                        aria-controls="oqViewControlsPanel"
                        aria-label="{{ __('online-quiz.live.view_settings') }}"
                        title="{{ __('online-quiz.live.view_settings') }}"
                    >
                        <x-menu.icon name="settings" aria-hidden="true" />
                    </button>
                </div>

                <div class="view-controls-panel" id="oqViewControlsPanel" data-oq-view-panel aria-hidden="true" hidden>
                    <div class="view-group">
                        <button
                            type="button"
                            class="view-btn"
                            id="oqSoundBtn"
                            data-sound-state="on"
                            aria-pressed="true"
                            aria-label="{{ __('online-quiz.js.sound_on') }}"
                            title="{{ __('online-quiz.js.sound_on') }}"
                        >
                            <x-menu.icon name="volume-high" class="sound-icon sound-icon--on" aria-hidden="true" />
                            <x-menu.icon name="volume-off" class="sound-icon sound-icon--off" aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            class="view-btn"
                            data-oq-settings
                            aria-haspopup="dialog"
                            aria-label="{{ __('online-quiz.live.settings_title') }}"
                            title="{{ __('online-quiz.live.settings_title') }}"
                        >
                            <x-menu.icon name="gauge-high" aria-hidden="true" />
                        </button>
                    </div>

                    <div class="view-group view-group--background" role="group" aria-label="{{ __('game_background.title') }}">
                        @include('partials.game-background-picker', ['tailwind' => true, 'direction' => 'up'])
                    </div>
                </div>
            </div>
        </div>
    </main>
@endsection
