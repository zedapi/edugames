@php
    $ruleRows = [
        'check' => ['label' => __('grouping.round.check_mode'), 'icon' => 'check', 'tone' => 'mode', 'options' => ['now' => __('grouping.round.check_now'), 'end' => __('grouping.round.check_end')]],
        'time' => ['label' => __('game_shell.time'), 'icon' => 'clock', 'tone' => 'time', 'options' => [0 => __('grouping.round.time_none')] + collect([1, 2, 3])->mapWithKeys(static fn (int $minutes): array => [$minutes => __('grouping.round.minutes', ['count' => $minutes])])->all()],
        'hearts' => ['label' => __('grouping.round.hearts'), 'icon' => 'heart-solid', 'tone' => 'player', 'options' => [0 => __('grouping.round.none'), 3 => __('grouping.round.hearts_three')], 'hint' => __('grouping.round.hearts_need_now')],
        'teams' => ['label' => __('grouping.round.players'), 'icon' => 'users', 'tone' => 'sound', 'options' => [1 => __('grouping.round.one_player'), 2 => __('grouping.round.two_teams')], 'hint' => __('grouping.round.teams_need_screen')],
    ];
@endphp

<x-ui.confirm-modal
    open="open === 'rules'"
    cancel="close()"
    tone="primary"
    :title="__('grouping.round.rules')"
    title-id="grouping-rules-title"
    initial-focus=".game-setup__option[aria-pressed=true]"
    max-width-class=""
    panel-class="game-setup gg-setup"
>
    <div class="game-setup__body" data-rules>
        @foreach ($ruleRows as $row => $rule)
            @php($last = array_key_last($rule['options']))
            <div data-rule="{{ $row }}">
                <p class="game-setup__label game-setup__label--{{ $rule['tone'] }}" id="grouping-rule-{{ $row }}"><span aria-hidden="true"><x-menu.icon :name="$rule['icon']" class="h-5 w-5" /></span>{{ $rule['label'] }}</p>
                <div class="game-setup__options game-setup__options--{{ $row === 'time' ? 'time' : 'pair' }}" role="group" aria-labelledby="grouping-rule-{{ $row }}">
                    @foreach ($rule['options'] as $value => $label)
                        <button
                            type="button"
                            class="game-setup__option"
                            data-value="{{ $value }}"
                            x-bind:aria-pressed="chosen('{{ $row }}', @js($value)) ? 'true' : 'false'"
                            @isset($rule['hint'])
                                x-bind:aria-disabled="allows('{{ $row }}', @js($value)) ? 'false' : 'true'"
                                @if ($value === $last) aria-describedby="grouping-hint-{{ $row }}" @endif
                            @endisset
                            x-on:click="choose('{{ $row }}', @js($value))"
                        >{{ $label }}</button>
                    @endforeach
                </div>
                @isset($rule['hint'])
                    <p class="game-setup__hint" id="grouping-hint-{{ $row }}" x-cloak x-show="! allows('{{ $row }}', @js($last))">{{ $rule['hint'] }}</p>
                @endisset
            </div>
        @endforeach
    </div>

    <x-slot:actions>
        <button type="button" class="game-setup__cancel" data-modal-cancel x-on:click="close()">{{ __('navigation.close') }}</button>
        <button type="button" class="game-setup__start" data-rules-start x-on:click="answer('start')">
            <x-menu.icon name="play" class="h-5 w-5" aria-hidden="true" />
            {{ __('grouping.round.start') }}
        </button>
    </x-slot:actions>
</x-ui.confirm-modal>

@foreach (['list' => __('grouping.round.groups_list'), 'read' => __('grouping.round.read_all')] as $sheet => $heading)
    <x-ui.confirm-modal
        open="open === '{{ $sheet }}'"
        cancel="close()"
        tone="primary"
        :title="$heading"
        title-id="grouping-{{ $sheet }}-title"
        :max-width-class="$sheet === 'list' ? 'max-w-2xl' : 'max-w-xl'"
        panel-class="gg-sheet"
        :close-on-backdrop="true"
    >
        <div class="gg-{{ $sheet }}" data-gg-{{ $sheet }} x-ignore tabindex="0" role="region" aria-labelledby="grouping-{{ $sheet }}-title"></div>

        <x-slot:actions>
            <button type="button" class="game-setup__cancel" data-modal-cancel x-on:click="close()">{{ __('navigation.close') }}</button>
        </x-slot:actions>
    </x-ui.confirm-modal>
@endforeach

@foreach ([
    'restart' => [__('grouping.round.restart_question'), 'refresh', __('grouping.round.go_on'), __('game_shell.restart')],
    'leave' => [__('grouping.round.leave_question'), 'warning', __('grouping.round.go_on'), __('grouping.round.leave_no_result')],
] as $question => [$heading, $icon, $stay, $go])
    <x-ui.confirm-modal
        open="open === '{{ $question }}'"
        cancel="close()"
        tone="warning"
        :title="$heading"
        title-id="grouping-{{ $question }}-title"
        panel-class="gg-sheet"
        :show-close-button="false"
    >
        <x-slot:actions>
            <button type="button" class="game-setup__cancel" data-modal-cancel x-on:click="close()">{{ $stay }}</button>
            <button type="button" class="game-setup__start" data-answer="{{ $question }}" x-on:click="answer('{{ $question }}')">{{ $go }}</button>
        </x-slot:actions>
    </x-ui.confirm-modal>
@endforeach
