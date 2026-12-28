@php
    $cover = $result['type'] === 'library';
    $icons = ['library' => 'library', 'games' => 'game', 'materials' => 'book-open', 'blog' => 'article', 'videos' => 'play-circle', 'lessons' => 'presentation', 'pricing' => 'credit-card', 'quizzes' => 'book-open'];
@endphp
<a href="{{ $result['url'] }}" class="flex gap-4 rounded-2xl px-2 py-4 transition hover:bg-gray-50 dark:hover:bg-white/[0.03]">
    <span x-data="{ failed: false }" class="relative flex shrink-0 items-center justify-center overflow-hidden rounded-xl bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300" style="width: 96px; height: {{ $cover ? 136 : 54 }}px">
        <x-menu.icon :name="$icons[$result['type']] ?? 'search'" class="h-6 w-6" aria-hidden="true" />
        @if ($result['image'])
            <img x-show="!failed" x-init="$nextTick(() => { if ($el.complete && $el.currentSrc && $el.naturalWidth === 0) failed = true })" x-on:error="failed = true" src="{{ $result['image'] }}" alt="" width="96" height="{{ $cover ? 136 : 54 }}" loading="lazy" decoding="async" class="absolute inset-0 h-full w-full object-cover">
        @endif
    </span>
    <span class="min-w-0 flex-1">
        <span class="flex flex-wrap items-center gap-2">
            <span class="text-base font-semibold text-gray-900 dark:text-white">{{ $result['title'] }}</span>
            <span class="rounded-lg bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-500 dark:bg-white/[0.06] dark:text-gray-400">{{ $result['type_label'] }}</span>
        </span>
        @if (($result['description'] ?? '') !== '')
            <span class="mt-1 line-clamp-2 text-sm text-gray-500 dark:text-gray-400">{{ $result['description'] }}</span>
        @endif
    </span>
</a>
