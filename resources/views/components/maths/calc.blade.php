@props(['value'])
@php
    $html = preg_replace('/\([^()]*\)/u', '<span class="maths-nowrap">$0</span>', e((string) $value));
@endphp
{!! $html !!}