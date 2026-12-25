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
    $stageRows = [
        [1, 'simple', 1, 3, 3000],
        [2, 'simple', 1, 5, 2000],
        [3, 'simple', 2, 5, 1500],
        [4, 'five', 1, 3, 3000],
        [5, 'five', 1, 5, 2000],
        [6, 'five', 2, 5, 1500],
        [7, 'ten', 1, 3, 3000],
        [8, 'ten', 1, 5, 2000],
        [9, 'ten', 2, 5, 1500],
        [10, 'mix', 1, 5, 2000],
        [11, 'mix', 2, 5, 1500],
        [12, 'mix', 2, 10, 1000],
    ];
    $stageGroups = [
        ['law' => 'simple', 'formula' => '2 + 1'],
        ['law' => 'five', 'formula' => '+4 = +5 − 1'],
        ['law' => 'ten', 'formula' => '+9 = +10 − 1'],
        ['law' => 'mix', 'formula' => '+6 = +10 − 5 + 1'],
    ];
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
        'zoomIn' => __($ma.'.zoom_in'),
        'zoomOut' => __($ma.'.zoom_out'),
        'zoomReset' => __($ma.'.zoom_reset'),
        'scoreNotSaved' => __('games.free_games.common.score_not_saved'),
        'fullscreenEnter' => __($ma.'.fullscreen_enter'),
        'fullscreenExit' => __($ma.'.fullscreen_exit'),
        'viewSettings' => __($ma.'.view_settings'),
        'soundOn' => __($ma.'.sound_on'),
        'soundOff' => __($ma.'.sound_off'),
        'secondsShort' => __($ma.'.seconds_short'),
        'roundBlocked' => __('games.free_games.flags.start_failed'),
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

        {{-- The shell never scales: it owns the pinned chrome and measures the space
             the stage may occupy. Only .ma-stage carries --game-scale. --}}
        <div class="free-game-shell" id="ma-shell" tabindex="-1">
            {{-- ============ SETTINGS PANEL ============ --}}
            <div class="free-game-settings ma-start" id="ma-settings">
                <div class="free-game-settings__head">
                    <span class="free-game-settings__icon" aria-hidden="true">
                        <x-menu.icon name="calculator" aria-hidden="true" />
                    </span>
                    <div class="free-game-settings__heading">
                        <h2 class="free-game-settings__title">{{ $title }}</h2>
                        <p class="free-game-settings__subtitle">{{ __($ma.'.start_subtitle') }}</p>
                    </div>
                </div>

                <div class="ma-mode">
                    <div class="ma-method ma-method--segmented" role="radiogroup" aria-label="{{ __($ma.'.method') }}"
                        data-hint-individual="{{ __($ma.'.method_individual_hint') }}"
                        data-hint-group="{{ __($ma.'.method_group_hint') }}"
                        data-hint-abacus="{{ __($ma.'.mode_abacus_hint') }}">
                        <label class="ma-method__opt">
                            <input type="radio" name="ma-method" value="individual" checked>
                            <x-menu.icon name="user-profile" class="ma-method__icon" aria-hidden="true" />
                            <span class="ma-method__name">{{ __($ma.'.method_individual') }}</span>
                        </label>
                        <label class="ma-method__opt">
                            <input type="radio" name="ma-method" value="group">
                            <x-menu.icon name="users" class="ma-method__icon" aria-hidden="true" />
                            <span class="ma-method__name">{{ __($ma.'.method_group') }}</span>
                        </label>
                        <label class="ma-method__opt">
                            <input type="radio" name="ma-method" value="abacus">
                            <x-menu.icon name="abacus" class="ma-method__icon" aria-hidden="true" />
                            <span class="ma-method__name">{{ __($ma.'.mode_abacus') }}</span>
                        </label>
                    </div>
                    <p class="ma-method__hint" id="ma-method-hint">{{ __($ma.'.method_individual_hint') }}</p>
                </div>

                <div class="ma-abacus-panel" id="ma-abacus-panel" hidden>
                    <div class="ma-abacus-panel__board" id="ma-abacus-board"></div>
                    <div class="ma-abacus-panel__foot">
                        <div class="ma-abacus-panel__total">
                            <span class="ma-abacus-panel__label">{{ __($ma.'.abacus_total') }}</span>
                            <strong class="ma-abacus-panel__value" id="ma-abacus-total" aria-live="polite" aria-atomic="true">0</strong>
                        </div>
                        <button type="button" class="ma-abacus-clear" id="ma-abacus-clear" aria-disabled="true">
                            <x-menu.icon name="refresh" aria-hidden="true" />
                            {{ __($ma.'.abacus_clear') }}
                        </button>
                    </div>
                </div>

                <fieldset class="ma-stages" id="ma-stages">
                    <legend class="sr-only">{{ __($ma.'.stages') }}</legend>
                    @foreach ($stageGroups as $group)
                        <div class="ma-group" data-law="{{ $group['law'] }}">
                            <div class="ma-group__head">
                                <h3 class="ma-group__name">{{ __($ma.'.law_'.$group['law']) }}</h3>
                                <span class="ma-group__formula">{{ $group['formula'] }}</span>
                            </div>
                            <p class="ma-group__rule">{{ __($ma.'.rule_'.$group['law']) }}</p>
                            <div class="ma-group__stages">
                                @foreach ($stageRows as [$n, $law, $digits, $numbers])
                                    @if ($law === $group['law'])
                                        @php($variant = $digits === 2 && $numbers === 5 ? __($ma.'.digit_chip', ['n' => 2]) : __($ma.'.stage_numbers', ['n' => $numbers]))
                                        <label class="ma-stage-opt">
                                            <input type="radio" name="ma-stage" value="{{ $n }}" @checked($n === 1)>
                                            <span class="ma-stage-opt__num" aria-hidden="true">{{ $n }}</span>
                                            <span class="ma-stage-opt__variant" aria-hidden="true">{{ $variant }}</span>
                                            <span class="sr-only">{{ __($ma.'.stage_name', ['n' => $n]) }}, {{ __($ma.'.law_'.$law) }}, {{ $variant }}</span>
                                            <span class="ma-stage-opt__done" hidden>
                                                <x-menu.icon name="check" aria-hidden="true" />
                                                <span class="sr-only">, {{ __($ma.'.stage_passed') }}</span>
                                            </span>
                                        </label>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </fieldset>

                <button type="button" class="ma-custom-toggle" id="ma-custom-toggle" aria-expanded="false" aria-controls="ma-custom">
                    <x-menu.icon name="settings" aria-hidden="true" />
                    <span>{{ __($ma.'.custom') }}</span>
                    <x-menu.icon name="chevron-down" class="ma-custom-toggle__chevron" aria-hidden="true" />
                </button>

                <div class="ma-custom" id="ma-custom" hidden>
                    <div class="ma-row" id="ma-ops-row">
                        <span class="ma-row__label"><x-menu.icon name="calculator" aria-hidden="true" />{{ __($ma.'.operation') }}</span>
                        <div class="ma-chips ma-ops" id="ma-ops" role="group" aria-label="{{ __($ma.'.operation') }}">
                            <button type="button" class="ma-chip is-active" data-op="add" aria-pressed="true">{{ __($ma.'.op_add') }}</button>
                            <button type="button" class="ma-chip is-active" data-op="sub" aria-pressed="true">{{ __($ma.'.op_sub') }}</button>
                            <button type="button" class="ma-chip" data-op="multiply" aria-pressed="false">{{ __($ma.'.op_multiply') }}</button>
                            <button type="button" class="ma-chip" data-op="divide" aria-pressed="false">{{ __($ma.'.op_divide') }}</button>
                        </div>
                    </div>

                    <div class="ma-row ma-addsub-only" id="ma-law-section">
                        <span class="ma-row__label"><x-menu.icon name="shapes" aria-hidden="true" />{{ __($ma.'.law') }}</span>
                        <div class="ma-chips ma-law" role="radiogroup" aria-label="{{ __($ma.'.law') }}">
                            <label class="ma-chip ma-chip--radio"><input type="radio" name="ma-law" value="simple" checked><span>{{ __($ma.'.law_simple') }}</span></label>
                            <label class="ma-chip ma-chip--radio"><input type="radio" name="ma-law" value="five"><span>{{ __($ma.'.law_five') }}</span></label>
                            <label class="ma-chip ma-chip--radio"><input type="radio" name="ma-law" value="ten"><span>{{ __($ma.'.law_ten') }}</span></label>
                            <label class="ma-chip ma-chip--radio"><input type="radio" name="ma-law" value="mix"><span>{{ __($ma.'.law_mix') }}</span></label>
                        </div>
                    </div>

                    <div class="ma-row ma-addsub-only" id="ma-five-field">
                        <span class="ma-row__label"><x-menu.icon name="shapes" aria-hidden="true" />{{ __($ma.'.five_formulas') }}</span>
                        <div class="ma-chips ma-formulas" id="ma-five-chips" role="group" aria-label="{{ __($ma.'.five_formulas') }}">
                            <button type="button" class="ma-chip ma-chip--sm is-active" data-any="1" aria-pressed="true">{{ __($ma.'.any_formula') }}</button>
                            @for ($n = 1; $n <= 4; $n++)
                                <button type="button" class="ma-chip ma-chip--sm" data-formula="{{ $n }}" aria-pressed="false">{{ $n }}</button>
                            @endfor
                        </div>
                    </div>

                    <div class="ma-row ma-addsub-only" id="ma-ten-field">
                        <span class="ma-row__label"><x-menu.icon name="shapes" aria-hidden="true" />{{ __($ma.'.ten_formulas') }}</span>
                        <div class="ma-chips ma-formulas" id="ma-ten-chips" role="group" aria-label="{{ __($ma.'.ten_formulas') }}">
                            <button type="button" class="ma-chip ma-chip--sm is-active" data-any="1" aria-pressed="true">{{ __($ma.'.any_formula') }}</button>
                            @for ($n = 1; $n <= 9; $n++)
                                <button type="button" class="ma-chip ma-chip--sm" data-formula="{{ $n }}" aria-pressed="false">{{ $n }}</button>
                            @endfor
                        </div>
                    </div>

                    <div class="ma-row" id="ma-digits-row">
                        <span class="ma-row__label"><x-menu.icon name="hashtag" aria-hidden="true" />{{ __($ma.'.digits') }}</span>
                        <div class="ma-chips ma-digits" id="ma-digits-chips" role="group" aria-label="{{ __($ma.'.digits') }}">
                            <button type="button" class="ma-chip is-active" data-value="1" aria-pressed="true">{{ __($ma.'.digit_chip', ['n' => 1]) }}</button>
                            <button type="button" class="ma-chip" data-value="2" aria-pressed="false">{{ __($ma.'.digit_chip', ['n' => 2]) }}</button>
                            <button type="button" class="ma-chip ma-addsub-only" data-value="3" aria-pressed="false">{{ __($ma.'.digit_chip', ['n' => 3]) }}</button>
                        </div>
                    </div>

                    <div class="ma-row ma-addsub-only" id="ma-numbers-section">
                        <span class="ma-row__label"><x-menu.icon name="link" aria-hidden="true" />{{ __($ma.'.numbers_count') }}</span>
                        <div class="ma-chips" id="ma-numbers-chips" role="group" aria-label="{{ __($ma.'.numbers_count') }}">
                            @foreach ([2, 3, 4, 5, 7, 10, 15, 20] as $n)
                                <button type="button" class="ma-chip{{ $n === 3 ? ' is-active' : '' }}" data-value="{{ $n }}" aria-pressed="{{ $n === 3 ? 'true' : 'false' }}">{{ $n }}</button>
                            @endforeach
                        </div>
                    </div>

                    <div class="ma-row" id="ma-examples-row">
                        <span class="ma-row__label"><x-menu.icon name="layer-group" aria-hidden="true" />{{ __($ma.'.examples_count') }}</span>
                        <div class="ma-chips" id="ma-examples-chips" role="group" aria-label="{{ __($ma.'.examples_count') }}">
                            @foreach ([5, 10, 15, 20, 30, 40] as $n)
                                <button type="button" class="ma-chip{{ $n === 10 ? ' is-active' : '' }}" data-value="{{ $n }}" aria-pressed="{{ $n === 10 ? 'true' : 'false' }}">{{ $n }}</button>
                            @endforeach
                        </div>
                    </div>

                    <div class="ma-row" id="ma-pause-row">
                        <span class="ma-row__label"><x-menu.icon name="gauge-high" aria-hidden="true" />{{ __($ma.'.pause') }}</span>
                        <div class="ma-chips" id="ma-pause-chips" role="group" aria-label="{{ __($ma.'.pause') }}">
                            @foreach ([500 => '0.5', 1000 => '1', 1500 => '1.5', 2000 => '2', 3000 => '3', 4000 => '4'] as $ms => $label)
                                <button type="button" class="ma-chip{{ $ms === 3000 ? ' is-active' : '' }}" data-value="{{ $ms }}" aria-pressed="{{ $ms === 3000 ? 'true' : 'false' }}">{{ $label }}{{ __($ma.'.seconds_short') }}</button>
                            @endforeach
                        </div>
                    </div>
                </div>

                <div class="ma-foot" id="ma-foot">
                    <div class="ma-alert">
                        <span class="ma-alert__icon" aria-hidden="true">
                            <x-menu.icon name="warning" aria-hidden="true" />
                        </span>
                        <p class="ma-alert__text" id="ma-start-hint" role="alert" hidden></p>
                    </div>
                    <p class="ma-foot__summary" id="ma-start-summary"></p>
                    <button type="button" class="ready-btn ma-start-btn" id="ma-start-btn" data-guest-gate-play>
                        <x-menu.icon name="play" aria-hidden="true" />
                        {{ __($ma.'.start') }}
                    </button>
                </div>
            </div>

            {{-- ============ STAGE (the only scaled element) ============ --}}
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
                        <p class="ma-answer__prompt" id="ma-answer-prompt">{{ __($ma.'.answer_prompt') }}</p>
                        <div class="ma-answer__input-row">
                            <input type="text" class="ma-answer__input" id="ma-answer-input" inputmode="none" autocomplete="off" aria-label="{{ __($ma.'.answer_prompt') }}">
                        </div>
                        <div class="ma-keypad" id="ma-keypad">
                            @foreach (range(1, 9) as $digit)
                                <button type="button" class="ma-key" data-key="{{ $digit }}">{{ $digit }}</button>
                            @endforeach
                            <button type="button" class="ma-key ma-key--del" data-key="del" aria-label="{{ __($ma.'.backspace') }}"><x-menu.icon name="delete-left" aria-hidden="true" /></button>
                            <button type="button" class="ma-key" data-key="0">0</button>
                            <button type="button" class="ma-key ma-key--ok" data-key="ok" aria-label="{{ __($ma.'.submit_answer') }}" title="{{ __($ma.'.submit_answer') }}"><x-menu.icon name="check" aria-hidden="true" /></button>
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
                            <div class="ma-answer-abacus" id="ma-feedback-abacus"></div>
                            <div class="ma-feedback__chain" id="ma-feedback-chain"></div>
                        </div>
                        <button type="button" class="ready-btn ma-play-btn" id="ma-feedback-next" aria-describedby="ma-feedback-title ma-feedback-tiles ma-feedback-chain">
                            <span id="ma-feedback-next-label">{{ __($ma.'.continue') }}</span>
                            <x-menu.icon name="arrow-right" aria-hidden="true" />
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
                                <div class="ma-answer-abacus" id="ma-reveal-abacus"></div>
                                <strong class="ma-reveal__value" id="ma-reveal-value"></strong>
                            </div>
                            <div class="ma-feedback__chain" id="ma-reveal-chain"></div>
                        </div>
                        <button type="button" class="ready-btn ma-play-btn" id="ma-reveal-next" aria-describedby="ma-reveal-value ma-reveal-chain">
                            <span id="ma-reveal-next-label">{{ __($ma.'.next_example') }}</span>
                            <x-menu.icon name="arrow-right" aria-hidden="true" />
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="view-controls is-collapsed" id="ma-view-controls">
            <div class="view-group view-group--primary">
                <a class="view-home-btn" href="{{ $gamesUrl }}" aria-label="{{ __('games.free_games.common.home') }}" title="{{ __('games.free_games.common.home') }}">
                    <x-menu.icon name="home-solid" aria-hidden="true" />
                </a>
                <button type="button" class="view-settings-btn" id="ma-view-settings" aria-expanded="false" aria-controls="ma-zoom-group" aria-label="{{ __($ma.'.view_settings') }}" title="{{ __($ma.'.view_settings') }}">
                    <x-menu.icon name="settings" aria-hidden="true" />
                </button>
            </div>

            <div class="view-controls-panel" id="ma-zoom-group" role="group" aria-label="{{ __($ma.'.view_settings') }}" aria-hidden="true" hidden>
                <div class="view-group">
                    <button type="button" class="view-btn" id="ma-leaderboard-btn" aria-haspopup="dialog" aria-controls="leaderboard-modal" aria-label="{{ __($ma.'.leaderboard_open') }}" title="{{ __($ma.'.leaderboard_open') }}">
                        <x-menu.icon name="trophy" aria-hidden="true" />
                    </button>
                </div>

                <div class="view-group view-group--audio">
                    <button type="button" class="view-btn" id="ma-sound-toggle" data-sound-state="on" aria-pressed="true" aria-label="{{ __($ma.'.sound_on') }}" title="{{ __($ma.'.sound_on') }}">
                        <x-menu.icon name="volume-high" class="sound-icon sound-icon--on" aria-hidden="true" />
                        <x-menu.icon name="volume-off" class="sound-icon sound-icon--off" aria-hidden="true" />
                    </button>
                    <button type="button" class="view-btn" id="ma-vol-down" aria-label="{{ __($ma.'.volume_down') }}" title="{{ __($ma.'.volume_down') }}">
                        <x-menu.icon name="minus" aria-hidden="true" />
                    </button>
                    <span class="view-label" id="ma-vol-label" title="{{ __($ma.'.volume_label') }}">35%</span>
                    <button type="button" class="view-btn" id="ma-vol-up" aria-label="{{ __($ma.'.volume_up') }}" title="{{ __($ma.'.volume_up') }}">
                        <x-menu.icon name="plus" aria-hidden="true" />
                    </button>
                </div>

                <div class="view-group view-group--zoom">
                    <button type="button" class="view-btn" id="ma-zoom-out" aria-label="{{ __($ma.'.zoom_out') }}" title="{{ __($ma.'.zoom_out') }}">
                        <x-menu.icon name="minus" aria-hidden="true" />
                    </button>
                    <span class="view-label" id="ma-zoom-label" title="{{ __($ma.'.zoom_reset') }}">100%</span>
                    <button type="button" class="view-btn" id="ma-zoom-in" aria-label="{{ __($ma.'.zoom_in') }}" title="{{ __($ma.'.zoom_in') }}">
                        <x-menu.icon name="plus" aria-hidden="true" />
                    </button>
                    <button type="button" class="view-btn" id="ma-fullscreen" data-fullscreen-state="enter" aria-label="{{ __($ma.'.fullscreen_enter') }}" title="{{ __($ma.'.fullscreen_enter') }}">
                        <x-menu.icon name="fullscreen-enter" class="fullscreen-icon fullscreen-icon--enter" aria-hidden="true" />
                        <x-menu.icon name="fullscreen-exit" class="fullscreen-icon fullscreen-icon--exit" aria-hidden="true" />
                    </button>
                </div>

                <div class="view-group view-group--background">
                    @include('partials.game-background-picker', ['tailwind' => true, 'direction' => 'up'])
                </div>
            </div>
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

        {{-- ============ SUMMARY MODAL ============ --}}
        <div id="modal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="result-title" tabindex="-1">
            <div class="modal-card ma-summary-card">
                <button type="button" class="modal-close" data-modal-close aria-label="{{ __('games.free_games.common.close_modal') }}">
                    <x-menu.icon name="x" aria-hidden="true" />
                </button>

                <div class="ma-summary-scroll">
                    <div class="modal-icon ma-result-icon" id="result-icon">
                        <x-menu.icon name="check" data-result-icon="pass" aria-hidden="true" />
                        <x-menu.icon name="trending-up" data-result-icon="partial" aria-hidden="true" />
                        <x-menu.icon name="layer-group" data-result-icon="neutral" aria-hidden="true" />
                        <x-menu.icon name="warning" data-result-icon="fail" aria-hidden="true" />
                    </div>

                    <h2 class="modal-title" id="result-title" tabindex="-1" data-modal-initial>{{ __($ma.'.summary_title') }}</h2>
                    <div class="modal-score" id="result-percent" aria-live="polite">0 / 0</div>
                    <p class="ma-summary-note" id="ma-summary-note" hidden></p>

                    <div class="ma-summary-cols">
                        <div class="ma-tiles">
                            <div class="ma-tile ma-answer-only">
                                <span class="ma-tile__label">{{ __($ma.'.summary_score') }}</span>
                                <strong class="ma-tile__value" id="ma-sum-score">0</strong>
                            </div>
                            <div class="ma-tile">
                                <span class="ma-tile__label">{{ __($ma.'.summary_duration') }}</span>
                                <strong class="ma-tile__value" id="ma-sum-duration">0:00</strong>
                            </div>
                            <button class="ma-tile ma-tile--action ma-answer-only" id="ma-summary-leaderboard-btn" type="button" aria-haspopup="dialog">
                                <span class="ma-tile__label">
                                    <x-menu.icon name="trophy" aria-hidden="true" />
                                    {{ __('games.free_games.common.record') }}
                                </span>
                                <span class="ma-tile__value">
                                    <strong id="ma-sum-record">0</strong>
                                    <span class="ma-tile__more">{{ __($ma.'.leaderboard_button') }}</span>
                                </span>
                            </button>
                            <div class="ma-tile" id="ma-sum-tier-tile" hidden>
                                <span class="ma-tile__label">{{ __($ma.'.summary_tier') }}</span>
                                <strong class="ma-tile__value" id="ma-sum-tier">1</strong>
                            </div>
                        </div>

                        <div class="ma-review" id="ma-review" hidden>
                            <div class="ma-review__title">{{ __($ma.'.review_title') }}</div>
                            <div class="ma-review__list" id="ma-review-list"></div>
                        </div>
                    </div>

                    <p class="new-record-text" id="new-record-text"></p>
                    <div class="ma-alert ma-alert--summary">
                        <span class="ma-alert__icon" aria-hidden="true">
                            <x-menu.icon name="warning" aria-hidden="true" />
                        </span>
                        <p class="ma-alert__text" id="ma-submit-error" role="alert" hidden></p>
                    </div>
                </div>

                <div class="modal-buttons ma-summary-buttons">
                    <button class="restart-btn" id="ma-next-stage-btn" type="button" hidden>
                        <span>{{ __($ma.'.next_stage') }}</span>
                        <x-menu.icon name="arrow-right" aria-hidden="true" />
                    </button>
                    <button class="home-btn" id="ma-again-btn" type="button">
                        <x-menu.icon name="refresh" aria-hidden="true" />
                        {{ __($ma.'.play_again') }}
                    </button>
                    <button class="home-btn" id="ma-to-settings-btn" type="button">
                        <x-menu.icon name="list" aria-hidden="true" />
                        {{ __($ma.'.to_stages') }}
                    </button>
                </div>
            </div>
        </div>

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
