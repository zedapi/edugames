<template id="chess-icons">
    @foreach (['arrow-left', 'chevron-left', 'chevron-right', 'check', 'x', 'refresh', 'sparkles', 'info', 'warning', 'play-circle', 'ranking-star', 'trophy', 'book-open', 'eye', 'dots-horizontal', 'fullscreen-enter', 'fullscreen-exit', 'pawn', 'lightbulb', 'undo', 'flag', 'shuffle', 'volume-high', 'volume-off'] as $chessIcon)
        <x-menu.icon :name="$chessIcon" data-icon="{{ $chessIcon }}" />
    @endforeach
</template>
