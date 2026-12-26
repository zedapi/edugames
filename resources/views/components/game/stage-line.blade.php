@props(['bar', 'board' => false])

<div {{ $attributes->class(['game-line', 'game-line--board' => $board]) }}>
    <div class="game-line__lead">{{ $slot }}</div>
    <div class="game-line__track" aria-hidden="true"><div class="game-line__fill" id="{{ $bar }}"></div></div>
    <div class="game-line__end">{{ $end }}</div>
</div>
