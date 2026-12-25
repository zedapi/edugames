@props(['label', 'tone', 'icon', 'iconOff' => null, 'checked' => false, 'labelId' => null])

<button {{ $attributes->class(['game-settings__row'])->merge(['type' => 'button']) }} role="switch" aria-checked="{{ $checked ? 'true' : 'false' }}">
    <span class="game-settings__tile game-settings__tile--{{ $tone }}" aria-hidden="true">
        <x-menu.icon :name="$icon" class="game-settings__on" />
        @if ($iconOff)
            <x-menu.icon :name="$iconOff" class="game-settings__off" />
        @endif
    </span>
    <span class="game-settings__label" @if ($labelId) id="{{ $labelId }}" @endif>{{ $label }}</span>
    <span class="game-settings__switch" aria-hidden="true"></span>
</button>
