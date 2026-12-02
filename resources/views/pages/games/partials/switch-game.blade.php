@php($targets = $switchTargets ?? [])

@if (count($targets) > 1)
    <section
        class="rounded-2xl border border-gray-200 bg-white p-4 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]"
        x-data="{ expanded: false }"
        aria-labelledby="switchGameHeading"
    >
        <h2 id="switchGameHeading" class="mb-1 flex items-center gap-2 text-base font-semibold text-gray-900 dark:text-white/90">
            <x-menu.icon name="game" class="h-5 w-5 text-brand-500" aria-hidden="true" />
            {{ __('games.switch.title') }}
        </h2>
        <p class="mb-3 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('games.switch.description') }}</p>

        <ul class="space-y-1.5">
            @foreach ($targets as $index => $target)
                <li @if ($index >= 5) x-show="expanded" x-cloak @endif>
                    @if ($target['native'])
                        <div
                            class="flex items-center gap-3 rounded-xl border border-brand-200 bg-brand-50 px-3 py-2 dark:border-brand-500/30 dark:bg-brand-500/10"
                            aria-current="true"
                        >
                            <img src="{{ $target['image'] }}" alt="" aria-hidden="true" class="h-9 w-9 shrink-0 rounded-lg object-cover" loading="lazy">
                            <span class="min-w-0 flex-1 truncate text-sm font-medium text-brand-700 dark:text-brand-200">{{ $target['label'] }}</span>
                            <span class="shrink-0 text-xs font-medium text-brand-600 dark:text-brand-300">{{ __('games.switch.current') }}</span>
                        </div>
                    @else
                        <a
                            href="{{ $target['url'] }}"
                            class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white px-3 py-2 transition hover:border-brand-200 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:hover:border-brand-500/30 dark:hover:bg-white/5"
                        >
                            <img src="{{ $target['image'] }}" alt="" aria-hidden="true" class="h-9 w-9 shrink-0 rounded-lg object-cover" loading="lazy">
                            <span class="min-w-0 flex-1 truncate text-sm font-medium text-gray-700 dark:text-gray-300">{{ $target['label'] }}</span>
                            <x-menu.icon name="play-circle" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
                        </a>
                    @endif
                </li>
            @endforeach
        </ul>

        @if (count($targets) > 5)
            <button
                type="button"
                @click="expanded = ! expanded"
                class="mt-3 w-full rounded-xl px-3 py-2 text-sm font-medium text-brand-600 transition hover:bg-brand-50 dark:text-brand-300 dark:hover:bg-brand-500/10"
            >
                <span x-show="! expanded">{{ __('games.switch.show_all') }}</span>
                <span x-show="expanded" x-cloak>{{ __('games.switch.show_less') }}</span>
            </button>
        @endif
    </section>
@endif
