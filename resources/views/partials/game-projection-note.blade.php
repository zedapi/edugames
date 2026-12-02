@if (! empty($projectionNote))
    @vite('resources/js/game-projection-note.js')
    <div class="game-projection-note" role="status" data-game-projection-note>
        <x-menu.icon name="info" class="game-projection-note__icon" aria-hidden="true" />
        <span class="game-projection-note__text">{{ __('games.switch.partial_items', ['playable' => $projectionNote['playable'], 'total' => $projectionNote['total']]) }}</span>
        <button type="button" class="game-projection-note__close" data-game-projection-note-close aria-label="{{ __('games.switch.partial_items_close') }}">
            <x-menu.icon name="x" class="game-projection-note__close-icon" aria-hidden="true" />
        </button>
    </div>
@endif
