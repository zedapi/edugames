@props([
    'align' => 'responsive',
    'variant' => 'header',
])

@php
    use Illuminate\Support\Str;

    $menuId = 'theme-menu-'.Str::uuid();
    $triggerId = $menuId.'-trigger';
    $triggerClass = $variant === 'floating'
        ? 'inline-flex size-14 items-center justify-center rounded-full bg-brand-500 text-white shadow-lg transition-colors hover:bg-brand-600 focus:outline-hidden focus:ring-4 focus:ring-brand-500/20'
        : 'relative flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-700 transition-colors hover:bg-gray-100 hover:text-gray-800 sm:h-11 sm:w-11 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-gray-800 dark:hover:text-white';
@endphp

<div
    x-cloak
    class="relative shrink-0"
    x-data="themeDropdown({ align: @js($align) })"
    @click.away="closeDropdown()"
    @resize.window="repositionIfOpen()"
    @scroll.window="repositionIfOpen()"
>
    <button
        id="{{ $triggerId }}"
        x-ref="trigger"
        class="{{ $triggerClass }}"
        type="button"
        aria-label="{{ __('navigation.change_theme') }}"
        aria-haspopup="menu"
        aria-controls="{{ $menuId }}"
        :aria-expanded="dropdownOpen.toString()"
        @click="toggleDropdown()"
        @keydown.arrow-down.prevent="openDropdown()"
        @keydown.arrow-up.prevent="openDropdown()"
    >
        <x-menu.icon
            name="monitor"
            class="h-5 w-5"
            x-show="$store.theme.mode === 'system'"
            aria-hidden="true"
        />
        <x-menu.icon
            name="sun"
            class="h-5 w-5"
            x-show="$store.theme.mode === 'light'"
            aria-hidden="true"
        />
        <x-menu.icon
            name="moon"
            class="h-5 w-5"
            x-show="$store.theme.mode === 'dark'"
            aria-hidden="true"
        />
    </button>

    <div
        id="{{ $menuId }}"
        x-ref="panel"
        x-show="dropdownOpen"
        x-transition:enter="transition ease-out duration-100"
        x-transition:enter-start="transform opacity-0 scale-95"
        x-transition:enter-end="transform opacity-100 scale-100"
        x-transition:leave="transition ease-in duration-75"
        x-transition:leave-start="transform opacity-100 scale-100"
        x-transition:leave-end="transform opacity-0 scale-95"
        class="fixed z-[100000] w-[min(13rem,calc(100vw-1rem))] max-w-[calc(100vw-1rem)] rounded-[10px] border border-gray-200 bg-white p-2 shadow-theme-lg dark:border-gray-800 dark:bg-gray-dark"
        style="display: none;"
        x-bind:style="panelStyle"
        role="menu"
        aria-orientation="vertical"
        aria-labelledby="{{ $triggerId }}"
        @keydown.escape.stop.prevent="closeAndFocusTrigger()"
        @keydown.arrow-down.stop.prevent="moveOptionFocus(1)"
        @keydown.arrow-up.stop.prevent="moveOptionFocus(-1)"
        @keydown.home.stop.prevent="focusBoundaryOption('first')"
        @keydown.end.stop.prevent="focusBoundaryOption('last')"
        @keydown.tab="closeDropdown()"
    >
        <button
            type="button"
            data-theme-option
            data-theme-mode="system"
            role="menuitemradio"
            :aria-checked="($store.theme.mode === 'system').toString()"
            class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition-colors hover:bg-gray-100 focus:bg-gray-100 focus:outline-hidden dark:text-gray-300 dark:hover:bg-white/5 dark:focus:bg-white/5"
            :class="{ 'text-brand-500 dark:text-brand-400': $store.theme.mode === 'system' }"
            @click="selectTheme('system')"
        >
            <x-menu.icon name="monitor" class="h-5 w-5 shrink-0" aria-hidden="true" />
            <span class="min-w-0 flex-1 truncate">{{ __('navigation.theme_system') }}</span>
            <x-menu.icon
                name="check"
                class="h-4 w-4 shrink-0"
                x-show="$store.theme.mode === 'system'"
                aria-hidden="true"
            />
        </button>

        <button
            type="button"
            data-theme-option
            data-theme-mode="light"
            role="menuitemradio"
            :aria-checked="($store.theme.mode === 'light').toString()"
            class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition-colors hover:bg-gray-100 focus:bg-gray-100 focus:outline-hidden dark:text-gray-300 dark:hover:bg-white/5 dark:focus:bg-white/5"
            :class="{ 'text-brand-500 dark:text-brand-400': $store.theme.mode === 'light' }"
            @click="selectTheme('light')"
        >
            <x-menu.icon name="sun" class="h-5 w-5 shrink-0" aria-hidden="true" />
            <span class="min-w-0 flex-1 truncate">{{ __('navigation.theme_light') }}</span>
            <x-menu.icon
                name="check"
                class="h-4 w-4 shrink-0"
                x-show="$store.theme.mode === 'light'"
                aria-hidden="true"
            />
        </button>

        <button
            type="button"
            data-theme-option
            data-theme-mode="dark"
            role="menuitemradio"
            :aria-checked="($store.theme.mode === 'dark').toString()"
            class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition-colors hover:bg-gray-100 focus:bg-gray-100 focus:outline-hidden dark:text-gray-300 dark:hover:bg-white/5 dark:focus:bg-white/5"
            :class="{ 'text-brand-500 dark:text-brand-400': $store.theme.mode === 'dark' }"
            @click="selectTheme('dark')"
        >
            <x-menu.icon name="moon" class="h-5 w-5 shrink-0" aria-hidden="true" />
            <span class="min-w-0 flex-1 truncate">{{ __('navigation.theme_dark') }}</span>
            <x-menu.icon
                name="check"
                class="h-4 w-4 shrink-0"
                x-show="$store.theme.mode === 'dark'"
                aria-hidden="true"
            />
        </button>
    </div>
</div>
