@php
    use App\Support\Localization;

    $publicBase = Localization::path('/materials/public');
    $typeFilters = [
        ['key' => null, 'label' => __('materials.public.all_types'), 'url' => $publicBase],
        ['key' => 'crossword', 'label' => __('materials.types.crossword'), 'url' => $publicBase.'?type=crossword'],
        ['key' => 'math-crossword', 'label' => __('materials.types.math-crossword'), 'url' => $publicBase.'?type=math-crossword'],
        ['key' => 'worksheet', 'label' => __('materials.types.worksheet'), 'url' => $publicBase.'?type=worksheet'],
        ['key' => 'topic', 'label' => __('materials.types.topic'), 'url' => $publicBase.'?type=topic'],
    ];

    $items = collect($materials->items())
        ->map(fn (array $material): array => [
            'title' => (string) ($material['title'] ?? ''),
            'type_label' => (string) ($material['type_label'] ?? ''),
            'summary' => (string) ($material['summary'] ?? ''),
            'author' => (string) ($material['author']['name'] ?? ''),
            'author_is_verified' => (bool) ($material['author']['is_verified'] ?? false),
            'views_count' => (int) ($material['views_count'] ?? 0),
            'view_url' => (string) ($material['public_view_url'] ?? ''),
        ])
        ->values();
@endphp

<div data-materials-panel="public">
    <div class="flex flex-wrap gap-1.5 rounded-xl bg-gray-100 p-1 dark:bg-white/[0.06]">
        @foreach ($typeFilters as $filter)
            @php($isActive = ($activeType ?? null) === $filter['key'])
            <button
                type="button"
                data-materials-panel-link="{{ $filter['url'] }}"
                @click.prevent="loadUrl(@js($filter['url']), 'public')"
                @class([
                    'inline-flex min-h-10 items-center justify-center rounded-lg px-3.5 py-1.5 text-xs font-semibold transition',
                    'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' => $isActive,
                    'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200' => ! $isActive,
                ])
                @if ($isActive) aria-current="page" @endif
            >
                {{ $filter['label'] }}
            </button>
        @endforeach
    </div>

    <div class="dashboard-surface-body">
        @if ($items->isNotEmpty())
            <div class="material-hub-grid">
                @foreach ($items as $material)
                    <article class="material-hub-card material-hub-card--interactive group">
                        <a href="{{ $material['view_url'] }}" class="material-hub-card-link" aria-label="{{ $material['title'] }}"></a>

                        <div class="material-hub-card-content">
                            <div class="flex min-w-0 flex-col">
                                @if ($material['type_label'] !== '' && $material['type_label'] !== $material['title'])
                                    <div class="mb-3 flex flex-wrap items-center gap-2">
                                        <span class="rounded-full bg-brand-50 px-2.5 py-1 text-xs font-semibold text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">{{ $material['type_label'] }}</span>
                                    </div>
                                @endif
                                <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $material['title'] }}</h2>
                                @if ($material['author'] !== '')
                                    <span class="mt-2 inline-flex min-w-0 items-center gap-1.5 text-xs font-medium text-gray-500 dark:text-gray-400">
                                        <x-menu.icon name="user-profile" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                                        <span class="truncate">{{ $material['author'] }}</span>
                                        @if ($material['author_is_verified'])
                                            <x-verified-badge :verified="$material['author_is_verified']" />
                                        @endif
                                    </span>
                                @endif
                                <p class="mt-3 line-clamp-2 text-sm leading-7 text-gray-500 dark:text-gray-400">{{ $material['summary'] ?: __('materials.saved_card_text') }}</p>
                            </div>

                            <span class="material-hub-card-cta mt-5 self-start">
                                <x-menu.icon name="eye" class="h-4 w-4" />
                                {{ __('materials.preview') }}
                            </span>
                        </div>
                    </article>
                @endforeach
            </div>

            @if ($materials->hasPages())
                <div class="mt-5 border-t border-gray-100 pt-4 dark:border-gray-800">
                    {{ $materials->links() }}
                </div>
            @endif
        @else
            <div class="dashboard-empty-state">
                <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300">
                    <x-menu.icon name="globe" class="h-7 w-7" />
                </div>
                <h2 class="text-xl font-semibold text-gray-950 dark:text-white">{{ __('materials.public.empty') }}</h2>
                <p class="text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('materials.public.empty_hint') }}</p>
            </div>
        @endif
    </div>
</div>
