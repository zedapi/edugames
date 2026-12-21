<template id="chess-online-icons">
    @foreach (['search', 'users', 'robot', 'clock', 'pause', 'smile', 'hourglass', 'plus', 'copy', 'login', 'user-minus', 'fire', 'trophy', 'warning', 'info', 'check', 'x', 'flag', 'refresh', 'ranking-star', 'arrow-left', 'play-circle', 'book-open', 'chevron-left', 'settings'] as $chessIcon)
        <x-menu.icon :name="$chessIcon" data-icon="{{ $chessIcon }}" />
    @endforeach
</template>
