@props(['set', 'fallback' => null])

@php
    $freeLabel = $set->gradeOtherLabel();
    $badge = $set->gradeBadge() ?? $fallback;
@endphp

@if ($freeLabel !== null)
    {{-- The level is the author's own text in the set's language, never one of
         the five interface locales (O-310, O-366). --}}
    <span lang="{{ $set->language }}">{{ $freeLabel }}</span>
@else
    {{ $badge }}
@endif
