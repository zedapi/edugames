@extends('layouts.fullscreen-layout')

@php
    $locale = app()->getLocale();
    $entryUrl = route('games.online', ['locale' => $locale]);
    $publicRoomsEnabled = (bool) config('edugames.game_online.public_rooms_enabled', false);
    $text = static fn (string $key): string => __('online-game.screens.setup.'.$key);
    $steps = [
        ['name' => 'opponent', 'icon' => 'users', 'label' => $text('step_opponent')],
        ['name' => 'questions', 'icon' => 'book-open', 'label' => $text('step_questions')],
        ['name' => 'time', 'icon' => 'clock', 'label' => $text('step_time')],
    ];
@endphp

@push('head')
    @include('pages.games.online.partials.boot')
    @vite(['resources/game-online/css/setup.css', 'resources/game-online/entry-lobby.js'])
@endpush

@section('content')
    <main id="online-game" data-screen="{{ $screen }}">
        <div class="og-setup" data-online-setup>
            <x-games.play-topbar :heading="$text('title')">
                <x-slot:start>
                    <a href="{{ $entryUrl }}" class="game-play-topbar__action" aria-label="{{ $text('back') }}" title="{{ $text('back') }}">
                        <x-menu.icon name="chevron-left" aria-hidden="true" />
                    </a>
                </x-slot:start>
            </x-games.play-topbar>

            <div class="og-setup__shell">
                <x-game.setup-steps class="og-steps" :title="$text('title')" :subtitle="$text('subtitle')" :steps="$steps">
                    <x-game.setup-step name="opponent" :ask="$text('ask_opponent')">
                        <x-game.setup-options class="og-steps__opponents" step="opponent">
                            <x-game.setup-option class="og-tile" name="og-opponent" value="human" checked>
                                <x-menu.icon name="users" class="og-tile__icon" aria-hidden="true" />
                                <span>{{ $text('opponent_friend') }}</span>
                            </x-game.setup-option>
                            <x-game.setup-option class="og-tile" name="og-opponent" value="bot">
                                <x-menu.icon name="robot" class="og-tile__icon" aria-hidden="true" />
                                <span>{{ $text('opponent_bot') }}</span>
                            </x-game.setup-option>
                        </x-game.setup-options>

                        <div class="og-steps__bot" data-bot hidden>
                            <x-game.setup-options class="og-steps__three" :label="$text('level')">
                                @foreach (['easy', 'medium', 'hard'] as $level)
                                    <x-game.setup-option name="og-level" :value="$level" :checked="$level === 'medium'">
                                        <span data-level-name="{{ $level }}">{{ $text('level_'.$level) }}</span>
                                    </x-game.setup-option>
                                @endforeach
                            </x-game.setup-options>
                        </div>

                        <div class="og-name">
                            <label class="og-name__label" for="onlineSetupName">{{ $text('name') }}</label>
                            <input id="onlineSetupName" type="text" class="og-name__field ym-disable-keys" maxlength="32" autocomplete="off" placeholder="{{ $text('name_hint') }}">
                        </div>

                        <div class="og-steps__bot" data-bot hidden>
                            <button type="button" class="og-more" data-advanced-toggle aria-expanded="false" aria-controls="onlineSetupAdvanced">
                                <span>{{ $text('advanced') }}</span>
                                <x-menu.icon name="chevron-down" aria-hidden="true" />
                            </button>
                            <div class="og-advanced" id="onlineSetupAdvanced" data-advanced hidden>
                                <label class="og-range">
                                    <span class="og-range__label"><span>{{ $text('accuracy') }}</span><strong data-accuracy-value></strong></span>
                                    <input type="range" min="20" max="100" step="1" data-accuracy>
                                </label>
                                <label class="og-range">
                                    <span class="og-range__label"><span>{{ $text('reaction') }}</span><strong data-reaction-value></strong></span>
                                    <input type="range" min="0" max="100" step="5" data-reaction>
                                </label>
                            </div>
                        </div>

                        @if ($publicRoomsEnabled)
                            <div data-visibility>
                                <x-game.setup-options :label="$text('visibility')">
                                    <x-game.setup-option name="og-visibility" value="private" checked>{{ $text('private') }}</x-game.setup-option>
                                    <x-game.setup-option name="og-visibility" value="public">{{ $text('public') }}</x-game.setup-option>
                                </x-game.setup-options>
                                <p class="og-hint" data-public-hint hidden>{{ $text('public_hint') }}</p>
                            </div>
                        @endif
                    </x-game.setup-step>

                    <x-game.setup-step name="questions" :ask="$text('ask_questions')">
                        <x-game.setup-options class="og-steps__modes" step="questions">
                            <x-game.setup-option name="og-mode" value="math" checked>
                                <x-menu.icon name="calculator" class="h-5 w-5" aria-hidden="true" />
                                <span>{{ $text('mode_math') }}</span>
                            </x-game.setup-option>
                            <x-game.setup-option name="og-mode" value="subject">
                                <x-menu.icon name="book-open" class="h-5 w-5" aria-hidden="true" />
                                <span>{{ $text('mode_set') }}</span>
                            </x-game.setup-option>
                        </x-game.setup-options>

                        <div class="og-steps__math" data-math>
                            <x-game.setup-options class="og-ops" role="group" :label="$text('operations')">
                                @foreach (['+' => ['plus', 'add'], '-' => ['minus', 'sub'], '*' => ['x', 'mul'], '/' => ['math-divide', 'div'], 'compare' => ['math-compare', 'compare']] as $value => [$icon, $name])
                                    <x-game.setup-option type="checkbox" name="og-op" :value="$value" :checked="$value === '+'">
                                        <x-menu.icon :name="$icon" class="h-5 w-5" aria-hidden="true" />
                                        <span data-op-name="{{ $value }}">{{ $text('op_'.$name) }}</span>
                                    </x-game.setup-option>
                                @endforeach
                            </x-game.setup-options>
                            <x-game.setup-options class="og-steps__three" :label="$text('digits')">
                                @foreach ([1, 2, 3] as $digits)
                                    <x-game.setup-option name="og-digits" :value="$digits" :checked="$digits === 1">
                                        <span data-digits-name="{{ $digits }}">{{ $text('digit_'.$digits) }}</span>
                                    </x-game.setup-option>
                                @endforeach
                            </x-game.setup-options>
                            <p class="og-hint" data-widened hidden>{{ $text('widened') }}</p>
                        </div>

                        <div class="og-sets" data-sets hidden>
                            <div data-sets-state="loading">
                                <p class="og-hint" role="status">{{ $text('sets_loading') }}</p>
                                <div class="og-skeleton" aria-hidden="true"></div>
                                <div class="og-skeleton" aria-hidden="true"></div>
                            </div>
                            <div class="og-sets__state" data-sets-state="empty" hidden>
                                <p>{{ $text('sets_empty') }}</p>
                                <a class="og-button og-button--outline" href="{{ route('games.tug-of-war.hub', ['locale' => $locale, 'tab' => 'me']) }}">
                                    <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                                    <span>{{ $text('sets_create') }}</span>
                                </a>
                            </div>
                            <div class="og-sets__state" data-sets-state="failed" hidden>
                                <p role="alert">{{ $text('sets_failed') }}</p>
                                <button type="button" class="og-button og-button--outline" data-sets-retry>
                                    <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                                    <span>{{ $text('sets_retry') }}</span>
                                </button>
                            </div>
                            <div data-sets-state="ready" hidden>
                                <label class="sr-only" for="onlineSetupSearch">{{ $text('search') }}</label>
                                <input id="onlineSetupSearch" type="search" class="og-name__field ym-disable-keys" autocomplete="off" placeholder="{{ $text('search') }}" data-sets-search>
                                <p class="og-hint" data-sets-none hidden>{{ $text('sets_none') }}</p>
                                <div class="og-sets__list" role="radiogroup" aria-labelledby="setup-ask-questions" data-sets-list></div>
                            </div>
                            <template data-set-row>
                                <x-game.setup-option class="og-set" name="og-set">
                                    <span class="og-set__name"></span>
                                    <span class="og-set__count"></span>
                                </x-game.setup-option>
                            </template>
                        </div>
                    </x-game.setup-step>

                    <x-game.setup-step name="time" :ask="$text('ask_time')">
                        <x-game.setup-options class="og-times" step="time">
                            @foreach ([60, 180, 300, 600, 0] as $seconds)
                                <x-game.setup-option name="og-time" :value="$seconds" :checked="$seconds === 180">
                                    <span>{{ $text('time_'.$seconds) }}</span>
                                </x-game.setup-option>
                            @endforeach
                        </x-game.setup-options>
                    </x-game.setup-step>

                    <x-slot:alert data-setup-alert></x-slot:alert>
                    <x-slot:note data-setup-summary></x-slot:note>
                    <x-slot:finish>
                        <button type="button" class="setup-steps__main" data-create-room>
                            <x-menu.icon name="play" aria-hidden="true" />
                            <span data-create-label>{{ $text('create') }}</span>
                        </button>
                    </x-slot:finish>
                </x-game.setup-steps>
            </div>
        </div>
        @include('pages.games.online.partials.dialogs')
    </main>
@endsection
