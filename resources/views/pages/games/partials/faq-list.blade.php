<div class="space-y-3">
    @foreach ($items as $faq)
        <details class="group rounded-[10px] border border-gray-200 bg-white px-4 py-2 dark:border-gray-800 dark:bg-white/[0.03] sm:px-5">
            <summary class="grid min-h-10 cursor-pointer list-none grid-cols-[minmax(0,1fr)_auto] items-center gap-3 rounded-lg text-left text-sm font-semibold text-gray-900 outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-white/90">
                <span class="min-w-0 break-words leading-6">{{ $faq['question'] }}</span>
                <span class="flex h-10 w-10 items-center justify-center text-gray-500 dark:text-gray-400">
                    <x-menu.icon name="chevron-down" class="h-4 w-4 shrink-0 transition group-open:rotate-180" aria-hidden="true" />
                </span>
            </summary>
            <p class="mt-2 pb-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $faq['answer'] }}</p>
            @if (! empty($faq['link']))
                <a
                    href="{{ $faq['link']['url'] }}"
                    class="mb-2 inline-flex min-h-10 items-center gap-2 rounded-lg text-sm font-semibold text-brand-600 transition hover:text-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 dark:text-brand-300 dark:hover:text-brand-200"
                >
                    {{ $faq['link']['label'] }}
                    <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                </a>
            @endif
        </details>
    @endforeach
</div>
