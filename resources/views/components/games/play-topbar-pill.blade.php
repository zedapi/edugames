@props(['icon', 'label', 'tone' => null])

<span {{ $attributes->class(['game-play-topbar__pill', 'game-play-topbar__pill--'.$tone => $tone !== null]) }} title="{{ $label }}">
    <span class="sr-only">{{ $label }}</span>
    <x-menu.icon :name="$icon" aria-hidden="true" />
    {{ $slot }}
</span>
