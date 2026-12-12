<div
    x-data="uiModal({ close() { closeImageReuse() }, initialFocus: '[data-image-reuse-row], [data-image-reuse-close]', closeWatcher: true })"
    x-effect="sync(imageReuse.open)"
    x-show="imageReuse.open"
    x-cloak
    x-on:keydown.escape.window="requestClose()"
    x-on:keydown.tab="trapFocus($event)"
    x-on:click.self="requestClose()"
    data-image-reuse-dialog
    class="fixed inset-0 z-[100120] flex items-end justify-center bg-gray-950/55 backdrop-blur-sm print:hidden sm:items-center sm:p-6"
>
    <div
        x-ref="dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="image-reuse-dialog-title"
        tabindex="-1"
        class="relative flex max-h-[85dvh] w-full flex-col overflow-hidden rounded-t-2xl border border-gray-200 bg-white shadow-theme-xl outline-none sm:max-h-[80dvh] sm:max-w-lg sm:rounded-2xl xl:max-w-xl dark:border-gray-800 dark:bg-gray-900"
    >
        <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-4 py-3 sm:px-5 dark:border-gray-800">
            <div class="flex min-w-0 items-start gap-3">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-500 ring-1 ring-brand-100/70 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                    <x-menu.icon name="copy" class="h-4 w-4" aria-hidden="true" />
                </span>
                <div class="min-w-0">
                    <h2 id="image-reuse-dialog-title" class="min-w-0 text-base font-semibold leading-6 text-gray-900 dark:text-white">{{ __('games.builder.reuse_image_title') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('games.builder.reuse_image_scope') }}</p>
                </div>
            </div>
            <button
                type="button"
                data-image-reuse-close
                @click="requestClose()"
                aria-label="{{ __('navigation.close') }}"
                class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-500 transition hover:bg-gray-50 hover:text-gray-700 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5 dark:hover:text-white"
            >
                <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
            </button>
        </div>

        {{-- Only the header and the footer are fixed bands: the controls, the
             status line and the rows scroll together, so Apply stays reachable on
             a short viewport (measured at 360x420). --}}
        <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain">
        <div class="flex flex-wrap gap-2 px-4 pt-3 sm:px-5" x-show="imageReuseRows().length > 0">
            <button
                type="button"
                data-image-reuse-select-all
                @click="selectAllImageReuseRows()"
                class="inline-flex min-h-10 items-center gap-2 rounded-full border border-gray-200 bg-white px-3.5 text-sm font-medium text-gray-700 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300"
            >
                <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                {{ __('games.builder.reuse_image_select_all') }}
            </button>
            <button
                type="button"
                data-image-reuse-filter
                @click="toggleImageReuseFilter()"
                :aria-pressed="imageReuse.onlyWithoutImage ? 'true' : 'false'"
                class="inline-flex min-h-10 items-center gap-2 rounded-full border px-3.5 text-sm font-medium transition"
                :class="imageReuse.onlyWithoutImage
                    ? 'border-brand-300 bg-brand-50 text-brand-600 dark:border-brand-500/40 dark:bg-brand-500/10 dark:text-brand-300'
                    : 'border-gray-200 bg-white text-gray-700 hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300'"
            >
                <x-menu.icon name="image" class="h-4 w-4" aria-hidden="true" />
                {{ __('games.builder.reuse_image_filter') }}
            </button>
            {{-- The filter hides rows but never drops their ticks, so the count
                 that matters is stated beside the number the filter hides (F22).
                 It shares the controls row rather than adding a band, which on a
                 phone would push the footer out of the sheet. --}}
            <p
                class="w-full text-xs leading-5 text-gray-500 dark:text-gray-400"
                x-show="imageReuseAllRows().length > 0"
                data-image-reuse-selection-status
                x-text="@js(__('games.builder.reuse_image_selection_status', ['selected' => '__SELECTED__', 'hidden' => '__HIDDEN__'])).replace('__SELECTED__', imageReuseSelectedRows().length).replace('__HIDDEN__', imageReuseHiddenCount())"
            ></p>
        </div>

        <ul class="space-y-1 px-2 py-2 sm:px-3" x-show="imageReuseRows().length > 0">
            <template x-for="row in imageReuseRows()" :key="`image-reuse-${imageReuseKey(row)}`">
                <li>
                    <label
                        :for="`image-reuse-row-${imageReuseKey(row)}`"
                        class="flex min-h-12 cursor-pointer items-center gap-3 rounded-xl px-2 py-1.5 transition hover:bg-gray-50 has-[input:disabled]:cursor-not-allowed has-[input:disabled]:opacity-60 has-[input:focus-visible]:ring-3 has-[input:focus-visible]:ring-brand-500/20 dark:hover:bg-white/5"
                    >
                        <input
                            type="checkbox"
                            :id="`image-reuse-row-${imageReuseKey(row)}`"
                            data-image-reuse-row
                            class="h-6 w-6 shrink-0 cursor-pointer rounded-md accent-brand-500 disabled:cursor-not-allowed"
                            :checked="imageReuseRowSelected(row)"
                            :disabled="row.imageUploading"
                            @change="toggleImageReuseRow(row, $event.target.checked)"
                        >
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-medium text-gray-800 dark:text-white/90" x-text="imageReuseRowTitle(row)"></span>
                            <span class="block truncate text-sm text-gray-500 dark:text-gray-400" x-text="imageReuseRowPrompt(row) || @js(__('games.builder.reuse_image_untitled'))"></span>
                        </span>
                        {{-- The words replace the dashed placeholder rather than
                             adding a fourth element, so the row keeps its width
                             at 320px: the state shrinks before the prompt does. --}}
                        <span class="min-w-0 max-w-[6.5rem] shrink truncate text-right text-xs text-gray-500 dark:text-gray-400" x-text="imageReuseRowState(row)"></span>
                        <img
                            x-show="imageReuseRowPreview(row)"
                            :src="imageReuseRowPreview(row) || null"
                            alt=""
                            class="h-10 w-10 shrink-0 rounded-lg border border-gray-200 bg-white object-cover dark:border-gray-700 dark:bg-gray-900"
                        >
                    </label>
                </li>
            </template>
        </ul>

        <div class="flex flex-col items-center gap-3 px-4 py-8 text-center sm:px-5" x-show="imageReuseRows().length === 0" x-cloak>
            <span class="flex h-14 w-14 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-white/5 dark:text-gray-400">
                <x-menu.icon name="image" class="h-7 w-7" aria-hidden="true" />
            </span>
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('games.builder.reuse_image_empty') }}</p>
        </div>
        </div>

        <div class="border-t border-gray-100 px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] sm:px-5 sm:pb-4 dark:border-gray-800">
            <div role="status" data-image-reuse-replace-status>
                <p
                    id="image-reuse-replace-warning"
                    x-show="imageReuseReplaceCount() > 0"
                    x-cloak
                    class="mb-3 flex items-start gap-2 rounded-xl bg-warning-50 px-3 py-2 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-300"
                >
                    <x-menu.icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                    <span x-text="@js(__('games.builder.reuse_image_replace_warning', ['count' => '__COUNT__'])).replace('__COUNT__', imageReuseReplaceCount())"></span>
                </p>
            </div>
            <div class="flex gap-3">
                <button
                    type="button"
                    @click="requestClose()"
                    class="inline-flex h-11 min-w-0 flex-1 items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/[0.03]"
                >
                    {{ __('common.cancel') }}
                </button>
                <button
                    type="button"
                    data-image-reuse-apply
                    :aria-describedby="imageReuseReplaceCount() > 0 ? 'image-reuse-replace-warning' : null"
                    @click="applyImageReuse()"
                    :disabled="imageReuseSelectedRows().length === 0"
                    class="inline-flex h-11 flex-[1.4] items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-brand-500 px-3 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60"
                >
                    <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                    <span x-text="@js(__('games.builder.reuse_image_apply', ['count' => '__COUNT__'])).replace('__COUNT__', imageReuseSelectedRows().length)"></span>
                </button>
            </div>
        </div>
    </div>
</div>
