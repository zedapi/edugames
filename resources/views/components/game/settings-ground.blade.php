@props(['label' => null, 'labelId' => null])

<div {{ $attributes->class(['view-group', 'view-group--background']) }} role="group" aria-label="{{ __('game_background.title') }}">
    <span class="game-settings__tile game-settings__tile--ground" aria-hidden="true"><x-menu.icon name="image" /></span>
    <span class="game-settings__label" @if ($labelId) id="{{ $labelId }}" @endif>{{ $label ?? __('game_background.title') }}</span>
    @include('partials.game-background-picker', ['direction' => 'up', 'inline' => true])
</div>
