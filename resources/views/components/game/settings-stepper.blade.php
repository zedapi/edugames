@props(['label', 'tone', 'icon', 'value' => '', 'valueId' => null, 'labelId' => null, 'down', 'up', 'lead' => null])

<div {{ $attributes->class(['view-group', 'view-group--zoom' => $tone === 'size', 'view-group--audio' => $tone === 'sound'])->merge(['aria-label' => $label]) }} role="group">
    @if ($lead)
        {{ $lead }}
    @else
        <span class="game-settings__tile game-settings__tile--{{ $tone }}" aria-hidden="true"><x-menu.icon :name="$icon" /></span>
    @endif
    <span class="game-settings__label" @if ($labelId) id="{{ $labelId }}" @endif>{{ $label }}</span>
    <div class="game-settings__stepper">
        <button {{ $down->attributes->class(['view-btn'])->merge(['type' => 'button']) }}>
            <x-menu.icon name="minus" aria-hidden="true" />
        </button>
        <span class="view-label{{ $tone === 'sound' ? ' view-label--audio' : '' }}" @if ($valueId) id="{{ $valueId }}" @endif>{{ $value }}</span>
        <button {{ $up->attributes->class(['view-btn'])->merge(['type' => 'button']) }}>
            <x-menu.icon name="plus" aria-hidden="true" />
        </button>
    </div>
</div>
