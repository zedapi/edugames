@props(['scene', 'alt', 'table' => false])
@php
    $thing = isset($scene['item']) ? asset('images/lessons/'.$scene['item'].'.webp') : '';
    $moves = $table && $scene['type'] === 'groups';
@endphp
<div {{ $attributes->class(['ls-table' => $table, 'ls-scene' => ! $table]) }} data-scene="{{ json_encode($scene) }}" data-thing="{{ $thing }}" @if ($moves) data-moves @endif><p class="ls-alt">{{ $alt }}</p></div>
