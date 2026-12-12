{{-- Follows the image-reuse dialog, not <x-ui.confirm-modal>: an explicit
     initialFocus on the field, role="dialog", a pinned footer and a bottom sheet
     on phones. The value it edits is mirrored into a hidden input in the form. --}}
<div
    x-data="uiModal({ initialFocus: '#gradeOtherInput' })"
    x-effect="sync(gradeOtherOpen)"
    x-show="gradeOtherOpen"
    x-cloak
    x-transition.opacity
    x-on:keydown.escape.window="closeGradeOther()"
    @keydown.tab="trapFocus($event)"
    class="fixed inset-0 z-[100120] flex items-end justify-center overflow-y-auto bg-gray-950/55 px-4 py-6 backdrop-blur-sm sm:items-center print:hidden"
    role="dialog"
    aria-modal="true"
    aria-labelledby="gradeOtherTitle"
    style="display: none;"
>
    <div
        x-ref="dialog"
        class="dialog-width-confirm relative flex max-h-[85dvh] flex-col overflow-hidden rounded-t-2xl border border-gray-200 bg-white text-left shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900 sm:rounded-2xl"
        @click.stop
    >
        <div class="border-b border-gray-100 px-5 py-4 dark:border-gray-800">
            <h3 id="gradeOtherTitle" class="text-base font-semibold leading-6 text-gray-900 dark:text-white">{{ __('games.grade_other_dialog.title') }}</h3>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('games.grade_other_dialog.description') }}</p>
        </div>

        <div class="overflow-y-auto px-5 py-4">
            <label for="gradeOtherInput" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('games.fields.grade_other') }}</label>
            <input
                id="gradeOtherInput"
                type="text"
                maxlength="40"
                x-model="gradeOtherDraft"
                @keydown.enter.prevent="confirmGradeOther()"
                class="h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
                placeholder="{{ __('games.grade_other_dialog.placeholder') }}"
            >
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-gray-100 px-5 py-4 pb-[max(1rem,env(safe-area-inset-bottom))] dark:border-gray-800">
            <button
                type="button"
                x-show="hasGradeOther()"
                @click="clearGradeOther()"
                class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5"
            >
                <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                {{ __('games.grade_other_dialog.clear') }}
            </button>
            <button
                type="button"
                @click="closeGradeOther()"
                class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-200 bg-white px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5"
            >
                {{ __('common.cancel') }}
            </button>
            <button
                type="button"
                @click="confirmGradeOther()"
                class="inline-flex min-h-10 items-center justify-center rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white transition hover:bg-brand-600"
            >
                {{ __('games.grade_other_dialog.confirm') }}
            </button>
        </div>
    </div>
</div>
