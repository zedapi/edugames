@props(['lesson', 'slide', 'number', 'main' => false])
@php
    $document = $lesson->document;
    $kind = $slide['kind'];
    $scene = $slide['scene'] ?? null;
    $laid = $scene !== null && in_array($kind, ['think', 'explain'], true) && in_array($scene['type'], ['pile', 'groups'], true);
@endphp
<x-lessons.frame :art="$document['art'][$slide['art']]" :kind="$kind" :number="$number" :title="$slide['title']">
    @if ($laid)
        <x-slot:table><x-lessons.scene :scene="$scene" :alt="$slide['alt']" :table="true" /></x-slot:table>
    @endif
    @if ($kind === 'cover')
        <x-lessons.kinds.cover :document="$document" :slide="$slide" :main="$main" />
    @else
        <h2 class="ls-strip"><span><x-lessons.text :value="$slide['title']" /></span></h2>
        <div class="ls-in">
            <x-dynamic-component :component="'lessons.kinds.'.$kind" :document="$document" :slide="$slide" />
        </div>
    @endif
    @if ($kind === 'think')
        <x-slot:after><p class="ls-answer" data-step="1"><x-lessons.text :value="$slide['answer']" /></p></x-slot:after>
    @endif
</x-lessons.frame>
