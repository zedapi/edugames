@props(['value'])
@php
    $html = '';

    foreach (preg_split('/`([^`]*)`/', (string) $value, -1, PREG_SPLIT_DELIM_CAPTURE) as $index => $piece) {
        $html .= $index % 2 === 1
            ? '<span class="maths-calc'.(mb_strlen($piece) > 24 ? ' maths-calc--long' : '').'">'.e($piece).'</span>'
            : preg_replace('/\d+(?:-\p{L}+| ta\b)/u', '<span class="maths-nowrap">$0</span>', e($piece));
    }
@endphp
{!! $html !!}