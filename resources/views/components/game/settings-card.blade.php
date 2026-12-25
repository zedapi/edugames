@props(['id', 'title' => null, 'titleId' => null, 'closeId' => null, 'closeLabel' => null])

<div {{ $attributes->class(['view-controls-panel']) }} id="{{ $id }}" role="group" aria-labelledby="{{ $titleId ?? $id.'Title' }}" aria-hidden="true" hidden>
    <div class="game-settings__head">
        <h2 class="game-settings__title" id="{{ $titleId ?? $id.'Title' }}">{{ $title ?? __('game_shell.settings_title') }}</h2>
        <button class="game-settings__close" id="{{ $closeId ?? $id.'Close' }}" type="button" data-settings-close aria-label="{{ $closeLabel ?? __('game_shell.settings_close') }}" title="{{ $closeLabel ?? __('game_shell.settings_close') }}">
            <x-menu.icon name="x" aria-hidden="true" />
        </button>
    </div>

    {{ $slot }}
</div>
