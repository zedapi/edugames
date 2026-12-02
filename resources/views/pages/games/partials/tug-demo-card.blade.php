@php
    $playUrl = route('games.tug-of-war.demo.play', ['locale' => app()->getLocale(), 'slug' => $demo['slug']]);
    $countLabel = ($demo['mode'] ?? 'quiz') === 'math'
        ? __('games.questions_generated')
        : trans_choice('games.questions_count', (int) $demo['questions_count'], ['count' => (int) $demo['questions_count']]);
    $playsCount = (int) ($demo['plays_count'] ?? 0);
    $playsLabel = \App\Support\PlayCount::label($playsCount);
    $languageLabel = strtoupper((string) ($demo['language'] ?? 'UZ'));
    $demoImage = \App\Support\DemoImage::for($demo);
    $authorName = trim((string) ($demo['author'] ?? config('edugames.games.tug_of_war.demo_author', 'EduGames.uz')));
@endphp

<article class="group relative flex h-full flex-col overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-1 hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30">
    <a
        href="{{ $playUrl }}"
        class="absolute inset-0 z-0 rounded-[10px]"
        aria-label="{{ $demo['title'] }}"
    ></a>

    <div class="relative z-10 pointer-events-none">
        <div class="aspect-[16/9] overflow-hidden rounded-t-[10px] border-b border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-900">
            @if ($demoImage)
                <img
                    src="{{ $demoImage['src'] }}"
                    @if ($demoImage['srcset'] !== '') srcset="{{ $demoImage['srcset'] }}" sizes="{{ $demoImage['sizes'] }}" @endif
                    width="{{ $demoImage['width'] }}"
                    height="{{ $demoImage['height'] }}"
                    alt="{{ $demo['title'] }}"
                    class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                    loading="lazy"
                    decoding="async"
                >
            @endif
        </div>
    </div>

    <div class="relative z-10 flex flex-1 flex-col p-4 pointer-events-none">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <h2 class="line-clamp-2 text-base font-semibold tracking-tight text-gray-900 dark:text-white/90 sm:text-lg">{{ $demo['title'] }}</h2>
                <p class="mt-1 line-clamp-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $demo['description'] }}</p>
            </div>
            <div class="flex shrink-0 items-start gap-2">
                <span class="inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-2.5 py-1 text-[11px] font-semibold text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                    <x-menu.icon name="sparkles" class="h-3.5 w-3.5" />
                    {{ $demo['badge'] }}
                </span>
            </div>
        </div>

        <div class="mt-3 flex flex-wrap gap-2 text-[11px] font-medium text-gray-500 dark:text-gray-400">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                <x-menu.icon name="shield-check" class="h-3.5 w-3.5 text-brand-500" />
                {{ __('games.public_label') }}
            </span>
            <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                <x-menu.icon name="sparkles" class="h-3.5 w-3.5 text-brand-500" />
                {{ $languageLabel }}
            </span>
            <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                <x-menu.icon name="article" class="h-3.5 w-3.5 text-brand-500" />
                {{ $countLabel }}
            </span>
            <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                <x-menu.icon name="play-circle" class="h-3.5 w-3.5 text-brand-500" />
                {{ $playsLabel }}
            </span>
        </div>

        @if ($authorName !== '')
            <div class="mt-3 inline-flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                <x-menu.icon name="user-profile" class="h-4 w-4" />
                {{ __('games.by_author', ['name' => $authorName]) }}
            </div>
        @endif

        <div class="mt-auto flex flex-col gap-2 pt-4 pointer-events-auto">
            <a
                href="{{ $playUrl }}"
                class="relative z-20 inline-flex h-11 w-full items-center justify-center gap-2 rounded-2xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-sm transition hover:-translate-y-0.5 hover:bg-brand-600 hover:shadow-theme-md"
            >
                <x-menu.icon name="play-circle" class="h-4 w-4" />
                {{ __('games.play_tug_of_war') }}
            </a>
        </div>
    </div>
</article>
