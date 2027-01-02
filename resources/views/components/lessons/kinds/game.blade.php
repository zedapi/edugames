@props(['document', 'slide'])
@php
    $named = __('lessons.present.game.start', ['count' => $slide['game']['questions']]);
    $button = app(\App\Services\Maths\MathsGameButton::class)->resolve([...$slide['game'], 'label' => $named], (int) $document['grade'], $document['language']);
@endphp
<p class="ls-big"><x-lessons.text :value="$slide['text']" /></p>
<a class="ls-go" href="{{ $button['url'] }}" target="_blank" rel="noopener">{{ $button['label'] === $named ? $named : __('lessons.present.game.general') }}</a>
