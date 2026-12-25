@props(['label', 'tone', 'icon', 'labelId' => null])

<button {{ $attributes->class(['game-settings__row'])->merge(['type' => 'button']) }}>
    <span class="game-settings__tile game-settings__tile--{{ $tone }}" aria-hidden="true"><x-menu.icon :name="$icon" /></span>
    <span class="game-settings__label" @if ($labelId) id="{{ $labelId }}" @endif>{{ $label }}</span>
    <span class="game-settings__chevron" aria-hidden="true"><x-menu.icon name="chevron-right" /></span>
</button>
