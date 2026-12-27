@props(['lesson', 'eager' => false, 'heading' => 'h2'])

<li>
    <a href="{{ $lesson->url() }}" class="lessons-card">
        <x-lessons-page.cover :lesson="$lesson" :eager="$eager" />
        <div class="lessons-card__text">
            <{{ $heading }} class="lessons-card__topic">{{ $lesson->title }}</{{ $heading }}>
            <x-lessons-page.facts :items="$lesson->place()" />
            <x-lessons-page.facts class="lessons-soft" :items="[__('lessons.page.minutes', ['count' => $lesson->minutes]), __('lessons.page.slides', ['count' => $lesson->slides])]" />
        </div>
    </a>
</li>
