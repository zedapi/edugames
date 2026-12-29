@props(['label' => null, 'labelId' => null])

<div {{ $attributes->class(['view-group', 'view-group--background']) }} role="group" aria-label="{{ __('game_background.title') }}">
    <button class="game-settings__row" type="button" data-settings-page aria-expanded="false" aria-controls="gameBgPage">
        <span class="game-settings__tile game-settings__tile--ground" aria-hidden="true"><x-menu.icon name="image" /></span>
        <span class="game-settings__label" @if ($labelId) id="{{ $labelId }}" @endif>{{ $label ?? __('game_background.title') }}</span>
        <span class="game-settings__value" data-game-bg-name></span>
        <span class="game-bg-mini" data-game-bg-mini aria-hidden="true"></span>
        <span class="game-settings__chevron" aria-hidden="true"><x-menu.icon name="chevron-right" /></span>
    </button>
    @include('partials.game-background-picker')
</div>
