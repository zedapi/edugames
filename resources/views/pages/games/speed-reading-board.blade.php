@extends('layouts.fullscreen-layout')

@push('head')
    @vite('resources/js/speed-reading.js')
@endpush

@section('content')
    <div
        class="sread-board"
        style="--sread-font-scale: 1"
        :style="`--sread-font-scale: ${fontScale}`"
        x-data="speedReadingBoard({
            startUrl: @js($startUrl),
            submitUrl: @js($submitUrl),
            hubUrl: @js($hubUrl),
            wordTotal: @js($passage->word_count),
            durations: @js($durations),
            messages: {
                signInToSave: @js(__('speed_reading.errors.sign_in_to_save')),
                saveFailed: @js(__('speed_reading.errors.save_failed')),
                noWordsMarked: @js(__('speed_reading.errors.no_words_marked')),
                correct: @js(__('speed_reading.board.state_correct')),
                error: @js(__('speed_reading.board.state_error')),
                current: @js(__('speed_reading.board.state_current')),
                go: @js(__('speed_reading.board.countdown_go')),
            },
        })"
        x-on:beforeunload.window="destroy()"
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
                    <span class="game-play-topbar__action-label">{{ __('speed_reading.actions.back_to_list') }}</span>
                </button>

                <x-games.play-topbar-pill icon="clock" :label="__('speed_reading.board.remaining')">
                    <strong class="sread-timer" :class="lowTime ? 'sread-timer--low' : ''" x-text="remainingLabel">0:00</strong>
                </x-games.play-topbar-pill>

                <x-games.play-topbar-pill icon="check" tone="success" :label="__('speed_reading.board.marked')">
                    <strong x-text="markedCount">0</strong>
                </x-games.play-topbar-pill>

                <x-games.play-topbar-pill icon="x" tone="danger" :label="__('speed_reading.board.errors')">
                    <strong x-text="errorCount">0</strong>
                </x-games.play-topbar-pill>
            </x-slot:start>

            <x-slot:end>
                <button
                    type="button"
                    class="game-play-topbar__action"
                    x-on:click="shrinkFont()"
                    x-bind:disabled="!canShrinkFont"
                    aria-label="{{ __('speed_reading.board.font_smaller') }}"
                    title="{{ __('speed_reading.board.font_smaller') }}"
                >
                    <x-menu.icon name="magnifying-glass-minus" aria-hidden="true" />
                    <span class="game-play-topbar__action-label">{{ __('speed_reading.board.font_smaller') }}</span>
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
                    <span class="game-play-topbar__action-label">{{ __('speed_reading.board.font_larger') }}</span>
                </button>

                <button
                    type="button"
                    class="game-play-topbar__action"
                    x-on:click="toggleFullscreen()"
                    x-bind:aria-label="isFullscreen ? @js(__('speed_reading.board.fullscreen_exit')) : @js(__('speed_reading.board.fullscreen_enter'))"
                    x-bind:title="isFullscreen ? @js(__('speed_reading.board.fullscreen_exit')) : @js(__('speed_reading.board.fullscreen_enter'))"
                >
                    <x-menu.icon name="fullscreen-enter" x-show="!isFullscreen" aria-hidden="true" />
                    <x-menu.icon name="fullscreen-exit" x-show="isFullscreen" x-cloak aria-hidden="true" />
                    <span class="game-play-topbar__action-label">{{ __('speed_reading.board.fullscreen_enter') }}</span>
                </button>
            </x-slot:end>
        </x-games.play-topbar>

        <main class="sread-stage">
            @if ($isGuest)
                <p class="sread-notice">{{ __('speed_reading.board.guest_notice') }}</p>
            @endif

            <p class="sread-notice" role="status" aria-live="polite" x-cloak x-show="message !== ''" x-text="message"></p>

            <section class="sread-surface" lang="{{ $passage->language }}" x-show="result === null">
                <div class="sread-text">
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
                                        }"
                                        x-bind:disabled="!isMarkable({{ $token['index'] }})"
                                        x-bind:aria-current="isCurrent({{ $token['index'] }}) ? 'true' : null"
                                        x-bind:aria-label="wordLabel({{ $token['index'] }}, @js($token['text']))"
                                        x-on:click="mark({{ $token['index'] }})"
                                    >{{ $token['text'] }}</button>
                                @endif
                            @endforeach
                        </p>
                    @endforeach
                </div>
            </section>

            <section class="sread-surface" x-cloak x-show="result !== null">
                <h2 class="mb-4 text-theme-xl font-semibold">{{ __('speed_reading.result.title') }}</h2>
                <div class="sread-result">
                    <div class="sread-result__tile">
                        <div class="sread-result__label">{{ __('speed_reading.result.wcpm') }}</div>
                        <div class="sread-result__value" x-text="result?.wcpm ?? 0">0</div>
                    </div>
                    <div class="sread-result__tile">
                        <div class="sread-result__label">{{ __('speed_reading.result.accuracy') }}</div>
                        <div class="sread-result__value"><span x-text="result?.accuracy ?? 0">0</span>%</div>
                    </div>
                    <div class="sread-result__tile">
                        <div class="sread-result__label">{{ __('speed_reading.result.words_read') }}</div>
                        <div class="sread-result__value" x-text="result?.words_read ?? 0">0</div>
                    </div>
                    <div class="sread-result__tile">
                        <div class="sread-result__label">{{ __('speed_reading.result.correct') }}</div>
                        <div class="sread-result__value" x-text="result?.correct_count ?? 0">0</div>
                    </div>
                    <div class="sread-result__tile">
                        <div class="sread-result__label">{{ __('speed_reading.result.errors') }}</div>
                        <div class="sread-result__value" x-text="result?.errors_count ?? 0">0</div>
                    </div>
                    <div class="sread-result__tile">
                        <div class="sread-result__label">{{ __('speed_reading.result.elapsed') }}</div>
                        <div class="sread-result__value">
                            <span x-text="result?.elapsed_seconds ?? 0">0</span>
                            <span class="text-theme-sm">{{ __('speed_reading.result.seconds') }}</span>
                        </div>
                    </div>
                </div>

                <p class="mt-4 text-theme-sm text-gray-500 dark:text-gray-400" x-cloak x-show="(result?.reader_name ?? '') !== ''">
                    {{ __('speed_reading.result.reader') }}: <strong x-text="result?.reader_name"></strong>
                </p>

                <a class="sread-button mt-4 inline-flex" href="{{ $historyUrl }}">
                    <x-menu.icon name="clock" class="h-4 w-4" aria-hidden="true" />
                    {{ __('speed_reading.actions.history') }}
                </a>
            </section>

            <p class="sread-hint" x-cloak x-show="phase === 'running'">
                <x-menu.icon name="feather" class="h-4 w-4" aria-hidden="true" />
                {{ __('speed_reading.board.mode_hint') }}
            </p>
        </main>

        <div class="sread-controls">
            <button
                type="button"
                class="sread-button sread-button--brand"
                x-cloak
                x-show="phase !== 'running'"
                x-bind:disabled="starting || phase === 'countdown'"
                x-on:click="openPrepare()"
            >
                <x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />
                <span x-text="result !== null || markedCount > 0 ? @js(__('speed_reading.board.restart')) : @js(__('speed_reading.board.start'))">{{ __('speed_reading.board.start') }}</span>
            </button>

            <button
                type="button"
                class="sread-button sread-button--error"
                x-cloak
                x-show="phase === 'running'"
                x-on:click="markError()"
            >
                <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                {{ __('speed_reading.board.mark_error') }}
            </button>

            <button
                type="button"
                class="sread-button sread-button--brand"
                x-cloak
                x-show="phase === 'running'"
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

        <x-ui.confirm-modal
            open="prepareOpen"
            cancel="cancelPrepare()"
            tone="primary"
            icon="clock"
            :title="__('speed_reading.board.prepare_title')"
            :description="__('speed_reading.board.prepare_description')"
            title-id="speed-reading-prepare-modal-title"
            max-width-class="max-w-[34rem]"
        >
            <div class="space-y-5">
                <div class="sread-prepare__summary">
                    <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ $passage->title }}</p>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        {{ $languageName }} · {{ __('speed_reading.list.word_count', ['count' => $passage->word_count]) }}
                        @if ($passage->grade_label)
                            · {{ $passage->grade_label }}
                        @endif
                    </p>
                </div>

                <div>
                    <p class="mb-2 text-sm font-semibold text-gray-900 dark:text-white">{{ __('speed_reading.board.duration') }}</p>
                    <div class="sread-duration" role="group" aria-label="{{ __('speed_reading.board.duration') }}">
                        @foreach ($durations as $duration)
                            <button
                                type="button"
                                class="sread-duration__option"
                                x-bind:aria-pressed="isChosenDuration({{ $duration }}) ? 'true' : 'false'"
                                x-on:click="chooseDuration({{ $duration }})"
                            >{{ __('speed_reading.board.duration_option', ['count' => (int) round($duration / 60)]) }}</button>
                        @endforeach
                    </div>
                </div>

                <div>
                    <label class="mb-2 block text-sm font-semibold text-gray-900 dark:text-white" for="speed-reading-reader">
                        {{ __('speed_reading.board.reader') }}
                    </label>
                    <input
                        id="speed-reading-reader"
                        type="text"
                        class="sread-field"
                        maxlength="80"
                        autocomplete="off"
                        placeholder="{{ __('speed_reading.board.reader_placeholder') }}"
                        x-model="readerName"
                    >
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('speed_reading.board.reader_hint') }}</p>
                </div>
            </div>

            <x-slot:actions>
                <button type="button" class="sread-button" data-modal-cancel x-on:click="cancelPrepare()">
                    {{ __('speed_reading.actions.cancel') }}
                </button>
                <button type="button" class="sread-button sread-button--brand" x-on:click="confirmPrepare()">
                    <x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />
                    {{ __('speed_reading.board.start') }}
                </button>
            </x-slot:actions>
        </x-ui.confirm-modal>

        <x-ui.confirm-modal
            open="exitOpen"
            cancel="cancelExit()"
            :title="__('speed_reading.board.exit_confirm_title')"
            :description="__('speed_reading.board.exit_confirm_body')"
            title-id="speed-reading-exit-modal-title"
        >
            <x-slot:actions>
                <button type="button" class="sread-button" data-modal-cancel x-on:click="cancelExit()">
                    {{ __('speed_reading.actions.cancel') }}
                </button>
                <button type="button" class="sread-button sread-button--brand" x-on:click="confirmExit()">
                    {{ __('speed_reading.board.exit_confirm_action') }}
                </button>
            </x-slot:actions>
        </x-ui.confirm-modal>
    </div>
@endsection
