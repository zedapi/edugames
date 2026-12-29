@php
    $viewer = ($screen ?? '') === 'watch';
    $say = static fn (string $key): string => __('online-game.screens.match.'.$key);
    $row = static fn (string $key): string => __('online-game.screens.settings.'.$key);
    $field = $viewer ? 'div' : 'button';
@endphp

<section class="og-match-view" data-view="match" hidden>
    <div class="og-match" data-match @if ($viewer) data-viewer @endif>
        <header class="og-bar" data-part="bar">
            <div class="og-bar__start">
                <button class="og-tool" type="button" data-part="private" data-leave data-t-label="screens.match.leave" aria-label="{{ $say('leave') }}">
                    <x-menu.icon name="logout" class="h-6 w-6" aria-hidden="true" />
                </button>
                <x-online-game.watchers />
                <span class="og-set" data-set-name></span>
            </div>

            <div class="og-clock" data-part="clock" data-clock role="timer" aria-live="off">
                <span class="sr-only" data-t="screens.match.time_left">{{ $say('time_left') }}</span>
                <span data-clock-value></span>
                <span class="og-clock__endless" data-clock-endless hidden>
                    <x-menu.icon name="infinity" class="h-9 w-9" aria-hidden="true" />
                    <span class="sr-only" data-t="screens.match.no_limit">{{ $say('no_limit') }}</span>
                </span>
            </div>

            @if ($viewer)
                <div class="og-follow" data-part="private" role="radiogroup" aria-labelledby="ogFollow">
                    <span class="og-follow__label" id="ogFollow" data-t="screens.watch.follow">{{ __('online-game.screens.watch.follow') }}</span>
                    <div class="og-follow__choices">
                        @foreach (['auto', 'host', 'guest'] as $choice)
                            <label class="og-follow__choice" data-side="{{ $choice }}">
                                <input class="sr-only" type="radio" name="og-follow" value="{{ $choice }}" data-follow @checked($choice === 'auto')>
                                <span data-t="screens.watch.follow_{{ $choice }}">{{ __('online-game.screens.watch.follow_'.$choice) }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>
            @endif

            <div class="og-bar__end">
                <button class="og-tool" type="button" data-part="private" data-sound aria-pressed="true" data-t-label="screens.match.sound" aria-label="{{ $say('sound') }}">
                    <x-menu.icon name="volume-high" class="og-tool__on h-6 w-6" aria-hidden="true" />
                    <x-menu.icon name="volume-off" class="og-tool__off h-6 w-6" aria-hidden="true" />
                </button>
                <button class="og-tool" type="button" data-part="private" data-menu aria-expanded="false" aria-controls="ogMenu" data-t-label="screens.match.menu" aria-label="{{ $say('menu') }}">
                    <x-menu.icon name="menu" class="h-6 w-6" aria-hidden="true" />
                </button>
            </div>

            <div class="view-controls view-controls--card is-collapsed og-menu" data-menu-cluster data-part="private">
                <x-game.settings-card id="ogMenu" :title="$row('title')" :close-label="$row('close')">
                    <x-game.settings-stepper data-row="sound" tone="sound" icon="volume-high" :label="$row('sound')" value="100%">
                        <x-slot:lead>
                            <button class="view-btn game-settings__sound" type="button" data-mute data-audio-state="on" aria-pressed="false" data-t-label="screens.settings.mute" aria-label="{{ $row('mute') }}">
                                <x-menu.icon name="volume-high" class="audio-icon audio-icon--on" aria-hidden="true" />
                                <x-menu.icon name="volume-off" class="audio-icon audio-icon--off" aria-hidden="true" />
                            </button>
                        </x-slot:lead>
                        <x-slot:down data-by="-10" data-t-label="screens.settings.sound_down" aria-label="{{ $row('sound_down') }}"></x-slot:down>
                        <x-slot:up data-by="10" data-t-label="screens.settings.sound_up" aria-label="{{ $row('sound_up') }}"></x-slot:up>
                    </x-game.settings-stepper>

                    <x-game.settings-switch data-row="full_screen" tone="screen" icon="fullscreen-enter" :label="$row('full_screen')" hidden />

                    <x-game.settings-action data-row="music" tone="music" icon="music" :label="$row('music')" aria-expanded="false" aria-controls="ogTracks" />
                    <div class="og-choices" id="ogTracks" role="radiogroup" data-choices="music" data-t-label="screens.settings.music" aria-label="{{ $row('music') }}" hidden>
                        @foreach (['classic', 'dynamic'] as $track)
                            <button class="og-choice" type="button" role="radio" aria-checked="false" data-track="{{ $track }}" data-t="screens.settings.track_{{ $track }}">{{ $row('track_'.$track) }}</button>
                        @endforeach
                    </div>

                    <x-game.settings-action data-row="language" tone="ground" icon="globe" :label="$row('language')" aria-expanded="false" aria-controls="ogLanguages" />
                    <div class="og-choices" id="ogLanguages" role="radiogroup" data-choices="language" data-t-label="screens.settings.language" aria-label="{{ $row('language') }}" hidden></div>

                    <x-game.settings-switch data-row="voice" tone="sound" icon="microphone" icon-off="microphone-off" :label="$row('voice')" hidden />
                    <p class="og-menu__note" role="status" data-voice-note hidden></p>

                    <x-game.settings-action data-row="watch" tone="screen" icon="eye" :label="$row('watch')" hidden />
                    <x-game.settings-action data-row="report" data-report-open tone="restart" icon="warning" :label="$row('report')" hidden />
                </x-game.settings-card>
            </div>
        </header>

        <div class="og-stage" data-stage>
            <x-online-game.arena class="og-stage__arena" />

            <div class="og-scores" data-part="scores">
                @foreach (['host', 'guest'] as $side)
                    <div class="og-plate" data-side="{{ $side }}">
                        <span class="og-plate__number">
                            <span data-score>0</span>
                            <span class="og-plate__plus" data-plus aria-hidden="true" hidden>+1</span>
                            @if ($viewer)
                                <span class="og-plate__plus og-plate__plus--miss" data-miss aria-hidden="true" hidden><x-menu.icon name="x" class="h-5 w-5" /></span>
                            @endif
                            <span class="og-plate__tag" data-tag aria-hidden="true" hidden></span>
                        </span>
                        <span class="og-plate__words">
                            <strong class="og-plate__name" data-name></strong>
                            <span class="og-plate__role" data-role></span>
                            <span class="og-plate__steps" aria-hidden="true">
                                @foreach (range(1, 6) as $step)
                                    <i data-step></i>
                                @endforeach
                            </span>
                            <span class="sr-only" data-ahead></span>
                        </span>
                    </div>
                @endforeach
            </div>

            <strong class="og-count" data-count aria-hidden="true" hidden></strong>
        </div>

        <section class="og-panel" data-panel tabindex="-1" data-t-label="screens.match.panel" aria-label="{{ $say('panel') }}">
            <span class="og-wait" data-wait aria-hidden="true" hidden><i class="og-wait__line" data-wait-line></i></span>
            @unless ($viewer)
                <span class="og-sending" data-sending aria-hidden="true" data-t="screens.match.sending" hidden>{{ $say('sending') }}</span>
            @endunless

            <div class="og-panel__body" data-part="question" data-body>
                <div class="og-picture" data-picture-box hidden>
                    <img data-picture-image alt="{{ $say('picture') }}" decoding="async" hidden>
                    <span class="og-picture__missing" data-picture-missing hidden>
                        <x-menu.icon name="image" class="h-6 w-6" aria-hidden="true" />
                        <span data-t="screens.match.picture_missing">{{ $say('picture_missing') }}</span>
                    </span>
                </div>

                <div class="og-side" data-side-box>
                    @if ($viewer)
                        <p class="og-turn" data-turn hidden>
                            <x-menu.icon name="check" class="og-turn__right h-5 w-5" aria-hidden="true" />
                            <x-menu.icon name="x" class="og-turn__wrong h-5 w-5" aria-hidden="true" />
                            <span class="og-turn__text" data-turn-text></span>
                        </p>
                    @else
                        <p class="og-turn" data-spent hidden></p>
                    @endif
                    <h2 class="og-question" id="ogQuestion" data-question-text></h2>

                    <div class="og-answers" data-part="answers" data-answers role="group" data-t-label="screens.match.answers" aria-label="{{ $say('answers') }}">
                        @foreach (['A', 'B', 'C', 'D'] as $index => $letter)
                            <{{ $field }} class="og-answer" @if (! $viewer) type="button" @endif data-answer="{{ $index }}" @if (! $viewer) aria-keyshortcuts="{{ $index + 1 }}" @endif>
                                <span class="og-answer__badge" aria-hidden="true">
                                    <span class="og-answer__letter">{{ $letter }}</span>
                                    <x-menu.icon name="check" class="og-answer__right h-5 w-5" />
                                    <x-menu.icon name="x" class="og-answer__wrong h-5 w-5" />
                                </span>
                                <span class="og-answer__text" data-answer-text></span>
                            </{{ $field }}>
                        @endforeach
                        <p class="og-verdict" data-verdict aria-hidden="true" hidden></p>
                    </div>
                </div>
            </div>

            <div class="og-notice" data-notice-box hidden>
                <span class="og-notice__icon" aria-hidden="true">
                    @foreach (['flag', 'play', 'hourglass', 'refresh', 'check', 'question-circle', 'external-link'] as $icon)
                        <x-menu.icon :name="$icon" class="h-7 w-7" data-notice-icon="{{ $icon }}" hidden />
                    @endforeach
                </span>
                <div class="og-notice__words">
                    <strong class="og-notice__title" data-notice-title></strong>
                    <span class="og-notice__text" data-notice-text hidden></span>
                    <span class="og-notice__time" data-notice-time hidden></span>
                    <button class="og-notice__action" type="button" data-part="private" data-notice-action hidden></button>
                </div>
            </div>
        </section>
    </div>
</section>
