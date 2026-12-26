@extends('layouts.fullscreen-layout')

@php
    use App\Support\Localization;
    use App\Support\StructuredData;

    $title = __('games.mental_arithmetic_title');
    $gameImage = asset((string) ($gameConfig['image'] ?? 'images/games/cde61391-feb9-51f3-aeed-06a12a4a1168.webp'));
    $gamesUrl = Localization::path('/games');
    $homeUrl = Localization::path('/');
    $loadRecaptcha = false;
    $seo = [
        'title' => $title.' - EduGames.uz',
        'description' => __('games.mental_arithmetic_description'),
        'canonical' => url()->current(),
        'robots' => 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
        'image' => $gameImage,
        'json_ld' => [
            [
                '@context' => 'https://schema.org',
                '@type' => 'Game',
                'name' => $title,
                'description' => __('games.mental_arithmetic_description'),
                'url' => Localization::configuredAbsoluteUrl(url()->current()),
                'image' => [$gameImage],
                'inLanguage' => app()->getLocale(),
                'publisher' => [
                    '@type' => 'Organization',
                    'name' => 'EduGames.uz',
                ],
                'applicationCategory' => 'EducationalGame',
            ],
            StructuredData::gameBreadcrumbs(
                $title,
                route('games.free.show', ['locale' => app()->getLocale(), 'game' => $gameKey]),
            ),
        ],
    ];

    $ma = 'games.free_games.mental_arithmetic';
    $techniques = [
        ['law' => 'simple', 'sample' => 2, 'formula' => '2 + 1'],
        ['law' => 'five', 'sample' => 5, 'formula' => '+4 = +5 − 1'],
        ['law' => 'ten', 'sample' => 10, 'formula' => '+9 = +10 − 1'],
        ['law' => 'mix', 'sample' => 16, 'formula' => '+6 = +10 − 5 + 1'],
    ];
    $setupSteps = [
        ['name' => 'mode', 'icon' => 'user-profile', 'label' => __($ma.'.method')],
        ['name' => 'exercise', 'icon' => 'shapes', 'label' => __($ma.'.step_exercise')],
        ['name' => 'stage', 'icon' => 'layer-group', 'label' => __($ma.'.step_stage')],
        ['name' => 'operations', 'icon' => 'calculator', 'label' => __($ma.'.operation')],
        ['name' => 'numbers', 'icon' => 'hashtag', 'label' => __($ma.'.step_numbers')],
        ['name' => 'pace', 'icon' => 'gauge-high', 'label' => __($ma.'.step_pace')],
        ['name' => 'abacus', 'icon' => 'abacus', 'label' => __($ma.'.mode_abacus')],
    ];
    $decimalMark = app()->getLocale() === 'en' ? '.' : ',';
    $i18n = [
        'secondsFormat' => __('games.free_games.rankings.seconds', ['count' => ':count']),
        'namePlaceholder' => __('games.free_games.common.name_placeholder'),
        'nameHint' => __('games.free_games.common.name_hint'),
        'nameForbidden' => __('games.free_games.common.name_forbidden'),
        'nameInvalid' => __('games.free_games.common.name_invalid'),
        'editName' => __('games.free_games.common.edit_name'),
        'setName' => __('games.free_games.common.set_name'),
        'nameModalCopy' => __('games.free_games.common.name_modal_copy'),
        'saveName' => __('games.free_games.common.save_name'),
        'leaderboardLoading' => __('games.free_games.common.leaderboard_loading'),
        'leaderboardFailed' => __('games.free_games.common.leaderboard_failed'),
        'leaderboardAnonymous' => __('games.free_games.common.leaderboard_anonymous'),
        'leaderboardLevel' => __($ma.'.difficulty_of', ['level' => ':level']),
        'newRecord' => __('games.free_games.common.new_record'),
        'devtoolsPaused' => __('games.free_games.common.devtools_paused'),
        'go' => __($ma.'.go'),
        'exampleProgress' => __($ma.'.example_progress', ['current' => ':current', 'total' => ':total']),
        'shownProgress' => __($ma.'.shown_progress', ['current' => ':current', 'total' => ':total']),
        'answerPrompt' => __($ma.'.answer_prompt'),
        'stageName' => __($ma.'.stage_name', ['n' => ':n']),
        'stagesPassed' => __($ma.'.stages_passed', ['n' => ':n']),
        'modeSolo' => __($ma.'.method_individual'),
        'modeClass' => __($ma.'.method_group'),
        'opAdd' => __($ma.'.op_add'),
        'opSub' => __($ma.'.op_sub'),
        'opMultiply' => __($ma.'.op_multiply'),
        'opDivide' => __($ma.'.op_divide'),
        'modeAbacus' => __($ma.'.mode_abacus'),
        'rodLabel' => __($ma.'.rod_label', ['place' => ':place']),
        'digitChip' => __($ma.'.digit_chip', ['n' => ':n']),
        'sessionSummary' => __($ma.'.session_summary', ['examples' => ':examples', 'numbers' => ':numbers', 'digits' => ':digits', 'pause' => ':pause']),
        'sessionSummaryPair' => __($ma.'.session_summary_pair', ['examples' => ':examples', 'digits' => ':digits', 'pause' => ':pause']),
        'correctTitle' => __($ma.'.correct_title'),
        'wrongTitle' => __($ma.'.wrong_title'),
        'abacusLabel' => __($ma.'.abacus_label', ['value' => ':value']),
        'minusSpoken' => __($ma.'.minus_spoken', ['n' => ':n']),
        'stageClearedTitle' => __($ma.'.stage_cleared_title', ['n' => ':n']),
        'stageFailedTitle' => __($ma.'.stage_failed_title', ['n' => ':n']),
        'stageNext' => __($ma.'.stage_next', ['name' => ':name']),
        'stagePassRule' => __($ma.'.stage_pass_rule', ['n' => ':n']),
        'stageNumbers' => __($ma.'.stage_numbers', ['n' => ':n']),
        'summaryTitle' => __($ma.'.summary_title'),
        'reviewYours' => __($ma.'.review_yours', ['answer' => ':answer']),
        'nextExample' => __($ma.'.next_example'),
        'finish' => __($ma.'.finish'),
        'lawSimple' => __($ma.'.law_simple'),
        'lawFive' => __($ma.'.law_five'),
        'lawTen' => __($ma.'.law_ten'),
        'lawMix' => __($ma.'.law_mix'),
        'comboUnavailable' => __($ma.'.combo_unavailable'),
        'zoomReset' => __($ma.'.zoom_reset'),
        'scoreNotSaved' => __('games.free_games.common.score_not_saved'),
        'secondsShort' => __($ma.'.seconds_short'),
        'decimalMark' => $decimalMark,
        'toStages' => __($ma.'.to_stages'),
        'toSetup' => __($ma.'.to_setup'),
        'settingsName' => __('game_shell.settings_title'),
        'roundBlocked' => __('games.free_games.flags.start_failed'),
    ];
    $resultFacts = [
        'points' => ['label' => __('game_shell.score'), 'icon' => 'bolt'],
        'time' => ['label' => __('game_shell.time'), 'icon' => 'clock'],
        'record' => ['label' => __('game_shell.record'), 'icon' => 'trophy'],
        'level' => ['label' => __($ma.'.summary_tier'), 'icon' => 'gauge-high'],
    ];
@endphp

@push('head')
    @vite('resources/free-games/mental-arithmetic/entry.js')
    @include('partials.home-cards-play', ['game' => 'mental-arithmetic'])
    @include('partials.game-background')
@endpush

@section('content')
    <div class="free-game-app free-game-page free-game-fullscreen" data-free-game-page data-game="mental-arithmetic" data-screen="settings" data-guest-gate-seal>
        <h1 class="sr-only">{{ $title }}</h1>

        <template data-icon-template="correct"><x-menu.icon name="check" aria-hidden="true" /></template>
        <template data-icon-template="wrong"><x-menu.icon name="x" aria-hidden="true" /></template>
        <template data-icon-template="rank-top"><x-menu.icon name="ranking-star" aria-hidden="true" /></template>
        <template data-icon-template="rank-plain"><x-menu.icon name="hashtag" aria-hidden="true" /></template>

        <x-games.play-topbar :brand-href="$homeUrl">
            <x-slot:start>
                <a href="{{ $gamesUrl }}" class="game-play-topbar__action" id="ma-back"
                    aria-label="{{ __('games.back_to_games') }}" title="{{ __('games.back_to_games') }}">
                    <x-menu.icon name="chevron-left" aria-hidden="true" />
                </a>

                {{-- Aborting a running session is an action, not navigation: as a
                     link it was announced as a route to the hub, and a middle
                     click left the round instead of stopping it. --}}
                <button type="button" class="game-play-topbar__action" id="ma-back-abort" hidden
                    aria-label="{{ __($ma.'.to_stages') }}" title="{{ __($ma.'.to_stages') }}">
                    <x-menu.icon name="x" aria-hidden="true" />
                </button>

                <x-games.play-topbar-pill class="ma-stat ma-stat--record" id="ma-record" icon="trophy" :label="__('games.free_games.common.record')" hidden>
                    <strong id="high-score-val">0</strong>
                </x-games.play-topbar-pill>

                <x-games.play-topbar-pill class="ma-stat ma-stat--count" id="ma-progress" role="status" icon="layer-group" label="" hidden>
                    <span class="sr-only" id="ma-progress-label"></span>
                    <strong id="ma-progress-value" aria-hidden="true"></strong>
                </x-games.play-topbar-pill>
            </x-slot:start>
            <x-slot:end>
                <x-games.play-topbar-pill class="ma-stat ma-stat--score" icon="bolt" :label="__('games.free_games.common.score')">
                    <strong id="score-val">0</strong>
                </x-games.play-topbar-pill>
                <button type="button" class="free-game-identity" id="edit-name-btn" aria-haspopup="dialog" aria-controls="name-modal"
                    title="{{ __('games.free_games.common.edit_name') }}">
                    <span class="free-game-identity__leading" aria-hidden="true">
                        <x-menu.icon name="user-profile" aria-hidden="true" />
                    </span>
                    <span class="free-game-identity__content">
                        <span class="free-game-identity__label">{{ __('games.free_games.common.name') }}</span>
                        <span class="free-game-identity__name" id="player-display-name">{{ $currentUsername ?: __('games.free_games.common.name_placeholder') }}</span>
                    </span>
                    <span class="free-game-identity__edit" aria-hidden="true">
                        <x-menu.icon name="edit" aria-hidden="true" />
                    </span>
                </button>
            </x-slot:end>
        </x-games.play-topbar>

        <div class="free-game-shell" id="ma-shell" tabindex="-1">
            {{-- ============ SETTINGS PANEL ============ --}}
            <x-game.setup-steps class="ma-setup" id="ma-settings" :title="$title" :subtitle="__($ma.'.start_subtitle')" :steps="$setupSteps">
                <x-game.setup-step name="mode" :ask="__($ma.'.ask_mode')">
                    <x-game.setup-options class="ma-modes" step="mode">
                        <x-game.setup-option class="ma-mode" name="ma-method" value="individual" checked>
                            <span class="ma-mode__art"><img src="{{ asset('images/games/mental-arithmetic/setup/solo.webp') }}" alt="" width="256" height="254"></span>
                            <span class="ma-mode__text">
                                <span class="ma-mode__name">{{ __($ma.'.method_individual') }}</span>
                                <span class="ma-mode__line">{{ __($ma.'.method_individual_hint') }}</span>
                            </span>
                        </x-game.setup-option>
                        <x-game.setup-option class="ma-mode" name="ma-method" value="group">
                            <span class="ma-mode__art"><img src="{{ asset('images/games/mental-arithmetic/setup/class.webp') }}" alt="" width="288" height="275"></span>
                            <span class="ma-mode__text">
                                <span class="ma-mode__name">{{ __($ma.'.method_group') }}</span>
                                <span class="ma-mode__line">{{ __($ma.'.method_group_hint') }}</span>
                            </span>
                        </x-game.setup-option>
                        <x-game.setup-option class="ma-mode" name="ma-method" value="abacus">
                            <span class="ma-mode__art" data-ma-sample="137"></span>
                            <span class="ma-mode__text">
                                <span class="ma-mode__name">{{ __($ma.'.mode_abacus') }}</span>
                                <span class="ma-mode__line">{{ __($ma.'.mode_abacus_hint') }}</span>
                            </span>
                        </x-game.setup-option>
                    </x-game.setup-options>
                </x-game.setup-step>

                <x-game.setup-step name="exercise" :ask="__($ma.'.ask_exercise')">
                    <x-game.setup-options class="ma-exercises" step="exercise">
                        @foreach ($techniques as $technique)
                            <x-game.setup-option class="ma-exercise" name="ma-exercise" :value="$technique['law']" :checked="$loop->first">
                                <span class="ma-exercise__art" data-ma-sample="{{ $technique['sample'] }}"></span>
                                <span class="ma-exercise__text">
                                    <span class="ma-exercise__name">{{ __($ma.'.law_'.$technique['law']) }}</span>
                                    <span class="ma-exercise__passed" data-ma-passed="{{ $technique['law'] }}"></span>
                                    <span class="ma-exercise__rule">{{ __($ma.'.rule_'.$technique['law']) }}</span>
                                    <span class="ma-exercise__formula">{{ $technique['formula'] }}</span>
                                </span>
                            </x-game.setup-option>
                        @endforeach
                        <x-game.setup-option class="ma-exercise ma-exercise--own" name="ma-exercise" value="custom">
                            <x-menu.icon name="settings" class="ma-exercise__icon" aria-hidden="true" />
                            <span class="ma-exercise__text">
                                <span class="ma-exercise__name">{{ __($ma.'.custom') }}</span>
                                <span class="ma-exercise__rule">{{ __($ma.'.custom_hint') }}</span>
                            </span>
                        </x-game.setup-option>
                    </x-game.setup-options>
                </x-game.setup-step>

                <x-game.setup-step name="stage" :ask="__($ma.'.ask_stage')">
                    <x-game.setup-options class="ma-stages" id="ma-stages" step="stage">
                        @foreach (range(1, 3) as $slot)
                            <x-game.setup-option class="ma-stage-opt" name="ma-stage" :value="$slot" :checked="$loop->first">
                                <span class="ma-stage-opt__num" data-ma-stage="num" aria-hidden="true"></span>
                                <span class="sr-only" data-ma-stage="name"></span>
                                <span class="ma-stage-opt__numbers" data-ma-stage="numbers"></span>
                                <span class="ma-stage-opt__pace" data-ma-stage="pace"></span>
                                <span class="ma-stage-opt__done" data-ma-stage="done" hidden>
                                    <x-menu.icon name="check" aria-hidden="true" />
                                    <span class="sr-only">{{ __($ma.'.stage_passed') }}</span>
                                </span>
                            </x-game.setup-option>
                        @endforeach
                    </x-game.setup-options>
                </x-game.setup-step>

                <x-game.setup-step name="operations" :ask="__($ma.'.ask_operations')">
                    <x-game.setup-options class="ma-ops" id="ma-ops" step="operations" role="group">
                        @foreach (['add' => 'plus', 'sub' => 'minus', 'multiply' => 'x', 'divide' => 'math-divide'] as $op => $icon)
                            <x-game.setup-option class="ma-op" type="checkbox" name="ma-op" :value="$op">
                                <x-menu.icon :name="$icon" class="ma-op__icon" aria-hidden="true" />
                                <span>{{ __($ma.'.op_'.$op) }}</span>
                            </x-game.setup-option>
                        @endforeach
                    </x-game.setup-options>
                    <x-game.setup-options class="ma-laws" id="ma-law-section" :label="__($ma.'.law')">
                        @foreach (['simple', 'five', 'ten', 'mix'] as $law)
                            <x-game.setup-option name="ma-law" :value="$law">{{ __($ma.'.law_'.$law) }}</x-game.setup-option>
                        @endforeach
                    </x-game.setup-options>
                    @foreach (['five' => 4, 'ten' => 9] as $formula => $count)
                        <x-game.setup-options class="ma-formulas" id="ma-{{ $formula }}-field" role="group" :label="__($ma.'.'.$formula.'_formulas')">
                            <x-game.setup-option class="ma-formulas__any" type="checkbox" name="ma-{{ $formula }}" value="any">{{ __($ma.'.any_formula') }}</x-game.setup-option>
                            @foreach (range(1, $count) as $n)
                                <x-game.setup-option type="checkbox" name="ma-{{ $formula }}" :value="$n">{{ $n }}</x-game.setup-option>
                            @endforeach
                        </x-game.setup-options>
                    @endforeach
                </x-game.setup-step>

                <x-game.setup-step name="numbers" :ask="__($ma.'.ask_numbers')">
                    <x-game.setup-options class="ma-digits" :label="__($ma.'.digits')">
                        @foreach ([1 => '0–9', 2 => '10–99', 3 => '100–999'] as $digits => $range)
                            <x-game.setup-option class="ma-digit" name="ma-digits" :value="$digits">
                                <span class="ma-digit__range">{{ $range }}</span>
                                <span class="ma-digit__name">{{ __($ma.'.digit_chip', ['n' => $digits]) }}</span>
                            </x-game.setup-option>
                        @endforeach
                    </x-game.setup-options>
                    <x-game.setup-options class="ma-counts" id="ma-numbers-section" :label="__($ma.'.numbers_count')">
                        @foreach ([2, 3, 4, 5, 7, 10, 15, 20] as $n)
                            <x-game.setup-option name="ma-numbers" :value="$n">{{ $n }}</x-game.setup-option>
                        @endforeach
                    </x-game.setup-options>
                </x-game.setup-step>

                <x-game.setup-step name="pace" :ask="__($ma.'.ask_pace')">
                    <x-game.setup-options class="ma-pace" :label="__($ma.'.pause')">
                        @foreach ([500 => '0'.$decimalMark.'5', 1000 => '1', 1500 => '1'.$decimalMark.'5', 2000 => '2', 3000 => '3', 4000 => '4'] as $ms => $seconds)
                            <x-game.setup-option name="ma-pause" :value="$ms">{{ $seconds }}&nbsp;{{ __($ma.'.seconds_short') }}</x-game.setup-option>
                        @endforeach
                    </x-game.setup-options>
                    <x-game.setup-options class="ma-pace" :label="__($ma.'.examples_count')">
                        @foreach ([5, 10, 15, 20, 30, 40] as $n)
                            <x-game.setup-option name="ma-examples" :value="$n">{{ $n }}</x-game.setup-option>
                        @endforeach
                    </x-game.setup-options>
                </x-game.setup-step>

                <x-slot:alert id="ma-start-hint" role="alert" hidden></x-slot:alert>
                <x-slot:note id="ma-start-summary"></x-slot:note>
                <x-slot:finish>
                    <button type="button" class="setup-steps__main" id="ma-start-btn" data-guest-gate-play>
                        <x-menu.icon name="play" aria-hidden="true" />
                        {{ __($ma.'.start') }}
                    </button>
                    <button type="button" class="setup-steps__main" id="ma-abacus-open" hidden>{{ __($ma.'.open_abacus') }}</button>
                </x-slot:finish>
            </x-game.setup-steps>

            <div class="ma-abacus-panel" id="ma-abacus-panel" data-rods-count="{{ __($ma.'.rods_count', ['n' => ':n']) }}" hidden>
                <p class="ma-abacus-panel__total">
                    <span class="sr-only">{{ __($ma.'.abacus_total') }}</span>
                    <strong id="ma-abacus-total">0</strong>
                </p>
                <div class="ma-abacus-panel__board" id="ma-abacus-board"></div>
                <div class="ma-abacus-panel__tools">
                    <div class="ma-abacus-rods" role="group" aria-labelledby="ma-abacus-rods-label">
                        <span class="ma-abacus-rods__label" id="ma-abacus-rods-label">{{ __($ma.'.rods') }}</span>
                        <div class="ma-abacus-rods__stepper">
                            <button type="button" class="ma-abacus-rods__btn" id="ma-abacus-rod-remove" aria-label="{{ __($ma.'.rod_remove') }}" title="{{ __($ma.'.rod_remove') }}">
                                <x-menu.icon name="minus" aria-hidden="true" />
                            </button>
                            <strong class="ma-abacus-rods__count" id="ma-abacus-rod-count" aria-hidden="true"></strong>
                            <button type="button" class="ma-abacus-rods__btn" id="ma-abacus-rod-add" aria-label="{{ __($ma.'.rod_add') }}" title="{{ __($ma.'.rod_add') }}">
                                <x-menu.icon name="plus" aria-hidden="true" />
                            </button>
                        </div>
                    </div>
                    <button type="button" class="ma-abacus-clear" id="ma-abacus-clear" aria-disabled="true" title="{{ __($ma.'.abacus_clear') }}">
                        <x-menu.icon name="refresh" aria-hidden="true" />
                        <span>{{ __($ma.'.abacus_clear') }}</span>
                    </button>
                </div>
                <p class="sr-only" id="ma-abacus-spoken" role="status"></p>
            </div>

            {{-- ============ STAGE ============ --}}
            <div class="ma-stage" id="ma-stage" hidden>
                <div class="ma-board" id="ma-board">
                    <div class="ma-countdown" id="ma-countdown" hidden>
                        <span class="ma-countdown__num" id="ma-countdown-num">3</span>
                    </div>

                    <div class="ma-flash" id="ma-flash" hidden>
                        <div class="ma-flash__row">
                            <div class="ma-flash__abacus" id="ma-flash-abacus" aria-hidden="true" hidden></div>
                            <span class="ma-term" id="ma-term" aria-hidden="true"></span>
                        </div>
                        <div class="ma-dots" id="ma-dots" aria-hidden="true"></div>
                        <p class="sr-only" id="ma-term-spoken" aria-live="assertive"></p>
                    </div>

                    <div class="ma-answer" id="ma-answer" hidden>
                        <div class="ma-answer__ask">
                            <p class="ma-answer__prompt" id="ma-answer-prompt">{{ __($ma.'.answer_prompt') }}</p>
                            <input type="text" class="ma-answer__input" id="ma-answer-input" inputmode="none" autocomplete="off" aria-label="{{ __($ma.'.answer_prompt') }}">
                        </div>
                        <div class="ma-keypad" id="ma-keypad">
                            @foreach (range(1, 9) as $digit)
                                <button type="button" class="ma-key" data-key="{{ $digit }}">{{ $digit }}</button>
                            @endforeach
                            <button type="button" class="ma-key ma-key--del" data-key="del" aria-label="{{ __($ma.'.backspace') }}"><x-menu.icon name="delete-left" aria-hidden="true" /></button>
                            <button type="button" class="ma-key" data-key="0">0</button>
                            <button type="button" class="ma-key ma-key--ok" id="ma-answer-ok" data-key="ok" aria-disabled="true" aria-label="{{ __($ma.'.submit_answer') }}" title="{{ __($ma.'.submit_answer') }}"><x-menu.icon name="check" aria-hidden="true" /></button>
                        </div>
                    </div>

                    <div class="ma-feedback" id="ma-feedback" hidden>
                        <div class="ma-feedback__live" aria-live="assertive">
                            <div class="ma-feedback__head">
                                <span class="ma-feedback__icon" id="ma-feedback-icon" aria-hidden="true"></span>
                                <span class="ma-feedback__title" id="ma-feedback-title"></span>
                            </div>
                            <div class="ma-feedback__tiles" id="ma-feedback-tiles">
                                <div class="ma-answer-tile ma-answer-tile--given">
                                    <span class="ma-answer-tile__label">{{ __($ma.'.your_answer') }}</span>
                                    <strong class="ma-answer-tile__value" id="ma-feedback-given"></strong>
                                </div>
                                <div class="ma-answer-tile ma-answer-tile--correct">
                                    <span class="ma-answer-tile__label">{{ __($ma.'.correct_answer') }}</span>
                                    <strong class="ma-answer-tile__value" id="ma-feedback-answer"></strong>
                                </div>
                            </div>
                        </div>
                        <div class="ma-feedback__abacus" id="ma-feedback-abacus"></div>
                        <div class="ma-chain" id="ma-feedback-chain"></div>
                        <button type="button" class="ready-btn ma-play-btn" id="ma-feedback-next" aria-describedby="ma-feedback-title ma-feedback-tiles ma-feedback-chain">
                            <span id="ma-feedback-next-label">{{ __($ma.'.continue') }}</span>
                        </button>
                    </div>

                    <div class="ma-ask" id="ma-ask" hidden>
                        <span class="ma-ask__mark" aria-hidden="true">?</span>
                        <button type="button" class="ready-btn ma-play-btn" id="ma-ask-btn">
                            <x-menu.icon name="eye" aria-hidden="true" />
                            <span>{{ __($ma.'.show_answer') }}</span>
                        </button>
                    </div>

                    <div class="ma-reveal" id="ma-reveal" hidden>
                        <div class="ma-reveal__live" aria-live="assertive">
                            <div class="ma-reveal__row">
                                <div class="ma-reveal__abacus" id="ma-reveal-abacus"></div>
                                <strong class="ma-reveal__value" id="ma-reveal-value"></strong>
                            </div>
                            <div class="ma-chain" id="ma-reveal-chain"></div>
                        </div>
                        <button type="button" class="ready-btn ma-play-btn" id="ma-reveal-next" aria-describedby="ma-reveal-value ma-reveal-chain">
                            <span id="ma-reveal-next-label">{{ __($ma.'.next_example') }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="view-controls view-controls--card is-collapsed" id="ma-view-controls">
            <div class="view-group view-group--primary">
                <a class="view-home-btn" href="{{ $gamesUrl }}" aria-label="{{ __('games.free_games.common.home') }}" title="{{ __('games.free_games.common.home') }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                </a>
                <button type="button" class="view-settings-btn" id="ma-view-settings" aria-expanded="false" aria-controls="ma-zoom-group" aria-label="{{ __($ma.'.view_settings') }}" title="{{ __($ma.'.view_settings') }}">
                    <x-menu.icon name="settings" aria-hidden="true" />
                </button>
            </div>

            <x-game.settings-card id="ma-zoom-group">
                <x-game.settings-stepper tone="sound" icon="volume-high" :label="__('game_shell.sound')" label-id="ma-sound-label" value="35%" value-id="ma-vol-label">
                    <x-slot:lead>
                        <button class="view-btn game-settings__sound" id="ma-sound-toggle" type="button" role="switch" aria-checked="true" aria-labelledby="ma-sound-label" data-audio-state="on">
                            <x-menu.icon name="volume-high" class="audio-icon audio-icon--on" aria-hidden="true" />
                            <x-menu.icon name="volume-off" class="audio-icon audio-icon--off" aria-hidden="true" />
                        </button>
                    </x-slot:lead>
                    <x-slot:down id="ma-vol-down" aria-label="{{ __('game_shell.volume_down') }}" title="{{ __('game_shell.volume_down') }}"></x-slot:down>
                    <x-slot:up id="ma-vol-up" aria-label="{{ __('game_shell.volume_up') }}" title="{{ __('game_shell.volume_up') }}"></x-slot:up>
                </x-game.settings-stepper>

                <x-game.settings-stepper id="ma-size-row" tone="size" icon="magnifying-glass-plus" :label="__('game_shell.size')" value="100%" value-id="ma-zoom-label">
                    <x-slot:down id="ma-zoom-out" aria-label="{{ __('game_shell.zoom_out') }}" title="{{ __('game_shell.zoom_out') }}"></x-slot:down>
                    <x-slot:up id="ma-zoom-in" aria-label="{{ __('game_shell.zoom_in') }}" title="{{ __('game_shell.zoom_in') }}"></x-slot:up>
                </x-game.settings-stepper>

                <x-game.settings-switch id="ma-fullscreen" tone="screen" icon="fullscreen-enter" :label="__('game_shell.fullscreen')" />

                <x-game.settings-action id="ma-leaderboard-btn" tone="music" icon="trophy" :label="__('game_shell.leaderboard')" aria-haspopup="dialog" aria-controls="leaderboard-modal" />

                <x-game.settings-ground />
            </x-game.settings-card>
        </div>

        {{-- ============ NAME MODAL ============ --}}
        <div id="name-modal" class="modal-overlay modal-overlay--secondary" role="dialog" aria-modal="true" aria-labelledby="name-modal-title" aria-hidden="true" tabindex="-1" inert>
            <div class="modal-card name-modal-card">
                <button type="button" class="modal-close" data-name-modal-close aria-label="{{ __('games.free_games.common.close_name_modal') }}">
                    <x-menu.icon name="x" aria-hidden="true" />
                </button>

                <div class="modal-icon">
                    <x-menu.icon name="edit" aria-hidden="true" />
                </div>

                <h2 class="modal-title" id="name-modal-title">{{ __('games.free_games.common.edit_name') }}</h2>
                <p class="name-modal-copy">{{ __('games.free_games.common.name_modal_copy') }}</p>

                <label class="player-name-label" for="player-name">{{ __('games.free_games.common.name') }}</label>
                <div class="leaderboard-input">
                    <x-menu.icon name="user-profile" aria-hidden="true" />
                    <input type="text" class="ym-disable-keys" id="player-name" aria-describedby="player-name-hint" value="{{ $currentUsername }}" placeholder="{{ __('games.free_games.common.name_placeholder') }}" maxlength="64" autocomplete="nickname">
                </div>
                <div class="leaderboard-hint" id="player-name-hint" aria-live="polite">{{ __('games.free_games.common.name_hint') }}</div>

                <div class="modal-buttons">
                    <button type="button" class="home-btn" data-name-modal-close>{{ __('games.delete_cancel_btn') }}</button>
                    <button type="button" class="ready-btn" id="name-modal-save-btn">{{ __('games.free_games.common.save_name') }}</button>
                </div>
            </div>
        </div>

        <x-game.result-window id="resultWindow" class="ma-result game-result--split" :eyebrow="__('game_shell.result_over')" :score="__('game_shell.correct')" :facts="$resultFacts" :detail-label="__('game_shell.answers')" copy>
            <x-slot:detail>
                <ol class="ma-review" id="ma-review-list"></ol>
            </x-slot:detail>

            <x-slot:actions>
                <button class="game-result__action game-result__action--main" id="ma-next-stage-btn" type="button" data-result-main hidden>
                    <x-menu.icon name="arrow-right" aria-hidden="true" />
                    <span>{{ __($ma.'.next_stage') }}</span>
                </button>
                <button class="game-result__action" id="ma-again-btn" type="button" data-result-main>
                    <x-menu.icon name="refresh" aria-hidden="true" />
                    <span>{{ __('game_shell.play_again') }}</span>
                </button>
                <button class="game-result__action" id="ma-to-settings-btn" type="button">
                    <x-menu.icon name="list" aria-hidden="true" />
                    <span id="ma-to-settings-label">{{ __($ma.'.to_stages') }}</span>
                </button>
            </x-slot:actions>

            <x-slot:notice>
                <div class="game-result__notice">
                    <x-menu.icon name="warning" aria-hidden="true" />
                    <p id="ma-submit-error" role="alert" hidden></p>
                </div>
            </x-slot:notice>
        </x-game.result-window>

        {{-- ============ LEADERBOARD MODAL ============ --}}
        <div id="leaderboard-modal" class="modal-overlay modal-overlay--secondary" role="dialog" aria-modal="true" aria-labelledby="leaderboard-modal-title" aria-hidden="true" tabindex="-1" inert>
            <div class="modal-card free-game-leaderboard-card">
                <button type="button" class="modal-close" data-modal-close aria-label="{{ __('games.free_games.common.close_modal') }}">
                    <x-menu.icon name="x" aria-hidden="true" />
                </button>
                <div class="free-game-leaderboard-modal__head">
                    <div class="leaderboard-title" id="leaderboard-modal-title">
                        <x-menu.icon name="trophy" aria-hidden="true" />
                        {{ __('games.free_games.common.leaderboard_title') }}
                    </div>
                    <div class="leaderboard-subtitle">{{ __($ma.'.leaderboard_tagline') }}</div>
                </div>
                <div class="leaderboard-status-slot"><div class="leaderboard-status" id="leaderboard-status" role="status">{{ __('games.free_games.common.leaderboard_loading') }}</div></div>
                <div class="leaderboard-scroll free-game-leaderboard-scroll">
                    <div class="leaderboard-list" id="leaderboard-list"></div>
                    <div class="leaderboard-empty free-game-empty" id="leaderboard-empty">
                        <span class="free-game-empty__icon" aria-hidden="true">
                            <x-menu.icon name="trophy" aria-hidden="true" />
                        </span>
                        <span class="free-game-empty__text">{{ __('games.free_games.common.leaderboard_empty') }}</span>
                    </div>
                </div>
                <a href="{{ Localization::path('/games/ratings') }}?tab={{ $gameKey }}" class="mt-3 inline-flex min-h-10 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5" data-rankings-link>
                    <x-menu.icon name="trophy" class="h-4 w-4" aria-hidden="true" />
                    {{ __('games.free_games.rankings.see_all') }}
                </a>
            </div>
        </div>
    </div>

    <section class="free-game-about mt-8 rounded-2xl border border-gray-100 bg-gray-50/70 p-4 dark:border-gray-800 dark:bg-white/[0.02]">
        <div class="flex items-start gap-2">
            <x-menu.icon name="info" class="mt-0.5 h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
            <h2 class="min-w-0 text-base font-semibold text-gray-900 dark:text-white/90">{{ __('games.free_game_about.mental_arithmetic.title') }}</h2>
        </div>

        <div class="mt-3 max-w-3xl space-y-3 text-sm leading-7 text-gray-500 dark:text-gray-400">
            <p>{{ __('games.free_game_about.mental_arithmetic.what') }}</p>
            <p>{{ __('games.free_game_about.mental_arithmetic.who') }}</p>
        </div>
    </section>
    <x-game.guest-gate :state="$guestGate ?? null" />

@endsection

@push('scripts')
    <script nonce="{{ $cspNonce }}">
        window.__FREE_GAME_CONFIG__ = {
            leaderboardUrl: @json(route('games.free.rankings', ['locale' => app()->getLocale(), 'game' => 'mental-arithmetic']), \App\Support\Json::SCRIPT),
            roundUrl: @json(route('games.free.rounds', ['locale' => app()->getLocale(), 'game' => 'mental-arithmetic']), \App\Support\Json::SCRIPT),
            progressUrl: @json(route('games.free.progress', ['locale' => app()->getLocale(), 'game' => 'mental-arithmetic']), \App\Support\Json::SCRIPT),
            analyticsUrl: @json(route('games.free.analytics', ['locale' => app()->getLocale(), 'game' => 'mental-arithmetic']), \App\Support\Json::SCRIPT),
            playTokenUrl: @json(route('games.free.play-token', ['locale' => app()->getLocale(), 'game' => 'mental-arithmetic']), \App\Support\Json::SCRIPT),
            badWordsUrl: @json(route('games.free.bad-words', ['locale' => app()->getLocale()]), \App\Support\Json::SCRIPT),
            assetBase: @json(asset($gameConfig['asset_base']), \App\Support\Json::SCRIPT),
            securityEnabled: @json((bool) config('edugames.security.frontend_enabled', false)),
            locale: @json(app()->getLocale(), \App\Support\Json::SCRIPT),
            initialLeaderboard: @json($leaderboardSnapshot, \App\Support\Json::SCRIPT),
            i18n: @json($i18n, \App\Support\Json::SCRIPT),
        };
        const CURRENT_USER = @json($currentUsername, \App\Support\Json::SCRIPT);
        const CSRF_TOKEN = @json(csrf_token(), \App\Support\Json::SCRIPT);
        const LEADERBOARD_API = @json(route('games.free.rankings', ['locale' => app()->getLocale(), 'game' => 'mental-arithmetic']), \App\Support\Json::SCRIPT);
        let MENTAL_PLAY_TOKEN = @json($playToken, \App\Support\Json::SCRIPT);
    </script>
@endpush
