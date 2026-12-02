{{-- The read-only state of a set whose allowance has lapsed (O-77(d)). The edit
     entries stay visible and disabled rather than disappearing, so the owner can
     see what changed and why, and the note carries the one way back. --}}
<button
    type="button"
    role="menuitem"
    disabled
    class="flex w-full cursor-not-allowed items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-400 dark:text-gray-500"
>
    <x-menu.icon name="edit" class="h-4 w-4" aria-hidden="true" />
    {{ __('games.edit_set') }}
</button>
<button
    type="button"
    role="menuitem"
    disabled
    class="flex w-full cursor-not-allowed items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-400 dark:text-gray-500"
>
    <x-menu.icon name="info" class="h-4 w-4" aria-hidden="true" />
    {{ __('games.card_edit.action') }}
</button>
<div class="mt-1 rounded-xl bg-warning-50 px-3 py-3 ring-1 ring-warning-100 dark:bg-warning-500/10 dark:ring-warning-500/20">
    <div class="flex items-start gap-2.5">
        <x-menu.icon name="lock" class="mt-0.5 h-4 w-4 shrink-0 text-warning-600 dark:text-warning-300" aria-hidden="true" />
        <div class="min-w-0">
            <p class="text-xs leading-5 text-warning-800 dark:text-warning-100">{{ __('games.frozen.reason') }}</p>
            <a
                href="{{ route('pricing.index', ['locale' => app()->getLocale()]) }}"
                class="mt-1.5 inline-flex items-center gap-1.5 text-xs font-semibold text-warning-900 underline underline-offset-2 transition hover:text-warning-700 dark:text-warning-50 dark:hover:text-warning-200"
            >
                <x-menu.icon name="sparkles" class="h-3.5 w-3.5" aria-hidden="true" />
                {{ __('games.frozen.cta') }}
            </a>
        </div>
    </div>
</div>
