<div
    x-show="outcome"
    x-cloak
    x-ref="outcomeNotice"
    class="material-outcome material-print-hide flex items-start gap-3 rounded-2xl border p-3.5 text-[13px] leading-5 ring-1 sm:p-4 sm:text-sm border-brand-200 bg-brand-50 text-brand-950 ring-brand-100 dark:border-brand-500/30 dark:bg-brand-500/15 dark:text-brand-50 dark:ring-brand-500/20"
    role="status"
    aria-live="polite"
>
    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl shadow-theme-xs ring-1 sm:h-10 sm:w-10 bg-brand-600 text-white ring-brand-700/10 dark:bg-brand-500 dark:text-white dark:ring-brand-300/20">
        <x-menu.icon name="notification" class="h-5 w-5" />
    </span>
    <p class="min-w-0 flex-1 whitespace-pre-line break-words pt-0.5 [overflow-wrap:anywhere]"><span x-text="outcome ? outcome.before : ''"></span><a
            x-show="outcome && outcome.label"
            class="rounded-sm font-semibold underline underline-offset-2 hover:no-underline focus:outline-none focus-visible:ring-2 focus-visible:ring-current focus-visible:ring-offset-1"
            :href="outcome && outcome.url ? outcome.url : '#'"
            x-text="outcome ? outcome.label : ''"></a><span x-text="outcome ? outcome.after : ''"></span></p>
    <button
        type="button"
        class="inline-flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg transition focus:outline-none focus:ring-2 text-brand-700 hover:bg-brand-100 focus:ring-brand-500/40 dark:text-brand-100 dark:hover:bg-white/10"
        @click="outcome = null"
        aria-label="{{ __('navigation.close') }}"
    >
        <x-menu.icon name="x" class="h-4 w-4" />
    </button>
</div>
