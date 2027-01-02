@props(['document', 'slide'])
<p class="ls-big"><x-lessons.text :value="$slide['text']" /></p>
@if (! in_array($slide['scene']['type'] ?? 'pile', ['pile', 'groups'], true))
    <x-lessons.scene :scene="$slide['scene']" :alt="$slide['alt']" />
@endif
