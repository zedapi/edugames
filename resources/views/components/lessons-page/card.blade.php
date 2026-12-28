@props(['lesson', 'opens' => 0, 'eager' => false, 'heading' => 'h2'])
<x-section-page.card
    kind="lesson"
    :card="$lesson"
    :picture="$lesson->smallCover()"
    icon="presentation"
    :chips="$lesson->chips($opens)"
    :author="$lesson::AUTHOR"
    :start="['url' => $lesson->presentUrl(), 'label' => __('lessons.page.start')]"
    :open="__('lessons.page.view')"
    :draft="__('lessons.page.draft')"
    :eager="$eager"
    :heading="$heading"
/>
