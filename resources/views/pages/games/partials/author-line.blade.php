<div class="mt-3 flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
    <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" />
    <span class="min-w-0 truncate">{{ $set->authorLine() }}</span>
    <x-verified-badge :user="$set->owner" />
</div>
