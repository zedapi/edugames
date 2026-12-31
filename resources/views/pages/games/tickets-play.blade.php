@extends('layouts.fullscreen-layout')

@php
    use App\Support\Localization;

    $tickets = $board['tickets'] ?? [];
    $playBoot = [
        'tickets' => $tickets,
        'storageKey' => 'edugames:tickets:opened:'.$contentSet->uuid,
        'homeUrl' => Localization::path('/', app()->getLocale()),
        'finishedTitle' => __('tickets.play.finished_title'),
        'finishedText' => __('tickets.play.finished_text'),
    ];
@endphp

@push('head')
    @include('partials.mathjax-head')
    @include('partials.game-play-record')
    @vite('resources/js/tickets.js')
    @include('partials.home-cards-play', ['game' => 'tickets'])
    @include('partials.game-background', ['scope' => 'page'])
@endpush

@section('content')
    @include('partials.game-projection-note')
    <div class="tk-play" x-data="ticketsGame(@js($playBoot))" data-guest-gate-seal>
        <x-games.play-topbar :brand-href="route('games.tickets.hub', ['locale' => app()->getLocale()])" :heading="$contentSet->title" data-guest-gate-seal>
            <x-slot:start>
                <a
                    href="{{ Localization::path('/games/'.$contentSet->uuid, Localization::contentSetLocale($contentSet)) }}"
                    class="game-play-topbar__action"
                    aria-label="{{ __('tickets.play.back') }}"
                    title="{{ __('tickets.play.back') }}"
                >
                    <x-menu.icon name="chevron-left" aria-hidden="true" />
                </a>
            </x-slot:start>
            <x-slot:end>
                <x-games.play-topbar-pill icon="tag" :label="__('tickets.play.total')">
                    <strong x-text="totalCount"></strong>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill icon="check" tone="success" :label="__('tickets.play.opened')">
                    <strong x-text="openedCount"></strong>
                </x-games.play-topbar-pill>
                <button
                    type="button"
                    x-show="openedCount > 0"
                    x-cloak
                    x-ref="resetButton"
                    @click="openResetConfirm()"
                    class="game-play-topbar__action"
                    aria-label="{{ __('tickets.play.reset') }}"
                    title="{{ __('tickets.play.reset') }}"
                >
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span class="game-play-topbar__action-label">{{ __('tickets.play.reset') }}</span>
                </button>
            </x-slot:end>
        </x-games.play-topbar>

        <div class="tk-board" data-guest-gate-seal>
            @if (count($tickets) < 1)
                <div class="flex h-full flex-col items-center justify-center gap-3 py-16 text-center">
                    <span class="flex h-14 w-14 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/15 dark:text-brand-300">
                        <x-menu.icon name="tag" class="h-7 w-7" aria-hidden="true" />
                    </span>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('tickets.play.empty') }}</p>
                </div>
            @else
                <div class="tk-grid">
                    <template x-for="ticket in tickets" :key="ticket.id">
                        <button
                            type="button"
                            @click="openTicket(ticket)"
                            class="tk-card group relative flex aspect-square flex-col items-center justify-center text-center transition"
                            :data-tone="tone(ticket.number)"
                            :data-opened="isOpened(ticket.id) ? 'true' : 'false'"
                            :aria-label="@js(__('tickets.play.open_ticket'))"
                            :aria-pressed="isOpened(ticket.id) ? 'true' : 'false'"
                        >
                            <span class="tk-card__decor" aria-hidden="true"></span>
                            <span class="tk-card__perf" aria-hidden="true"></span>

                            <span class="tk-card__badge">
                                <x-menu.icon name="sparkles" class="h-4 w-4" aria-hidden="true" />
                            </span>

                            <span class="tk-card__number" x-text="ticket.number"></span>
                            <span class="tk-card__label">{{ __('tickets.play.ticket_label') }}</span>
                        </button>
                    </template>
                </div>
            @endif
        </div>

        {{-- Reveal modal --}}
        <div
            x-show="modalOpen"
            x-cloak
            class="tk-reveal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="ticketsRevealDialogTitle"
        >
            <div class="tk-reveal__backdrop" aria-hidden="true" x-show="modalOpen" x-transition.opacity></div>

            <div
                x-ref="ticketDialog"
                tabindex="-1"
                class="tk-reveal-dialog"
                x-show="modalOpen"
                x-transition:enter="transition ease-out duration-200"
                x-transition:enter-start="translate-y-4 opacity-0"
                x-transition:enter-end="translate-y-0 opacity-100"
                x-transition:leave="transition ease-in duration-150"
                x-transition:leave-start="translate-y-0 opacity-100"
                x-transition:leave-end="translate-y-4 opacity-0"
            >
                <x-games.play-topbar>
                    <x-slot:start>
                        <button
                            type="button"
                            @click="closeModal()"
                            class="game-play-topbar__action"
                            aria-label="{{ __('tickets.play.close') }}"
                            title="{{ __('tickets.play.close') }}"
                        >
                            <x-menu.icon name="x" aria-hidden="true" />
                        </button>
                        <x-games.play-topbar-pill id="ticketsRevealDialogTitle" icon="tag" :label="__('tickets.play.ticket_label')">
                            <strong x-text="activeTicket ? activeTicket.number : ''"></strong>
                        </x-games.play-topbar-pill>
                    </x-slot:start>
                    <x-slot:end>
                        <span
                            class="game-play-topbar__pill"
                            :title="@js(__('tickets.play.questions_count')).replace(':count', activeQuestionCount)"
                        >
                            <span class="sr-only" x-text="@js(__('tickets.play.questions_count')).replace(':count', activeQuestionCount)"></span>
                            <x-menu.icon name="question-circle" aria-hidden="true" />
                            <strong aria-hidden="true" x-text="activeQuestionCount"></strong>
                        </span>
                    </x-slot:end>
                </x-games.play-topbar>

                <div class="tk-reveal__body">
                    <template x-for="(question, index) in (activeTicket ? activeTicket.questions : [])" :key="index">
                        <article class="tk-question-card">
                            <div class="tk-question-card__head">
                                <span class="tk-question-card__index" aria-hidden="true" x-text="question.number"></span>
                                <p class="tk-question-card__text" x-effect="window.renderRich ? window.renderRich($el, question.question, { displayAuto: false }) : ($el.textContent = question.question)"></p>
                                <button
                                    type="button"
                                    @click="toggleAnswer(index)"
                                    class="tk-reveal-btn"
                                    :data-revealed="isRevealed(index) ? 'true' : 'false'"
                                    :aria-label="isRevealed(index) ? @js(__('tickets.play.hide')) : @js(__('tickets.play.reveal'))"
                                >
                                    <x-menu.icon name="eye" class="tk-reveal-btn__icon tk-reveal-btn__icon--show" aria-hidden="true" />
                                    <x-menu.icon name="eye-off" class="tk-reveal-btn__icon tk-reveal-btn__icon--hide" aria-hidden="true" />
                                </button>
                            </div>

                            <img
                                x-show="question.imageUrl"
                                x-cloak
                                :src="question.imageUrl"
                                :alt="question.question"
                                class="tk-question-card__image"
                                loading="lazy"
                            >

                            <p
                                x-show="question.imageUnavailable"
                                x-cloak
                                role="status"
                                class="tk-question-card__image-unavailable"
                            >{{ __('uploads.image_unavailable') }}</p>

                            <div x-show="isRevealed(index)" x-cloak x-transition class="tk-answer-box">
                                <x-menu.icon name="check" class="tk-answer-box__icon" aria-hidden="true" />
                                <div class="tk-answer-box__body">
                                    <div class="tk-answer-box__label">{{ __('tickets.play.answer_label') }}</div>
                                    <p class="tk-answer-text" x-effect="window.renderRich ? window.renderRich($el, question.answer, { displayAuto: false }) : ($el.textContent = question.answer)"></p>
                                </div>
                            </div>
                        </article>
                    </template>
                </div>
            </div>
        </div>

        <x-ui.confirm-modal
            open="resetConfirmOpen"
            cancel="closeResetConfirm()"
            :title="__('tickets.play.reset_title')"
            :description="__('tickets.play.reset_confirm')"
            icon="refresh"
            tone="danger"
            title-id="ticketsResetConfirmTitle"
        >
            <x-slot:actions>
                <button
                    type="button"
                    data-modal-cancel
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/[0.03]"
                    x-on:click="closeResetConfirm()"
                >
                    <x-menu.icon name="chevron-left" class="h-4 w-4" />
                    {{ __('common.cancel') }}
                </button>
                <button
                    type="button"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600"
                    x-on:click="confirmReset()"
                >
                    <x-menu.icon name="refresh" class="h-4 w-4" />
                    {{ __('tickets.play.reset') }}
                </button>
            </x-slot:actions>
        </x-ui.confirm-modal>

        <div class="view-controls view-controls--card is-collapsed" id="tkViewControls">
            <div class="view-group view-group--primary">
                <button type="button" class="view-home-btn" @click="goHome()" aria-label="{{ __('tickets.play.home') }}" title="{{ __('tickets.play.home') }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                </button>
                <button type="button" class="view-settings-btn" id="tkViewSettingsBtn" aria-expanded="false" aria-controls="tkViewPanel" aria-label="{{ __('tickets.play.settings') }}" title="{{ __('tickets.play.settings') }}">
                    <x-menu.icon name="settings" aria-hidden="true" />
                </button>
            </div>

            <x-game.settings-card id="tkViewPanel">
                <x-game.settings-stepper tone="size" icon="magnifying-glass-plus" :label="__('game_shell.size')" value="100%" value-id="tkZoomLabel">
                    <x-slot:down x-on:click="zoomOut()" x-bind:disabled="! canZoomOut" aria-label="{{ __('game_shell.zoom_out') }}" title="{{ __('game_shell.zoom_out') }}"></x-slot:down>
                    <x-slot:up x-on:click="zoomIn()" x-bind:disabled="! canZoomIn" aria-label="{{ __('game_shell.zoom_in') }}" title="{{ __('game_shell.zoom_in') }}"></x-slot:up>
                </x-game.settings-stepper>

                <x-game.settings-switch id="tkFullscreenBtn" tone="screen" icon="fullscreen-enter" :label="__('game_shell.fullscreen')" x-on:click="toggleFullscreen()" x-bind:aria-checked="isFullscreen ? 'true' : 'false'" x-bind:hidden="! document.fullscreenEnabled" />

                <x-game.settings-ground />
            </x-game.settings-card>
        </div>

        <x-game.result-window id="tkResultWindow" :eyebrow="__('game_shell.result_over')" :facts="['opened' => ['label' => __('tickets.play.opened'), 'icon' => 'check']]" :close-label="__('tickets.play.close')" copy>
            <x-slot:actions>
                <button class="game-result__action game-result__action--main" id="tkPlayAgainBtn" type="button" x-on:click="playAgain()" data-result-main>
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span>{{ __('game_shell.play_again') }}</span>
                </button>
                <a class="game-result__action" id="tkToSetLink" href="{{ Localization::path('/games/'.$contentSet->uuid, Localization::contentSetLocale($contentSet)) }}">
                    <x-menu.icon name="article" aria-hidden="true" />
                    <span>{{ __('game_shell.to_set') }}</span>
                </a>
            </x-slot:actions>
        </x-game.result-window>
    </div>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
@endsection
