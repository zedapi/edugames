@if (! empty($creationLimit))
    @include('pages.games.partials.creation-limit-panel', ['variant' => 'alert'])
@elseif (isset($creationGate) && $creationGate->nearLimit())
    <div
        x-data="{ open: true }"
        x-show="open"
        role="status"
        data-creation-near-limit
        class="flex items-center gap-3 rounded-2xl border border-warning-200 bg-warning-50 py-1.5 pl-4 pr-1.5 text-sm text-warning-800 dark:border-warning-500/30 dark:bg-warning-500/15 dark:text-warning-100"
    >
        <x-menu.icon name="info" class="h-4 w-4 shrink-0" aria-hidden="true" />
        <p class="min-w-0 flex-1 break-words py-1.5">{{ trans_choice('games.creation_gate.near_limit', (int) $creationGate->remaining, ['count' => (int) $creationGate->remaining]) }}</p>
        <button
            type="button"
            x-on:click="open = false"
            class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-warning-700 transition hover:bg-warning-100 dark:text-warning-100 dark:hover:bg-warning-500/25"
            aria-label="{{ __('navigation.close') }}"
        >
            <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
        </button>
    </div>
@endif
