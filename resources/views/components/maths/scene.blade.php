@props(['strip' => null, 'pictures', 'title'])
@php
    $image = $pictures[$strip['file'] ?? ''] ?? null;
    $side = $image !== null && in_array($strip['side'] ?? null, ['left', 'right'], true) ? $strip['side'] : null;
@endphp
@if ($side !== null)
    <div class="maths-scene maths-scene--{{ $side }}">
        <img class="maths-scene__img" src="{{ $image['url'] }}" width="{{ $image['width'] }}" height="{{ $image['height'] }}" alt="" loading="lazy" decoding="async">
        <h2>{{ $title }}</h2>
    </div>
@else
    @if ($image !== null)
        <img class="maths-scene" src="{{ $image['url'] }}" width="{{ $image['width'] }}" height="{{ $image['height'] }}" alt="" loading="lazy" decoding="async">
    @endif
    <h2>{{ $title }}</h2>
@endif
