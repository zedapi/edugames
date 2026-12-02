@props(['label' => '', 'target' => null])

{{-- Formula (fx) trigger for the shared AsciiMath editor. Place it next to an
     input/textarea (inside the same [data-fx-field] wrapper, or as a sibling).
     Pass :target for a stable id selector, or rely on nearest-field resolution. --}}
<button
    type="button"
    {{ $attributes->merge(['class' => 'fx-open min-h-10 min-w-10 justify-center']) }}
    data-fx-open
    @if($target) data-fx-target="{{ $target }}" @endif
    @if($label) data-fx-label="{{ $label }}" @endif
    tabindex="-1"
    aria-label="{{ __('formula.title') }}"
    title="{{ __('formula.title') }}"
><i>fx</i></button>
