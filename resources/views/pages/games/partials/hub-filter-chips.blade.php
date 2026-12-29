<ul class="flex gap-2 {{ $listClass }}" aria-label="{{ __('games.applied_filters_label') }}">
    @foreach ($chips as $chip)
        <li>
            <a
                href="{{ $chip['url'] }}"
@if ($tabParam !== null)
                :href="tabUrl(@js($chip['url']))"
@endif
                class="inline-flex {{ $chipClass }} items-center gap-1.5 rounded-full bg-white px-3 text-sm font-medium text-gray-700 ring-1 ring-gray-200 transition hover:ring-brand-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 dark:bg-gray-900 dark:text-gray-200 dark:ring-gray-700"
                aria-label="{{ __('games.remove_filter', ['filter' => $chip['label']]) }}"
            >
                <span>{{ $chip['label'] }}</span>
                <x-menu.icon name="x" class="h-3.5 w-3.5 text-gray-500" aria-hidden="true" />
            </a>
        </li>
    @endforeach
</ul>
