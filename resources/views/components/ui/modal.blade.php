@props([
    'isOpen' => false,
    'showCloseButton' => true,
    'titleId' => null,
    'descriptionId' => null,
    'closeLabel' => __('navigation.close'),
    'initialFocus' => null,
    'closeWatcher' => false,
])

<div x-data="uiModal({ open: @js($isOpen), initialFocus: @js($initialFocus), {{ $closeWatcher ? 'closeWatcher: true, ' : '' }}close() { this.open = false } })" x-effect="sync(open)" x-show="open" x-cloak @keydown.escape.window="requestClose()" @keydown.tab="trapFocus($event)" @app:close-modal.window="open = false"
    class="modal fixed inset-0 z-[100120] flex items-center justify-center overflow-y-auto bg-gray-950/55 p-4 backdrop-blur-sm print:hidden sm:p-6"
    {{ $attributes->except('class') }}>

    <!-- Backdrop -->
    <div class="fixed inset-0 h-full w-full"
        aria-hidden="true"
        x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
    </div>

    <!-- Modal Content -->
    <div x-ref="dialog" @click.stop role="dialog" aria-modal="true"
        @if ($titleId) aria-labelledby="{{ $titleId }}" @endif
        @if ($descriptionId) aria-describedby="{{ $descriptionId }}" @endif
        tabindex="-1"
        class="relative w-full max-h-[calc(100dvh-3rem)] overflow-y-auto rounded-2xl border border-gray-200 bg-white shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900 {{ $attributes->get('class') }}"
        x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0 transform scale-95"
        x-transition:enter-end="opacity-100 transform scale-100" x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100 transform scale-100"
        x-transition:leave-end="opacity-0 transform scale-95">

        <!-- Close Button -->
        @if ($showCloseButton)
            <button type="button" @click="requestClose()" aria-label="{{ $closeLabel }}"
                class="absolute right-3 top-3 z-10 flex h-10 w-10 items-center justify-center rounded-xl border border-gray-200 bg-white text-gray-500 transition-colors hover:bg-gray-50 hover:text-gray-700 focus:outline-none focus:ring-2 focus:ring-brand-300/50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-white sm:right-5 sm:top-5">
                <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
            </button>
        @endif

        <!-- Modal Body -->
        <div>
            {{ $slot }}
        </div>
    </div>
</div>
