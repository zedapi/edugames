@props(['strip', 'pictures'])
@php
    $image = $pictures[$strip['file']];
@endphp
<img @class(['maths-strip', 'maths-strip--'.($strip['side'] ?? '') => isset($strip['side'])]) src="{{ $image['url'] }}" width="{{ $image['width'] }}" height="{{ $image['height'] }}" alt="" loading="lazy" decoding="async">
