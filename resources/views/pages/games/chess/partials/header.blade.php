@php
    $chessLocale = app()->getLocale();
    $chessTabs = [
        ['key' => 'play', 'route' => 'games.chess.hub'],
        ['key' => 'arena', 'route' => 'games.chess.arenas'],
        ['key' => 'ratings', 'route' => 'games.chess.ratings'],
        ['key' => 'learn', 'route' => 'games.chess.learn'],
        ['key' => 'history', 'route' => 'games.chess.history'],
    ];
    $chessActive = $active ?? 'play';
    $chessItems = array_map(static fn (array $tab): array => [
        'key' => $tab['key'],
        'label' => __('chess_learning.nav.'.$tab['key']),
        'url' => route($tab['route'], ['locale' => $chessLocale]),
        'active' => $tab['key'] === $chessActive,
    ], $chessTabs);
@endphp

<div class="dashboard-surface-header chess-header">
    <x-page-header :title="__('chess_learning.nav.title')" icon="pawn" />
    <x-ui.tabs :items="$chessItems" :state="null" scroll :aria-label="__('chess_learning.nav.aria')" />
</div>
