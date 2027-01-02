@props(['document', 'slide'])
@php
    $options = $slide['options'];
    $longest = max(array_map(fn (array $option): int => mb_strlen($option['text']), $options));
    $three = count($options) === 3;
    $proof = isset($slide['proof'])
        ? collect($document['slides'])->firstWhere('id', $slide['proof']['slide'])['lines'][$slide['proof']['line'] - 1] ?? null
        : null;
@endphp
<p @class(['ls-big', 'ls-ask' => preg_match('/\A`[^`]*`\z/u', $slide['text']) === 1])><x-lessons.text :value="$slide['text']" /></p>
<div @class(['ls-options', 'ls-three' => $three && $longest <= 5, 'ls-brief' => $three && $longest <= 3, 'ls-two' => ! $three && $longest <= 10])>
    @foreach ($options as $option)
        @php($right = ($option['correct'] ?? false) === true)
        <button type="button" data-option="{{ $loop->index }}" @if ($right) data-right @endif @class(['ls-yes' => $right]) disabled><i>{{ mb_substr(__('lessons.present.letters'), $loop->index, 1) }}</i><span><x-lessons.text :value="$option['text']" /></span><em><x-lessons.mark :yes="$right" /><b class="ls-told">{{ __($right ? 'lessons.present.script.right' : 'lessons.present.script.wrong') }}</b></em></button>
    @endforeach
</div>
<p class="ls-why">
    @foreach ($options as $option)
        <span data-why="{{ $loop->index }}" @if (($option['correct'] ?? false) !== true) hidden @endif><x-lessons.text :value="$option['why']" /></span>
    @endforeach
    @if ($proof !== null)
        <span class="ls-proof" data-proof><x-lessons.text :value="__('lessons.present.in_text', ['line' => preg_replace('/\.\z/u', '', $proof)])" /></span>
    @endif
</p>
