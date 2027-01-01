@props(['document', 'slide'])
@if (! in_array($slide['scene']['type'] ?? 'groups', ['pile', 'groups'], true))
    <x-lessons.scene :scene="$slide['scene']" :alt="$slide['alt']" />
@endif
<x-lessons.lines :lines="$slide['lines']" />
