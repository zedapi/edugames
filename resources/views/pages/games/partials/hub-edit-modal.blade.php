{{--
    Quick "edit details" modal shared by every game hub.
    Driven by the page-level gameHubPage() state (editMetaOpen, editMetaForm, …),
    which is opened via the `open-edit-meta` event dispatched from a set card menu.
--}}
<div
    x-data="uiModal({ initialFocus: '#hub-edit-meta-name' })"
    x-effect="sync(editMetaOpen)"
    x-show="editMetaOpen"
    x-cloak
    x-transition.opacity
    x-on:keydown.escape.window="closeEditMeta()"
    @keydown.tab="trapFocus($event)"
    class="fixed inset-0 z-[100120] flex items-center justify-center overflow-y-auto bg-gray-950/55 px-4 py-6 backdrop-blur-sm print:hidden"
    role="dialog"
    aria-modal="true"
    aria-labelledby="hub-edit-meta-title"
    style="display: none;"
>
    <div
        x-ref="dialog"
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0 scale-95"
        x-transition:enter-end="opacity-100 scale-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100 scale-100"
        x-transition:leave-end="opacity-0 scale-95"
        class="dialog-width-form relative flex flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white text-left shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900"
        @click.stop
    >
        <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
            <div class="flex min-w-0 items-center gap-3">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-500 ring-1 ring-brand-100/70 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                    <x-menu.icon name="edit" class="h-4 w-4" />
                </span>
                <div class="min-w-0">
                    <h3 id="hub-edit-meta-title" class="truncate text-base font-semibold leading-6 text-gray-900 dark:text-white">{{ __('games.card_edit.title') }}</h3>
                    <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">{{ __('games.card_edit.subtitle') }}</p>
                </div>
            </div>
            <button
                type="button"
                @click="closeEditMeta()"
                aria-label="{{ __('navigation.close') }}"
                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-500 transition hover:bg-gray-50 hover:text-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-700 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-white"
            >
                <x-menu.icon name="x" class="h-4 w-4" />
            </button>
        </div>

        <form @submit.prevent="submitEditMeta()" class="space-y-4 px-5 py-5">
            <div>
                <div class="mb-1 flex items-center justify-between gap-2">
                    <label for="hub-edit-meta-name" class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-600 dark:text-gray-300">
                        <x-menu.icon name="article" class="h-3.5 w-3.5 text-brand-500" />
                        <span>{{ __('games.fields.title') }}<span class="text-error-500">*</span></span>
                    </label>
                    <span class="text-[11px] tabular-nums text-gray-400" x-text="`${editMetaForm.title.length}/${editMetaMaxTitle}`"></span>
                </div>
                <input
                    id="hub-edit-meta-name"
                    x-ref="editMetaTitleInput"
                    x-model="editMetaForm.title"
                    :maxlength="editMetaMaxTitle"
                    type="text"
                    placeholder="{{ __('games.placeholders.title') }}"
                    class="h-11 w-full rounded-xl border border-gray-200 bg-white px-3 text-sm text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
                >
            </div>

            <div>
                <div class="mb-1 flex items-center justify-between gap-2">
                    <label for="hub-edit-meta-description" class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-600 dark:text-gray-300">
                        <x-menu.icon name="book-open" class="h-3.5 w-3.5 text-brand-500" />
                        <span>{{ __('games.fields.description') }}<template x-if="editMetaDescriptionRequired()"><span class="text-error-500">*</span></template></span>
                    </label>
                    <span class="text-[11px] tabular-nums text-gray-400" x-text="`${editMetaForm.description.length}/${editMetaMaxDescription}`"></span>
                </div>
                <textarea
                    id="hub-edit-meta-description"
                    x-model="editMetaForm.description"
                    :maxlength="editMetaMaxDescription"
                    rows="3"
                    placeholder="{{ __('games.placeholders.description') }}"
                    class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-sm text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
                ></textarea>
            </div>

            <p x-show="editMetaError" x-cloak x-text="editMetaError" class="rounded-lg bg-error-50 px-3 py-2 text-sm text-error-600 dark:bg-error-500/10 dark:text-error-300"></p>

            <div class="flex gap-3 pt-1">
                <button
                    type="button"
                    @click="closeEditMeta()"
                    :disabled="editMetaSaving"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 disabled:opacity-60 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/[0.03]"
                >
                    {{ __('games.card_edit.cancel') }}
                </button>
                <button
                    type="submit"
                    :disabled="editMetaSaving"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-70"
                >
                    <x-menu.icon name="check" class="h-4 w-4" x-show="!editMetaSaving" />
                    <svg x-show="editMetaSaving" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path></svg>
                    {{ __('games.card_edit.save') }}
                </button>
            </div>
        </form>
    </div>
</div>
