{{--
    Reusable image lightbox for read-only game "show" pages.
    Open it from anywhere by dispatching a window event, e.g. inside an Alpine scope:
        @click="$dispatch('game-image-preview', { url: @js($url), name: @js($name) })"
--}}
<div
    x-data="{ ...uiModal(), url: '', name: '' }"
    x-effect="sync(open)"
    x-on:game-image-preview.window="open = true; url = $event.detail?.url || ''; name = $event.detail?.name || ''"
    x-on:keydown.escape.window="open = false"
    @keydown.tab="trapFocus($event)"
    x-show="open"
    x-cloak
    class="fixed inset-0 {{ $layer ?? 'z-[100120]' }} flex items-center justify-center p-4 print:hidden sm:p-6"
    style="display: none;"
>
    {{-- The dim sits on its own layer: fading the wrapper would fade the dialog with it,
         and the page behind showed through the panel for the length of the transition. --}}
    <div
        class="fixed inset-0 bg-gray-950/60 backdrop-blur-sm"
        aria-hidden="true"
        x-show="open"
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
    ></div>

    <div
        x-ref="dialog"
        role="dialog"
        aria-modal="true"
        {{-- The panel scales but never fades: the dim carries the fade, and a panel at
             partial opacity shows the page through itself for the whole transition. --}}
        x-show="open"
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="scale-95"
        x-transition:enter-end="scale-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="scale-100"
        x-transition:leave-end="scale-95"
        class="relative w-full max-w-3xl overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xl dark:border-gray-800 dark:bg-gray-900"
        @click.stop
    >
        <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
            <div class="min-w-0 truncate text-sm font-semibold text-gray-800 dark:text-white/90" x-text="name || @js(__('games.builder.image_selected'))"></div>
            <button
                type="button"
                @click="open = false"
                aria-label="{{ __('navigation.close') }}"
                class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-500 transition hover:bg-gray-50 hover:text-gray-700 dark:border-gray-700 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-white"
            >
                <x-menu.icon name="x" class="h-4 w-4" />
            </button>
        </div>

        <div class="flex items-center justify-center bg-gray-100 p-3 dark:bg-gray-950">
            <img :src="url" :alt="name" class="max-h-[75vh] w-auto max-w-full rounded-lg object-contain">
        </div>
    </div>
</div>
