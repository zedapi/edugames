@props(['scene', 'alt', 'table' => false])
@php
    $live = in_array($scene['type'], \App\Services\Lessons\LessonScenes::LIVE, true);
    $thing = isset($scene['item']) ? asset('images/lessons/'.$scene['item'].'.webp') : '';
    $moves = $table && $scene['type'] === 'groups';
@endphp
@if ($live)
<div {{ $attributes->class(['ls-live']) }} data-live="{{ json_encode($scene) }}"><p class="ls-alt">{{ $alt }}</p></div>
@else
<div {{ $attributes->class(['ls-table' => $table, 'ls-scene' => ! $table]) }} data-scene="{{ json_encode($scene) }}" data-thing="{{ $thing }}" @if ($moves) data-moves @endif><p class="ls-alt">{{ $alt }}</p></div>
@endif
