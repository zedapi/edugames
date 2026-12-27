@props(['document', 'slide'])
@if (($slide['scene']['type'] ?? null) === 'jumps')
    <x-lessons.scene :scene="$slide['scene']" :alt="$slide['alt']" />
@endif
<x-lessons.lines :lines="$slide['lines']" />
