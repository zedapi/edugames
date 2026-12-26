@props(['game', 'boards' => 1])

@php
    $cards = [['', '2', '', '', '4', '', '1', '', '3'], ['3', '', '', '', '1', '2', '', '4', '']];
    $odd = [4, 2];
@endphp

<span {{ $attributes->class(['boards-art', "boards-art--$game"]) }} data-boards-art="{{ $boards > 1 ? 'together' : 'solo' }}" aria-hidden="true">
    @for ($board = 0; $board < $boards; $board++)
        <span class="boards-art__board">
            @for ($tile = 0; $tile < 9; $tile++)
                @if ($game === 'memory')
                    <i @class(['is-shown' => $cards[$board][$tile] !== ''])>{{ $cards[$board][$tile] }}</i>
                @else
                    <i @class(['is-odd' => $tile === $odd[$board]])></i>
                @endif
            @endfor
        </span>
    @endfor
</span>
