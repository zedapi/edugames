@props(['card', 'lazy' => false, 'queued' => false])

@php
    $copy = static fn (int $width): string => preg_replace('/\.webp$/', "-{$width}.webp", $card['image']);
    $source = $queued ? 'data-src' : 'src';
@endphp

<a href="{{ $card['url'] }}" class="home-hero__card home-hero__card--{{ $card['tone'] }}" draggable="false" data-hero-item="{{ $card['item'] }}">
    <span class="home-hero__cover">
        <img {{ $source }}="{{ $copy(480) }}" {{ $source }}set="{{ $copy(320) }} 320w, {{ $copy(480) }} 480w" sizes="(max-width: 511px) 39vw, (max-width: 931px) 28vw, (max-width: 1727px) calc((100vw - 444px) / 5.4 - 24px), 212px" width="480" height="270" alt="" draggable="false" decoding="async"@if ($lazy) loading="lazy"@endif>
        @if ($card['locked'])
            <span class="home-hero__lock" role="img" aria-label="{{ __('games.hub_badges.sign_in_to_host') }}"><x-menu.icon name="lock" aria-hidden="true" /></span>
        @endif
    </span>
    <span class="home-hero__name">{{ $card['title'] }}</span>
</a>
