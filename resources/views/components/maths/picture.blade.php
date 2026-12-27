@props(['picture' => null, 'pictures', 'first' => false, 'equation' => [], 'caption' => null])
@php
    $image = $pictures[$picture['file'] ?? ''] ?? null;
    $line = '';

    foreach ($equation as $part) {
        $piece = e($part['text']);

        if (isset($part['tone'])) {
            $piece = '<span class="maths-tone-'.e($part['tone']).'">'.$piece.'</span>';
        }

        $line .= str_replace(['(', ')'], ['<span class="maths-nowrap">(', ')</span>'], $piece);
    }
@endphp
@if ($image !== null || $line !== '' || $caption !== null)
    <figure class="maths-sheet">
        @if ($line !== '')
            <p class="maths-equation">{!! $line !!}</p>
        @endif
        @if ($image !== null)
            <img class="maths-img" src="{{ $image['url'] }}" width="{{ $image['width'] }}" height="{{ $image['height'] }}" alt="{{ $picture['alt'] }}"
                @if ($first) fetchpriority="high" @else decoding="async" @endif>
        @endif
        @if ($caption !== null)
            <figcaption class="maths-caption"><x-maths.text :value="$caption" /></figcaption>
        @endif
    </figure>
@endif
