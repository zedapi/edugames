<div @class(['flex shrink-0 flex-col items-stretch gap-1.5 sm:items-end', $createClass ?? ''])>
    <a
        href="{{ $createUrl }}"
        class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 focus-visible:ring-offset-2 active:bg-brand-700 dark:focus-visible:ring-offset-gray-900"
        @if ($createGate && ! $createGate->allowed) aria-describedby="hub-create-limit-badge" @endif
    >
        <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
        {{ $createLabel }}
    </a>
    @if ($createGate && ! $createGate->allowed && $createGate->reason !== null)
        <span
            id="hub-create-limit-badge"
            data-creation-limit-badge="{{ $createGate->reason }}"
            class="inline-flex items-center justify-center gap-1.5 self-start rounded-full bg-warning-50 px-2.5 py-1 text-xs font-medium text-warning-700 ring-1 ring-warning-200 dark:bg-warning-500/15 dark:text-warning-300 dark:ring-warning-500/30 sm:self-end"
        >
            <x-menu.icon name="lock" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
            {{ __('games.creation_gate.title.'.$createGate->reason) }}
        </span>
    @endif
</div>
