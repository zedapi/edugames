@extends('layouts.fullscreen-layout')

@push('head')
    @include('partials.mathjax-head')
    @include('partials.game-play-record')
    @vite('resources/js/grouping-game.js')
    @include('partials.home-cards-play', ['game' => 'grouping'])
    @include('partials.game-background', ['scope' => 'page'])
@endpush

@section('content')
    @include('partials.game-projection-note')
    <div
        id="groupingGame"
        class="grouping-game"
        data-check-url="{{ $checkUrl }}"
        data-back-url="{{ route('games.show', ['locale' => \App\Support\Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]) }}"
        data-home-url="{{ \App\Support\Localization::path('/', app()->getLocale()) }}"
    >
        @php
            // Built here, not inside @json(): Blade's json directive splits its argument on every
            // comma, so a nested array in the expression compiles to a syntax error
            $groupingPayload = [
                'groups' => $grouping['groups'],
                'elements' => $grouping['elements'],
                'labels' => array_merge((array) __('grouping.play_ui'), [
                    'image_unavailable' => __('uploads.image_unavailable'),
                ]),
            ];
        @endphp
        <script type="application/json" data-game-payload>@json($groupingPayload)</script>

        {{-- Icons for nodes the bundle builds at runtime: cloned from here so the
             dynamic markup uses the same canonical set as the server-rendered UI. --}}
        <template data-icon-template="group"><x-menu.icon name="layout-grid" class="gg-group__icon" aria-hidden="true" /></template>
        <template data-icon-template="drop"><x-menu.icon name="download" aria-hidden="true" /></template>
        <template data-icon-template="correct"><x-menu.icon name="check" aria-hidden="true" /></template>
        <template data-icon-template="incorrect"><x-menu.icon name="x" aria-hidden="true" /></template>
        <template data-icon-template="check"><x-menu.icon name="clipboard-list" aria-hidden="true" /></template>
        <template data-icon-template="checking"><x-menu.icon name="refresh" class="gg-spin" aria-hidden="true" /></template>

        <x-games.play-topbar :brand-href="route('games.grouping.hub', ['locale' => app()->getLocale()])" :heading="$contentSet->title">
            <x-slot:start>
                <x-games.play-topbar-pill icon="bar-chart" :label="__('grouping.play_ui.progress')">
                    <strong data-progress>0%</strong>
                    <span class="gg-progress" aria-hidden="true"><span data-progress-bar></span></span>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill icon="layout-grid" :label="__('grouping.play_ui.remaining')">
                    <strong data-remaining>{{ count($grouping['elements']) }}</strong>
                </x-games.play-topbar-pill>
            </x-slot:start>
            <x-slot:end>
                <x-games.play-topbar-pill icon="check" tone="success" :label="__('grouping.play_ui.correct')">
                    <strong data-correct>0</strong>
                </x-games.play-topbar-pill>
                <x-games.play-topbar-pill icon="x" tone="danger" :label="__('grouping.play_ui.mistakes')">
                    <strong data-mistakes>0</strong>
                </x-games.play-topbar-pill>
            </x-slot:end>
        </x-games.play-topbar>

        <div class="gg-live sr-only" data-live aria-live="polite"></div>

        <main class="gg-stage" data-stage data-guest-gate-seal>
            <div class="gg-surface">
                <section class="gg-groups" data-group-grid aria-label="{{ __('grouping.groups') }}"></section>
                <section class="gg-pool" aria-label="{{ __('grouping.elements') }}" data-pool>
                    <div class="gg-pool__header">
                        <h2 class="gg-pool__title">
                            <x-menu.icon name="layout-grid" class="h-3.5 w-3.5" aria-hidden="true" />
                            {{ __('grouping.elements') }}
                        </h2>
                        <button type="button" data-return-selected disabled>
                            <x-menu.icon name="arrow-up-left" class="h-3.5 w-3.5" aria-hidden="true" />
                            {{ __('grouping.play_ui.return_selected') }}
                        </button>
                    </div>
                    <div class="gg-cards" data-card-pool></div>
                </section>

                <div class="gg-submit-bar">
                    <span id="ggCheckHint" class="sr-only" data-check-hint>{{ __('grouping.play_ui.assign_all') }}</span>
                    <button type="button" data-check aria-describedby="ggCheckHint" title="{{ __('grouping.play_ui.assign_all') }}" disabled>
                        <span class="gg-submit-bar__icon" data-check-icon><x-menu.icon name="clipboard-list" aria-hidden="true" /></span>
                        <span data-check-label>{{ __('grouping.play_ui.check') }}</span>
                    </button>
                </div>
            </div>
        </main>

        <section class="gg-empty" data-empty hidden>
            <span class="gg-empty__icon"><x-menu.icon name="warning" class="h-7 w-7" aria-hidden="true" /></span>
            <h2>{{ __('grouping.play_ui.empty_title') }}</h2>
            <p>{{ __('grouping.play_ui.empty_text') }}</p>
        </section>

        <div class="view-controls is-collapsed" data-view-controls>
            <div class="view-group view-group--primary">
                <button type="button" class="view-home-btn" data-home aria-label="{{ __('grouping.play_ui.home') }}" title="{{ __('grouping.play_ui.home') }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                </button>
                <button type="button" class="view-settings-btn" data-view-settings aria-expanded="false" aria-controls="ggViewControlsPanel" aria-label="{{ __('grouping.play_ui.settings') }}" title="{{ __('grouping.play_ui.settings') }}">
                    <x-menu.icon name="settings" aria-hidden="true" />
                </button>
            </div>

            <div class="view-controls-panel" id="ggViewControlsPanel" data-view-panel aria-hidden="true" hidden>
                <div class="view-group">
                    <button type="button" class="view-btn" data-restart aria-label="{{ __('grouping.play_ui.restart') }}" title="{{ __('grouping.play_ui.restart') }}">
                        <x-menu.icon name="refresh" aria-hidden="true" />
                    </button>
                    <button type="button" class="view-btn" data-fullscreen aria-label="{{ __('grouping.play_ui.fullscreen') }}" title="{{ __('grouping.play_ui.fullscreen') }}" data-fullscreen-state="enter">
                        <x-menu.icon name="fullscreen-enter" class="fullscreen-icon fullscreen-icon--enter" aria-hidden="true" />
                        <x-menu.icon name="fullscreen-exit" class="fullscreen-icon fullscreen-icon--exit" aria-hidden="true" />
                    </button>
                    <button type="button" class="view-btn" data-sound aria-pressed="true" aria-label="{{ __('grouping.play_ui.sound_on') }}" title="{{ __('grouping.play_ui.sound_on') }}" data-sound-state="on">
                        <x-menu.icon name="volume-high" class="sound-icon sound-icon--on" aria-hidden="true" />
                        <x-menu.icon name="volume-off" class="sound-icon sound-icon--off" aria-hidden="true" />
                    </button>
                </div>

                <div class="view-group view-group--background">
                    @include('partials.game-background-picker', ['tailwind' => true, 'direction' => 'up'])
                </div>
            </div>
        </div>

        <div class="gg-modal" data-modal hidden>
            <div class="gg-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="grouping-complete-title" tabindex="-1">
                <div class="gg-confetti" aria-hidden="true"><x-menu.icon name="trophy" class="h-8 w-8" /></div>
                <h2 id="grouping-complete-title">{{ __('grouping.play_ui.complete_title') }}</h2>
                <p>{{ __('grouping.play_ui.complete_text') }}</p>
                <div class="gg-result">
                    <span><x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />{{ __('grouping.play_ui.correct') }} <strong data-modal-correct>0</strong></span>
                    <span><x-menu.icon name="warning" class="h-4 w-4" aria-hidden="true" />{{ __('grouping.play_ui.mistakes') }} <strong data-modal-mistakes>0</strong></span>
                </div>
                <div class="gg-modal__actions">
                    <button type="button" data-play-again><x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />{{ __('grouping.play_ui.again') }}</button>
                    <a href="{{ route('games.show', ['locale' => \App\Support\Localization::contentSetLocale($contentSet), 'contentSet' => $contentSet]) }}"><x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />{{ __('grouping.play_ui.back') }}</a>
                </div>
            </div>
        </div>
    </div>
    <x-game.guest-gate :state="$playRecord['guest_gate'] ?? null" />
@endsection
