@props(['value'])
@php
    $html = preg_replace('/`([^`]*)`/u', '<b class="ls-calc">$1</b>', e((string) $value));
    $html = preg_replace('/\(qold\. \d+\)/u', '<span class="ls-nw">$0</span>', (string) $html);
@endphp
{!! $html !!}