@php
    $isOwn = auth()->check() && (int) $passage->user_id === (int) auth()->id();
    $isPrivate = ! $passage->isPublic();
    $playUrl = route('games.speed-reading.play', ['locale' => $locale, 'passage' => $passage->public_id]);
    $chipClass = 'inline-flex max-w-full shrink-0 items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800';
    $excerpt = \Illuminate\Support\Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $passage->body)), 160);
@endphp

<article class="group relative flex h-full flex-col rounded-[10px] border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-1 hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30">
    <a href="{{ $playUrl }}" class="absolute inset-0 z-0 rounded-[10px]" aria-label="{{ $passage->title }}"></a>

    <div class="pointer-events-none relative z-10">
        <div class="aspect-[16/9] overflow-hidden rounded-t-[10px] border-b border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-900">
            <img
                src="{{ $cardImage }}"
                alt="{{ $passage->title }}"
                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                loading="lazy"
            >
        </div>
    </div>

    <div class="pointer-events-none relative z-10 flex flex-1 flex-col p-4">
        <div class="flex items-start justify-between gap-3">
            <h2 lang="{{ $passage->language }}" class="line-clamp-2 min-w-0 break-words text-base font-semibold tracking-tight text-gray-900 dark:text-white/90 sm:text-lg">
                {{ $passage->title }}
            </h2>

            @if ($isPrivate)
                <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-[11px] font-semibold text-gray-600 ring-1 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700">
                    <x-menu.icon name="lock" class="h-3.5 w-3.5" aria-hidden="true" />
                    {{ __('speed_reading.visibility.private') }}
                </span>
            @elseif ($isOwn)
                <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-brand-50 px-2.5 py-1 text-[11px] font-semibold text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                    {{ __('speed_reading.list.own_badge') }}
                </span>
            @endif
        </div>

        @if ($excerpt !== '')
            <p lang="{{ $passage->language }}" class="mt-1 line-clamp-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $excerpt }}</p>
        @endif

        <div class="mt-3 flex flex-wrap gap-2 text-[11px] font-medium text-gray-500 dark:text-gray-400">
            <span class="{{ $chipClass }}">
                <x-menu.icon name="globe" class="h-3.5 w-3.5 shrink-0 text-brand-500" aria-hidden="true" />
                <span class="min-w-0 truncate">{{ $languageNames[$passage->language] ?? strtoupper((string) $passage->language) }}</span>
            </span>

            @php($gradeBadge = $passage->gradeBadge() ?? $passage->grade_label)

            @if ($gradeBadge)
                <span class="{{ $chipClass }}">
                    <x-menu.icon name="layer-group" class="h-3.5 w-3.5 shrink-0 text-brand-500" aria-hidden="true" />
                    <span class="min-w-0 truncate">{{ $gradeBadge }}</span>
                </span>
            @endif

            <span class="{{ $chipClass }}">
                <x-menu.icon name="article" class="h-3.5 w-3.5 shrink-0 text-brand-500" aria-hidden="true" />
                <span class="min-w-0 truncate">{{ __('speed_reading.list.word_count', ['count' => $passage->word_count]) }}</span>
            </span>
        </div>

        <div class="pointer-events-auto mt-auto flex flex-col gap-2 pt-4">
            <a
                href="{{ $playUrl }}"
                class="relative z-20 inline-flex h-11 w-full items-center justify-center gap-2 whitespace-nowrap rounded-2xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-sm transition hover:-translate-y-0.5 hover:bg-brand-600 hover:shadow-theme-md"
            >
                <x-menu.icon name="play-circle" class="h-4 w-4" aria-hidden="true" />
                {{ __('speed_reading.actions.open') }}
            </a>

            @if ($isOwn)
                <a
                    href="{{ route('games.speed-reading.edit', ['locale' => $locale, 'passage' => $passage->public_id]) }}"
                    class="relative z-20 inline-flex h-11 w-full items-center justify-center gap-2 whitespace-nowrap rounded-2xl border border-gray-200 bg-white/90 px-4 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:-translate-y-0.5 hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30"
                >
                    <x-menu.icon name="edit" class="h-4 w-4" aria-hidden="true" />
                    {{ __('speed_reading.actions.edit') }}
                </a>
            @endif
        </div>
    </div>
</article>
