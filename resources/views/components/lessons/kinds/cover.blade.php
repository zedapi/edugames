@props(['document', 'slide', 'main' => false])
@php
    $longest = max(array_map('mb_strlen', explode(' ', $slide['title'])));
    $size = min(108, ($document['art'][$slide['art']]['free'][2] * 16 - 104) / (0.6 * $longest));
    $tag = $main ? 'h1' : 'h2';
@endphp
<p class="ls-chip">{{ __('lessons.present.grade', ['number' => $document['grade']]) }}{{ __('lessons.present.between') }}{{ __('lessons.present.subjects.'.$document['subject']) }}</p>
<{{ $tag }} class="ls-title" style="--h:{{ number_format($size, 1, '.', '') }}"><x-lessons.text :value="$slide['title']" /></{{ $tag }}>
<p class="ls-sub"><x-lessons.text :value="$slide['text']" /></p>
