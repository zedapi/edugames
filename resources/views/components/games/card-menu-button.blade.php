{{--
    Shared settings (gear) trigger for the set cards on every game hub.

    The button floats over the card cover, which is arbitrary user-uploaded
    artwork, so the icon must carry its own contrast: settings.svg is a filled
    illustration with a light body and a dark outline, which reads over a light
    or busy photo where a bare stroke glyph disappears.

    Referenced as a file rather than inlined: a hub renders this trigger once per
    card, so inlining the artwork would repeat several KB of paths per card.

    The gear turns while the menu is open rather than on hover, so the animation
    tracks the panel's real state and works on touch, where hover does not.

    Callers that expose a real `role="menu"` panel pass its id via `controls`;
    `menuOpen` must exist in the surrounding Alpine scope.
--}}
@props([
    'click' => 'menuOpen = !menuOpen',
    'controls' => null,
])

<button
    type="button"
    {{ $attributes->merge(['class' => 'inline-flex h-11 w-11 items-center justify-center rounded-2xl focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/70']) }}
    @click.stop="{{ $click }}"
    aria-haspopup="menu"
    :aria-expanded="menuOpen.toString()"
    @if ($controls) :aria-controls="{{ $controls }}" @endif
    aria-label="{{ __('games.settings') }}"
>
    <img
        src="{{ asset('images/icons/settings.svg') }}"
        alt=""
        draggable="false"
        class="h-7 w-7 transition-transform duration-300"
        :class="{ 'rotate-90': menuOpen }"
    />
</button>
