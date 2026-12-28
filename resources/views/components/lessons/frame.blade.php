@props(['art', 'kind', 'number', 'title', 'table' => null, 'after' => null])
@php
    [$left, $top, $width, $height] = $art['free'];
@endphp
<section class="ls-frame" data-slide="{{ $number }}" data-kind="{{ $kind }}" data-title="{{ str_replace('`', '', $title) }}">
    <div @class(['ls-slide', "ls-k-{$kind}", 'ls-on-'.($art['on'] ?? 'card'), 'ls-wide' => $width >= 54, 'ls-top' => $height <= 56, 'ls-right' => $left > 100 - $left - $width])>
        <div class="ls-pic">
            <img src="{{ asset('images/lessons/'.$art['file']) }}" alt="{{ $art['alt'] }}" width="1536" height="864" loading="lazy">
            {{ $table }}
        </div>
        <div class="ls-panel" style="--x:{{ $left }};--y:{{ $top }};--w:{{ $width }};--h:{{ $height }}">
            <div class="ls-card">{{ $slot }}</div>
            {{ $after }}
        </div>
        <p class="ls-mark"><img src="{{ asset('images/logo/icon-b.svg') }}" alt="">edugames.uz</p>
    </div>
</section>
