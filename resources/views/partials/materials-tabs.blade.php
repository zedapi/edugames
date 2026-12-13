@php
    $materialTabs = [
        ['key' => 'public', 'label' => __('materials.public.tab_public'), 'icon' => 'globe'],
    ];

    if (auth()->check()) {
        $materialTabs[] = ['key' => 'mine', 'label' => __('materials.public.tab_mine'), 'icon' => 'copy'];
    }
@endphp

<x-ui.tabs
    :items="$materialTabs"
    :aria-label="__('materials.title')"
    :initial="$active ?? 'public'"
/>
