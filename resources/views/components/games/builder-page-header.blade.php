@props([
    'backHref',
    'backLabel',
    'title',
    'description' => null,
    'badge' => null,
    'badgeIcon' => 'game',
])

<section {{ $attributes->class(['overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]']) }}>
    <div class="border-b border-gray-100 px-5 py-3 dark:border-gray-800">
        <div class="flex min-w-0 flex-col gap-2">
            <div class="flex min-w-0 items-center gap-4">
                <a
                    href="{{ $backHref }}"
                    class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl border border-gray-200 bg-white text-gray-500 shadow-theme-xs transition hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-brand-500/30 dark:hover:text-brand-300"
                    aria-label="{{ $backLabel }}"
                    title="{{ $backLabel }}"
                >
                    <x-menu.icon name="chevron-left" class="h-5 w-5" />
                </a>

                <div class="flex min-w-0 flex-1 flex-wrap items-center gap-x-3 gap-y-1.5">
                    <h1 class="min-w-0 max-w-full break-words text-xl font-semibold text-gray-800 dark:text-white/90">{{ $title }}</h1>

                    @if (filled($badge))
                        <div class="inline-flex shrink-0 items-center gap-2 rounded-full bg-gray-100 px-3 py-1.5 text-sm font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">
                            <x-menu.icon :name="$badgeIcon" class="h-4 w-4 text-brand-500" />
                            {{ $badge }}
                        </div>
                    @endif
                </div>
            </div>

            @if (filled($description))
                <p class="max-w-3xl break-words text-sm leading-7 text-gray-500 dark:text-gray-400">{{ $description }}</p>
            @endif
        </div>
    </div>
</section>
