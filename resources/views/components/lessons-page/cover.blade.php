@props(['lesson', 'wide' => false, 'eager' => false])

@php
    $picture = $wide ? $lesson->cover() : $lesson->smallCover();
@endphp

<div {{ $attributes->class(['lessons-cover', 'lessons-cover--'.$lesson->subject, 'lessons-cover--heroes-'.$lesson->heroes => $lesson->heroes !== null]) }}>
    @if ($picture === null)
        <span class="lessons-cover__topic" aria-hidden="true">{{ $lesson->title }}</span>
    @else
        <img src="{{ $picture }}" alt="" width="{{ $wide ? 1536 : 640 }}" height="{{ $wide ? 864 : 360 }}" decoding="async" @if ($eager) @if ($wide) fetchpriority="high" @endif @else loading="lazy" @endif>
    @endif
    @if ($lesson->draft)
        <span class="lessons-draft">{{ __('lessons.page.draft') }}</span>
    @endif
</div>
