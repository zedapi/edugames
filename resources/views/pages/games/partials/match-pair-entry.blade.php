@if ($entry['type'] === 'image')
    <button
        type="button"
        @click="$dispatch('game-image-preview', { url: @js($entry['value']), name: @js($entry['name'] ?: $set->title) })"
        class="group/thumb relative h-14 w-14 shrink-0 overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900"
        aria-label="{{ __('games.builder.preview_image') }}"
    >
        <img src="{{ ($entry['thumb'] ?? '') ?: $entry['value'] }}" alt="{{ $entry['name'] ?: $set->title }}" class="h-full w-full object-cover" loading="lazy">
        <span class="absolute inset-0 flex items-center justify-center bg-gray-950/30 text-white opacity-0 transition group-hover/thumb:opacity-100"><x-menu.icon name="eye" class="h-4 w-4" aria-hidden="true" /></span>
    </button>
@else
    <span class="min-w-0 break-words font-medium text-gray-900 dark:text-white/90" data-quiz-rich-text data-display-auto="true">{{ $entry['value'] }}</span>
@endif
