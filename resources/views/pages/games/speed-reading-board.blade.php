@extends('layouts.fullscreen-layout')

@push('head')
    @vite('resources/js/speed-reading.js')
    @include('partials.home-cards-play', ['game' => 'speed_reading'])

    <style nonce="{{ $cspNonce }}">
        :root {
            --sread-scene-day: url('{{ asset('images/games/speed-reading/scene-day.webp') }}');
            --sread-scene-night: url('{{ asset('images/games/speed-reading/scene-night.webp') }}');
        }

        @media (orientation: portrait) {
            :root {
                --sread-scene-day: url('{{ asset('images/games/speed-reading/scene-day-portrait.webp') }}');
                --sread-scene-night: url('{{ asset('images/games/speed-reading/scene-night-portrait.webp') }}');
            }
        }
    </style>
@endpush

@php
    $resultFacts = [
        'accuracy' => ['label' => __('speed_reading.result.accuracy'), 'icon' => 'gauge-high'],
        'words' => ['label' => __('speed_reading.result.words_read'), 'icon' => 'article'],
        'correct' => ['label' => __('speed_reading.result.correct'), 'icon' => 'check'],
        'errors' => ['label' => __('speed_reading.result.errors'), 'icon' => 'x'],
        'time' => ['label' => __('speed_reading.result.elapsed'), 'icon' => 'clock'],
        'reader' => ['label' => __('speed_reading.result.reader'), 'icon' => 'user'],
    ];
@endphp

@section('content')
    <div
        class="sread-board"
        style="--sread-font-scale: 1"
        :style="`--sread-font-scale: ${fontScale}`"
        x-data="speedReadingBoard({
            startUrl: @js($startUrl),
            clockUrl: @js($clockUrl),
            submitUrl: @js($submitUrl),
            hubUrl: @js($hubUrl),
            wordTotal: @js($passage->word_count),
            readAloudState: @js($readAloud),
            speech: @js($readAloudConfig),
            words: @js($readAloudConfig === null ? [] : $words),
            durations: @js($durations),
            soundBase: @js(asset('assets/speed-reading/sound')),
            messages: {
                resultTitle: @js(__('speed_reading.result.title')),
                signInToSave: @js(__('speed_reading.errors.sign_in_to_save')),
                saveFailed: @js(__('speed_reading.errors.save_failed')),
                startFailed: @js(__('speed_reading.errors.start_failed')),
                noWordsMarked: @js(__('speed_reading.errors.no_words_marked')),
                correct: @js(__('speed_reading.board.state_correct')),
                error: @js(__('speed_reading.board.state_error')),
                current: @js(__('speed_reading.board.state_current')),
                speaking: @js(__('speed_reading.board.state_speaking')),
                go: @js(__('speed_reading.board.countdown_go')),
                speechStopped: @js(__('speed_reading.speech.stopped')),
                nothingHeard: @js(__('speed_reading.speech.nothing_heard')),
                nothingHeardLost: @js(__('speed_reading.speech.nothing_heard_lost')),
                reviewOpened: @js(__('speed_reading.speech.review_opened')),
                correctionFailed: @js(__('speed_reading.errors.correction_failed')),
                refusal_mic_denied: @js(__('speed_reading.speech.mic_denied')),
                refusal_mic_blocked_by_policy: @js(__('speed_reading.speech.mic_blocked')),
                refusal_mic_absent: @js(__('speed_reading.speech.mic_absent')),
                refusal_speech_unavailable: @js(__('speed_reading.speech.unavailable')),
                refusal_socket_lost: @js(__('speed_reading.speech.lost')),
                refusal_speak_failed: @js(__('speed_reading.speech.speak_failed')),
                refusal_speech_daily_limit: @js(__('speed_reading.speech.daily_limit')),
                refusal_speech_session_in_use: @js(__('speed_reading.speech.session_in_use')),
                refusal_token_failed: @js(__('speed_reading.speech.token_failed')),
                continueTap: @js(__('speed_reading.speech.continue_tap')),
                continueStop: @js(__('speed_reading.speech.continue_stop')),
                continueRestart: @js(__('speed_reading.speech.continue_restart')),
            },
        })"
        x-bind:data-speech-refusal="refusal !== '' ? refusal : null"
        x-on:beforeunload.window="destroy()"
        x-on:pagehide.window="destroy()"
        x-on:click="if ((busy || saving || unsent) && $event.target.closest('.game-play-topbar__brand')) { $event.preventDefault(); requestExit(); }"
    >
        <x-games.play-topbar :brand-href="$hubUrl" :heading="$passage->title">
            <x-slot:start>
                <button
                    type="button"
                    class="game-play-topbar__action"
                    x-on:click="requestExit()"
                    aria-label="{{ __('speed_reading.actions.back_to_list') }}"
                    title="{{ __('speed_reading.actions.back_to_list') }}"
                >
                    <x-menu.icon name="x" aria-hidden="true" />
                </button>

                <x-games.play-topbar-pill icon="clock" :label="__('speed_reading.board.remaining')">
                    <strong class="sread-timer" :class="lowTime ? 'sread-timer--low' : ''" x-text="remainingLabel">0:00</strong>
                </x-games.play-topbar-pill>

                <x-games.play-topbar-pill class="sread-topbar-wide" icon="check" tone="success" :label="__('speed_reading.board.marked')">
                    <strong x-text="markedCount">0</strong>
                </x-games.play-topbar-pill>

            </x-slot:start>

            <x-slot:end>
                {{-- The microphone pill stands where the errors counter stands down, in this
                     same cell: nothing marks an error while the child reads aloud, and a pill
                     that joined the other cell moved the brand column off centre by more than
                     the topbar's contract allows at 320px. --}}
                <template x-if="capturing">
                    <x-games.play-topbar-pill icon="microphone" tone="danger" :label="__('speed_reading.board.recording')">
                        <span class="sread-recording-dot" aria-hidden="true"></span>
                    </x-games.play-topbar-pill>
                </template>

                {{-- Exactly where the errors counter stands down, and nowhere else: this pill
                     replaces it rather than joining it. Review listens to nothing by design, and
                     a refusal at run open falls the reading back to tap, which stands the counter
                     up again — either way a second pill here pushed the brand 53px off centre
                     at 390px. --}}
                <template x-if="micOff && !capturing && phase === 'running' && readAloudRun">
                    <x-games.play-topbar-pill icon="microphone-off" tone="warning" :label="__('speed_reading.board.recording_off')">
                        <span class="sread-recording-dot sread-recording-dot--off" aria-hidden="true"></span>
                    </x-games.play-topbar-pill>
                </template>

                <x-games.play-topbar-pill
                    icon="x"
                    tone="danger"
                    :label="__('speed_reading.board.errors')"
                    x-cloak
                    x-show="!(phase === 'running' && readAloudRun)"
                >
                    <strong x-text="errorCount">0</strong>
                </x-games.play-topbar-pill>

                <button
                    type="button"
                    class="game-play-topbar__action"
                    x-on:click="shrinkFont()"
                    x-bind:disabled="!canShrinkFont"
                    aria-label="{{ __('speed_reading.board.font_smaller') }}"
                    title="{{ __('speed_reading.board.font_smaller') }}"
                >
                    <x-menu.icon name="magnifying-glass-minus" aria-hidden="true" />
                </button>

                <button
                    type="button"
                    class="game-play-topbar__action"
                    x-on:click="growFont()"
                    x-bind:disabled="!canGrowFont"
                    aria-label="{{ __('speed_reading.board.font_larger') }}"
                    title="{{ __('speed_reading.board.font_larger') }}"
                >
                    <x-menu.icon name="magnifying-glass-plus" aria-hidden="true" />
                </button>

                <button
                    type="button"
                    class="game-play-topbar__action sread-topbar-wide"
                    x-on:click="toggleSound()"
                    aria-label="{{ __('speed_reading.board.sound') }}"
                    title="{{ __('speed_reading.board.sound') }}"
                    x-bind:aria-pressed="soundOn ? 'true' : 'false'"
                >
                    <x-menu.icon name="volume-high" x-show="soundOn" aria-hidden="true" />
                    <x-menu.icon name="volume-off" x-show="!soundOn" x-cloak aria-hidden="true" />
                </button>

                <button
                    type="button"
                    class="game-play-topbar__action sread-topbar-wide"
                    x-on:click="toggleFullscreen()"
                    aria-label="{{ __('speed_reading.board.fullscreen_enter') }}"
                    title="{{ __('speed_reading.board.fullscreen_enter') }}"
                    x-bind:aria-label="isFullscreen ? @js(__('speed_reading.board.fullscreen_exit')) : @js(__('speed_reading.board.fullscreen_enter'))"
                    x-bind:title="isFullscreen ? @js(__('speed_reading.board.fullscreen_exit')) : @js(__('speed_reading.board.fullscreen_enter'))"
                >
                    <x-menu.icon name="fullscreen-enter" x-show="!isFullscreen" aria-hidden="true" />
                    <x-menu.icon name="fullscreen-exit" x-show="isFullscreen" x-cloak aria-hidden="true" />
                </button>
            </x-slot:end>
        </x-games.play-topbar>

        <main class="sread-stage">
            @if ($isGuest)
                <p class="sread-notice">
                    <x-menu.icon name="info" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ __('speed_reading.board.guest_notice') }}
                </p>
            @endif

            <p
                class="sread-notice"
                x-bind:class="messageTone === 'info' ? 'sread-notice--info' : null"
                role="status"
                aria-live="polite"
                x-cloak
                x-show="message !== ''"
                x-text="message"
            ></p>

            <section class="sread-surface" lang="{{ $passage->language }}">
                <div class="sread-text" aria-live="off" x-on:keydown="ignoreHeldKey($event)">
                    @foreach ($paragraphs as $paragraph)
                        <p class="sread-paragraph">
                            @foreach ($paragraph as $token)
                                @if ($token['index'] === null)
                                    <span class="sread-plain">{{ $token['text'] }}</span>
                                @else
                                    <button
                                        type="button"
                                        class="sread-word"
                                        data-sread-index="{{ $token['index'] }}"
                                        :class="{
                                            'sread-word--current': isCurrent({{ $token['index'] }}),
                                            'sread-word--correct': stateOf({{ $token['index'] }}) === 'correct',
                                            'sread-word--error': stateOf({{ $token['index'] }}) === 'error',
                                            'sread-word--speaking': isSpeaking({{ $token['index'] }}),
                                            'sread-word--stopped': isStopped({{ $token['index'] }}),
                                            'sread-word--locked': readAloudRun && ! isTappable({{ $token['index'] }}),
                                        }"
                                        x-bind:disabled="!isTappable({{ $token['index'] }})"
                                        x-bind:aria-current="isCurrent({{ $token['index'] }}) ? 'true' : null"
                                        x-bind:aria-label="wordLabel({{ $token['index'] }}, @js($token['text']))"
                                        x-on:click="mark({{ $token['index'] }})"
                                    >@if ($syllableSplit)@foreach (\App\Services\Reading\UzbekSyllableSplitter::split($token['text']) as $piece)<span class="sread-syllable">{{ $piece }}</span>@endforeach@else{{ $token['text'] }}@endif</button>
                                @endif
                            @endforeach
                        </p>
                    @endforeach
                </div>
            </section>

            <p class="sread-hint" x-cloak x-show="phase === 'running' && !readAloudRun">
                <x-menu.icon name="tap" class="h-4 w-4 shrink-0" aria-hidden="true" />
                {{ __('speed_reading.board.mode_hint') }}
            </p>

            <p class="sread-hint" x-cloak x-show="phase === 'running' && readAloudRun && !micOff">
                <x-menu.icon name="microphone" class="h-4 w-4 shrink-0" aria-hidden="true" />
                {{ __('speed_reading.board.mode_hint_read_aloud') }}
            </p>

        </main>

        <div class="sread-controls">
            <button
                type="button"
                class="sread-button sread-button--brand"
                x-cloak
                x-show="phase !== 'running' && phase !== 'review' && !finishing"
                x-bind:disabled="starting || busy"
                x-on:click="openPrepare()"
            >
                <x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />
                <span x-text="result !== null || markedCount > 0 ? @js(__('speed_reading.board.restart')) : @js(__('speed_reading.board.start'))">{{ __('speed_reading.board.start') }}</span>
            </button>

            <button
                type="button"
                class="sread-button"
                data-sread-result
                hidden
                x-bind:hidden="phase !== 'finished' || (result === null && failure === '') || resultOpen"
                x-on:click="openResult()"
            >
                <x-menu.icon name="trophy" class="h-4 w-4" aria-hidden="true" />
                {{ __('speed_reading.result.title') }}
            </button>

            <button
                type="button"
                class="sread-button sread-button--brand"
                x-cloak
                x-show="phase === 'running' && readAloudRun"
                x-on:click="stopReading()"
            >
                <x-menu.icon name="microphone-off" class="h-4 w-4" aria-hidden="true" />
                {{ __('speed_reading.board.stop_reading') }}
            </button>

            <p class="sread-status" role="status" x-cloak x-show="finishing">
                <x-menu.icon name="hourglass" class="h-4 w-4 shrink-0" aria-hidden="true" />
                <span x-text="finishing ? @js(__('speed_reading.board.finishing')) : ''"></span>
            </p>

            <p class="sread-notice sread-notice--save" role="status" x-cloak x-show="reviewing && saveFailure !== ''">
                <x-menu.icon name="warning" class="h-4 w-4 shrink-0" aria-hidden="true" />
                <span x-text="saveFailure"></span>
            </p>

            <div class="sread-duration sread-review" x-cloak x-show="phase === 'review'" role="group" aria-label="{{ __('speed_reading.board.review_group') }}">
                <button
                    type="button"
                    class="sread-duration__option"
                    x-bind:aria-pressed="isChosenReviewState('correct') ? 'true' : 'false'"
                    x-on:click="chooseReviewState('correct')"
                >
                    <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                    {{ __('speed_reading.board.review_correct') }}
                </button>

                <button
                    type="button"
                    class="sread-duration__option"
                    x-bind:aria-pressed="isChosenReviewState('error') ? 'true' : 'false'"
                    x-on:click="chooseReviewState('error')"
                >
                    <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                    {{ __('speed_reading.board.review_error') }}
                </button>

                <button
                    type="button"
                    class="sread-duration__option"
                    x-bind:aria-pressed="isChosenReviewState('clear') ? 'true' : 'false'"
                    x-on:click="chooseReviewState('clear')"
                >
                    <x-menu.icon name="undo" class="h-4 w-4" aria-hidden="true" />
                    {{ __('speed_reading.board.review_clear') }}
                </button>
            </div>

            <button
                type="button"
                class="sread-button"
                x-cloak
                x-show="phase === 'review'"
                x-bind:disabled="saving"
                x-on:click="cancelReview()"
            >
                <x-menu.icon name="arrow-left" class="h-4 w-4" aria-hidden="true" />
                {{ __('speed_reading.actions.cancel') }}
            </button>

            <button
                type="button"
                class="sread-button sread-button--brand"
                x-cloak
                x-show="phase === 'review'"
                x-bind:disabled="saving || markedCount === 0"
                data-sread-save
                x-on:click="saveReview()"
            >
                <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                {{ __('speed_reading.board.save_marks') }}
            </button>

            <button
                type="button"
                class="sread-button sread-button--error"
                x-cloak
                x-show="phase === 'running' && !readAloudRun"
                x-on:keydown="ignoreHeldKey($event)"
                x-on:click="markError()"
            >
                <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                {{ __('speed_reading.board.mark_error') }}
            </button>

            <button
                type="button"
                class="sread-button sread-button--brand"
                x-cloak
                x-show="phase === 'running' && !readAloudRun"
                x-bind:disabled="saving || markedCount === 0"
                x-on:click="finish()"
            >
                <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                {{ __('speed_reading.board.finish') }}
            </button>
        </div>

        <div class="sread-countdown" :class="countdownGo ? 'sread-countdown--go' : ''" x-cloak x-show="phase === 'countdown'" role="status" aria-live="assertive">
            {{-- Keyed on the value so each number is a new node: a CSS animation only
                 replays when the element it sits on is created again. --}}
            <template x-for="label in [countdownLabel]" :key="label">
                <span class="sread-countdown__value" x-text="label"></span>
            </template>
        </div>

        <div class="sread-countdown sread-countdown--listening" x-cloak x-show="phase === 'opening'" role="status" aria-live="assertive">
            <x-menu.icon name="microphone" class="sread-countdown__icon" aria-hidden="true" />
            <span x-text="phase !== 'opening' ? '' : (readAloudRun ? @js(__('speed_reading.board.connecting')) : @js(__('speed_reading.board.starting')))"></span>
        </div>

        <x-ui.confirm-modal
            open="prepareOpen"
            cancel="cancelPrepare()"
            tone="primary"
            :title="__('speed_reading.board.prepare_title')"
            title-id="speed-reading-prepare-modal-title"
            :subtitle="__('speed_reading.board.prepare_description')"
            initial-focus=".game-setup__option[aria-pressed=true]"
            max-width-class=""
            panel-class="game-setup"
        >
            <div class="game-setup__body">
                <div class="game-setup__hero">
                    <div class="min-w-0">
                        <p class="game-setup__name" lang="{{ $passage->language }}" title="{{ $passage->title }}">{{ $passage->title }}</p>
                        <p class="game-setup__meta">
                            @foreach (array_filter([$languageName, __('speed_reading.list.word_count', ['count' => $passage->word_count]), $passage->gradeBadge() ?? $passage->grade_label]) as $fact)<span class="whitespace-nowrap">{{ $fact }}</span> @endforeach
                        </p>
                    </div>
                    <img class="game-setup__art" src="{{ asset('images/games/setup/reading.svg') }}" alt="" width="1362" height="842" decoding="async">
                </div>

                @if ($readAloud !== \App\Services\Speech\ReadAloudAvailability::ABSENT)
                    <div>
                        <p class="game-setup__label game-setup__label--mode" id="speed-reading-mode-label"><span aria-hidden="true"><x-menu.icon name="book-open" class="h-5 w-5" /></span>{{ __('speed_reading.board.mode') }}</p>
                        <div class="game-setup__options game-setup__options--pair" role="group" aria-labelledby="speed-reading-mode-label">
                            <button
                                type="button"
                                class="game-setup__option"
                                x-bind:aria-pressed="readAloudChosen ? 'false' : 'true'"
                                x-on:click="chooseMode('tap')"
                            >
                                <x-menu.icon name="tap" class="h-5 w-5" aria-hidden="true" />
                                {{ __('speed_reading.board.mode_tap') }}
                            </button>
                            @php($readAloudOpen = $readAloud === \App\Services\Speech\ReadAloudAvailability::OPEN)
                            <button
                                type="button"
                                class="game-setup__option"
                                data-sread-read-aloud="{{ $readAloud }}"
                                @if ($readAloudOpen)
                                    x-bind:aria-pressed="readAloudChosen ? 'true' : 'false'"
                                    x-bind:aria-disabled="micRefusedHere ? 'true' : 'false'"
                                    x-bind:aria-label="micRefusedHere ? @js(__('speed_reading.board.mode_blocked_action')) : null"
                                @else
                                    @if ($readAloud === \App\Services\Speech\ReadAloudAvailability::SPENT) aria-disabled="true" @endif
                                    aria-label="{{ $readAloud === \App\Services\Speech\ReadAloudAvailability::SPENT
                                        ? __('speed_reading.board.mode_spent_action')
                                        : __('speed_reading.board.mode_locked_action') }}"
                                @endif
                                x-on:click="chooseMode('read_aloud')"
                            >
                                <x-menu.icon name="microphone" class="game-setup__mic h-5 w-5" aria-hidden="true" />
                                {{ __('speed_reading.board.mode_read_aloud') }}
                                @unless ($readAloudOpen)
                                    <x-menu.icon name="lock" class="h-4 w-4" aria-hidden="true" />
                                @else
                                    <span x-cloak x-show="micRefusedHere">
                                        <x-menu.icon name="lock" class="h-4 w-4" aria-hidden="true" />
                                    </span>
                                @endunless
                            </button>
                        </div>

                        @if ($readAloudOpen)
                            <p class="game-setup__hint" x-cloak x-show="micRefusedHere">{{ __('speed_reading.board.mode_blocked') }}</p>
                        @endif

                        @if ($readAloud === \App\Services\Speech\ReadAloudAvailability::LOCKED)
                            <p class="game-setup__hint">{{ __('speed_reading.board.mode_locked') }}</p>
                        @elseif ($readAloud === \App\Services\Speech\ReadAloudAvailability::SPENT)
                            <p class="game-setup__hint">{{ __('speed_reading.board.mode_spent') }}</p>
                        @else
                            <p class="game-setup__hint" x-show="! readAloudChosen && ! micRefusedHere">{{ __('speed_reading.board.mode_hint') }}</p>
                            <p class="game-setup__hint" x-cloak x-show="readAloudChosen">{{ __('speed_reading.board.mode_read_aloud_description') }}</p>
                        @endif
                    </div>
                @endif

                <div>
                    <p class="game-setup__label game-setup__label--time" id="speed-reading-duration-label"><span aria-hidden="true"><x-menu.icon name="clock" class="h-5 w-5" /></span>{{ __('speed_reading.board.duration') }}</p>
                    <div class="game-setup__options game-setup__options--time" role="group" aria-labelledby="speed-reading-duration-label">
                        @foreach ($durations as $duration)
                            <button
                                type="button"
                                class="game-setup__option"
                                x-bind:aria-pressed="isChosenDuration({{ $duration }}) ? 'true' : 'false'"
                                x-on:click="chooseDuration({{ $duration }})"
                            >{{ $duration % 60 === 0
                                ? __('speed_reading.board.duration_option', ['count' => intdiv($duration, 60)])
                                : __('speed_reading.board.duration_option_seconds', ['count' => $duration]) }}</button>
                        @endforeach
                    </div>
                </div>

                <div>
                    <p class="game-setup__label game-setup__label--sound" id="speed-reading-sound-label"><span aria-hidden="true"><x-menu.icon name="music" class="h-5 w-5" /></span>{{ __('speed_reading.board.sound') }}</p>
                    <div class="game-setup__options game-setup__options--pair" role="group" aria-labelledby="speed-reading-sound-label">
                        <button
                            type="button"
                            class="game-setup__option"
                            x-bind:aria-pressed="soundOn ? 'true' : 'false'"
                            x-on:click="soundOn || toggleSound()"
                        >
                            <x-menu.icon name="volume-high" class="h-5 w-5" aria-hidden="true" />
                            {{ __('speed_reading.board.sound_on') }}
                        </button>
                        <button
                            type="button"
                            class="game-setup__option"
                            x-bind:aria-pressed="soundOn ? 'false' : 'true'"
                            x-on:click="soundOn && toggleSound()"
                        >
                            <x-menu.icon name="volume-off" class="h-5 w-5" aria-hidden="true" />
                            {{ __('speed_reading.board.sound_off') }}
                        </button>
                    </div>
                </div>

                @unless ($isGuest)
                    <div>
                        <label class="game-setup__label game-setup__label--player" for="speed-reading-reader"><span aria-hidden="true"><x-menu.icon name="user" class="h-5 w-5" /></span>{{ __('speed_reading.board.reader') }}</label>
                        <input
                            id="speed-reading-reader"
                            type="text"
                            class="game-setup__field ym-disable-keys"
                            maxlength="80"
                            autocomplete="off"
                            placeholder="{{ __('speed_reading.board.reader_placeholder') }}"
                            aria-describedby="speed-reading-reader-hint"
                            x-model="readerName"
                        >
                        <p class="game-setup__hint" id="speed-reading-reader-hint">{{ __('speed_reading.board.reader_hint') }}</p>
                    </div>
                @endunless
            </div>

            <x-slot:actions>
                <p class="game-setup__alert" role="status" x-cloak x-show="message !== ''">
                    <x-menu.icon name="warning" class="h-5 w-5" aria-hidden="true" />
                    <span x-text="message"></span>
                </p>
                <button type="button" class="game-setup__cancel" data-modal-cancel x-on:click="cancelPrepare()">
                    {{ __('speed_reading.actions.cancel') }}
                </button>
                <button type="button" class="game-setup__start" x-bind:aria-busy="preparing ? 'true' : null" x-on:click="confirmPrepare()">
                    <x-menu.icon name="play" class="h-5 w-5" aria-hidden="true" />
                    {{ __('speed_reading.board.start') }}
                </button>
            </x-slot:actions>
        </x-ui.confirm-modal>

        <template x-teleport="body">
            <x-game.result-window
                id="speedReadingResult"
                class="sread-result"
                :eyebrow="__('game_shell.result_over')"
                :score="__('speed_reading.result.wcpm')"
                :facts="$resultFacts"
                :detail-label="__('speed_reading.result.about')"
                :close-label="__('game_shell.settings_close')"
                x-init="bindResult($el)"
                x-effect="syncResult($el)"
            >
                <x-slot:detail>
                    <p class="sread-result__line sread-result__line--warning" data-sread-line="failure" role="status" hidden x-bind:hidden="! resultLines.failure">
                        <x-menu.icon name="warning" aria-hidden="true" />
                        <span x-text="message"></span>
                    </p>
                    <p class="sread-result__line sread-result__line--warning" data-sread-line="unsaved" hidden x-bind:hidden="! resultLines.unsaved">
                        <x-menu.icon name="info" aria-hidden="true" />
                        <span>{{ auth()->check() ? __('speed_reading.result.not_stored') : __('speed_reading.result.not_saved') }}</span>
                    </p>
                    <p class="sread-result__line" data-sread-line="limit" hidden x-bind:hidden="! resultLines.limit">
                        <x-menu.icon name="clock" aria-hidden="true" />
                        <span>{{ __('speed_reading.result.time_is_limit') }}</span>
                    </p>
                    <p class="sread-result__line" data-sread-line="heard" hidden x-bind:hidden="! resultLines.heard">
                        <x-menu.icon name="microphone" aria-hidden="true" />
                        <span>{{ __('speed_reading.result.read_aloud') }} <span x-bind:hidden="! canCorrect">{{ __('speed_reading.result.read_aloud_correct') }}</span></span>
                    </p>
                </x-slot:detail>

                <x-slot:actions>
                    <button
                        type="button"
                        class="game-result__action game-result__action--main"
                        hidden
                        x-bind:hidden="! unsent"
                        x-bind:data-result-main="unsent ? '' : null"
                        x-on:click="resendFromResult()"
                    >
                        <x-menu.icon name="paper-airplane" aria-hidden="true" />
                        <span>{{ __('speed_reading.result.resend') }}</span>
                    </button>
                    <button
                        type="button"
                        class="game-result__action"
                        x-bind:class="unsent ? null : 'game-result__action--main'"
                        x-bind:data-result-main="unsent ? null : ''"
                        x-bind:disabled="saving"
                        x-on:click="restartFromResult()"
                    >
                        <x-menu.icon name="refresh" aria-hidden="true" />
                        <span>{{ __('speed_reading.board.restart') }}</span>
                    </button>
                    <button type="button" class="game-result__action" hidden x-bind:hidden="! canCorrect" x-on:click="openReview()">
                        <x-menu.icon name="edit" aria-hidden="true" />
                        <span>{{ __('speed_reading.board.check_marks') }}</span>
                    </button>
                    <a class="game-result__action" href="{{ $historyUrl }}" x-bind:hidden="failure !== '' || result?.saved === false">
                        <x-menu.icon name="clock" aria-hidden="true" />
                        <span>{{ __('speed_reading.actions.history') }}</span>
                    </a>
                    @guest
                        <a class="game-result__action" href="{{ route('games.guest-gate.login', ['locale' => app()->getLocale(), 'path' => route('games.speed-reading.play', ['locale' => app()->getLocale(), 'passage' => $passage], false)]) }}" hidden x-bind:hidden="result?.saved !== false">
                            <x-menu.icon name="login" aria-hidden="true" />
                            <span>{{ __('auth.sign_in') }}</span>
                        </a>
                    @endguest
                </x-slot:actions>
            </x-game.result-window>
        </template>

        <x-ui.confirm-modal
            open="exitOpen"
            cancel="cancelExit()"
            :title="__('speed_reading.board.exit_confirm_title')"
            title-id="speed-reading-exit-modal-title"
        >
            <p class="sread-prepare__hint" x-cloak x-show="busy && !saving && !reviewing">{{ __('speed_reading.board.exit_confirm_body') }}</p>
            <p class="sread-prepare__hint" x-cloak x-show="unsent">{{ __('speed_reading.board.exit_confirm_marks') }}</p>
            <p class="sread-prepare__hint" x-cloak x-show="reviewing">{{ __('speed_reading.board.exit_confirm_review') }}</p>

            <x-slot:actions>
                <button type="button" class="sread-button" data-modal-cancel x-on:click="cancelExit()">
                    {{ __('speed_reading.actions.cancel') }}
                </button>
                <button type="button" class="sread-button sread-button--brand" x-on:click="confirmExit()">
                    {{ __('speed_reading.board.exit_confirm_action') }}
                </button>
            </x-slot:actions>
        </x-ui.confirm-modal>

        <x-ui.confirm-modal
            open="restartOpen"
            cancel="cancelRestart()"
            :title="__('speed_reading.board.restart_confirm_title')"
            :description="__('speed_reading.board.restart_confirm_body')"
            title-id="speed-reading-restart-modal-title"
        >
            <x-slot:actions>
                <button type="button" class="sread-button" data-modal-cancel x-on:click="cancelRestart()">
                    {{ __('speed_reading.actions.cancel') }}
                </button>
                <button type="button" class="sread-button sread-button--brand" x-on:click="confirmRestart()">
                    {{ __('speed_reading.board.restart_confirm_action') }}
                </button>
            </x-slot:actions>
        </x-ui.confirm-modal>
    </div>
@endsection
