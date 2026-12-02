<div class="relative {{ $wrapperClass ?? '' }}" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.stop="open = false">
    <button
        type="button"
        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 sm:w-auto"
        x-on:click="open = ! open"
        :aria-expanded="open.toString()"
        aria-haspopup="menu"
    >
        <x-menu.icon name="plus" class="h-4 w-4" />
        {{ __('games.new_set') }}
        <x-menu.icon name="chevron-down" class="h-4 w-4" />
    </button>
    <div
        x-show="open"
        x-cloak
        x-transition.opacity
        role="menu"
        class="absolute z-40 mt-2 w-64 rounded-2xl border border-gray-200 bg-white p-2 shadow-theme-lg dark:border-gray-700 dark:bg-gray-900 {{ $menuAlign ?? 'right-0' }}"
    >
        @foreach ($createOptions as $option)
            <a href="{{ $option['url'] }}" role="menuitem" class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]">
                <x-menu.icon name="game" class="h-4 w-4 text-brand-500" />
                {{ $option['label'] }}
            </a>
        @endforeach
    </div>
</div>
