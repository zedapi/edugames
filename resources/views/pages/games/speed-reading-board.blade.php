@extends('layouts.fullscreen-layout')

@push('head')
    @vite('resources/js/speed-reading.js')
@endpush

@section('content')
    <div
        class="sread-board"
        x-data="speedReadingBoard({
            startUrl: @js($startUrl),
            submitUrl: @js($submitUrl),
            hubUrl: @js($hubUrl),
            messages: {
                signInToSave: @js(__('speed_reading.errors.sign_in_to_save')),
                saveFailed: @js(__('speed_reading.errors.save_failed')),
                correct: @js(__('speed_reading.board.state_correct')),
                error: @js(__('speed_reading.board.state_error')),
            },
        })"
        x-on:beforeunload.window="destroy()"
    >
        <x-games.play-topbar :brand-href="$hubUrl" :heading="$passage->title">
            <x-slot:start>
                <x-games.play-topbar-pill icon="clock" :label="__('speed_reading.board.elapsed')">
                    <strong x-text="elapsedLabel">00:00</strong>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill icon="check" tone="success" :label="__('speed_reading.board.marked')">
                    <strong x-text="markedCount">0</strong>
                </x-games.play-topbar-pill>
            </x-slot:start>
            <x-slot:end>
                <x-games.play-topbar-pill icon="x" tone="danger" :label="__('speed_reading.board.errors')">
                    <strong x-text="errorCount">0</strong>
                </x-games.play-topbar-pill>
                <button
                    type="button"
                    class="game-play-topbar__action"
                    x-on:click="requestExit()"
                    aria-label="{{ __('speed_reading.actions.back_to_list') }}"
                    title="{{ __('speed_reading.actions.back_to_list') }}"
                >
                    <x-menu.icon name="arrow-left" aria-hidden="true" />
                    <span class="game-play-topbar__action-label">{{ __('speed_reading.actions.back_to_list') }}</span>
                </button>
            </x-slot:end>
        </x-games.play-topbar>

        <main class="sread-stage">
            @if ($isGuest)
                <p class="sread-notice">{{ __('speed_reading.board.guest_notice') }}</p>
            @endif

            <p class="sread-notice" x-cloak x-show="message !== ''" x-text="message"></p>

            <section class="sread-surface" lang="{{ $passage->language }}">
                @if ($coverUrl)
                    <img class="sread-cover" src="{{ $coverUrl }}" alt="" loading="lazy">
                @endif

                <h2 class="mb-3 text-theme-xl font-semibold">{{ $passage->title }}</h2>
                <p class="mb-4 text-theme-sm text-gray-500">
                    {{ __('speed_reading.list.word_count', ['count' => $passage->word_count]) }}
                </p>

                @foreach ($paragraphs as $paragraph)
                    <p class="sread-paragraph">
                        @foreach ($paragraph as $token)
                            @if ($token['index'] === null)
                                <span class="sread-plain">{{ $token['text'] }}</span>
                            @else
                                <button
                                    type="button"
                                    class="sread-word"
                                    :class="{
                                        'sread-word--correct': stateOf({{ $token['index'] }}) === 'correct',
                                        'sread-word--error': stateOf({{ $token['index'] }}) === 'error',
                                    }"
                                    x-bind:aria-pressed="stateOf({{ $token['index'] }}) !== '' ? 'true' : 'false'"
                                    x-bind:aria-label="markLabel({{ $token['index'] }}, @js($token['text']))"
                                    x-on:click="mark({{ $token['index'] }})"
                                >{{ $token['text'] }}</button>
                            @endif
                        @endforeach
                    </p>
                @endforeach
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

                <a class="sread-button mt-4 inline-flex" href="{{ $historyUrl }}">
                    <x-menu.icon name="clock" class="h-4 w-4" aria-hidden="true" />
                    {{ __('speed_reading.actions.history') }}
                </a>
            </section>

            <p class="sread-hint">{{ __('speed_reading.board.mode_hint') }}</p>
        </main>

        <div class="sread-controls">
            <button
                type="button"
                class="sread-button sread-button--brand"
                x-cloak
                x-show="!running && result === null"
                x-bind:disabled="starting"
                x-on:click="start()"
            ><x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />{{ __('speed_reading.board.start') }}</button>

            <button
                type="button"
                class="sread-button sread-button--error"
                x-cloak
                x-show="running"
                x-bind:aria-pressed="errorArmed ? 'true' : 'false'"
                x-on:click="armError()"
            ><x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />{{ __('speed_reading.board.mark_error') }}</button>

            <button
                type="button"
                class="sread-button sread-button--brand"
                x-cloak
                x-show="running"
                x-bind:disabled="saving || markedCount === 0"
                x-on:click="finish()"
            ><x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />{{ __('speed_reading.board.finish') }}</button>

            <button
                type="button"
                class="sread-button"
                x-cloak
                x-show="!running && (result !== null || markedCount > 0)"
                x-on:click="restart()"
            ><x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />{{ __('speed_reading.board.restart') }}</button>
        </div>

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
