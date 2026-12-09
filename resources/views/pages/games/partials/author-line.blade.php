@php($authorName = $set->authorLabel())

<div class="mt-3 flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
    <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" />
    <span class="min-w-0 truncate">{{ __('games.by_author', ['name' => $authorName]) }}</span>
    <x-verified-badge :user="$set->owner" />
</div>
