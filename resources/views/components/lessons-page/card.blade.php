@props(['lesson', 'opens' => 0, 'eager' => false, 'heading' => 'h2'])

@php
    $picture = $lesson->smallCover();
@endphp

<article data-lesson-card="{{ $lesson->slug }}" class="group relative flex h-full flex-col rounded-[10px] border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-1 hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30">
    <a
        href="{{ $lesson->url() }}"
        class="absolute inset-0 z-0 rounded-[10px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:focus-visible:ring-brand-300"
        aria-label="{{ $lesson->title }}"
    ></a>

    <div class="relative z-10 pointer-events-none">
        <div class="aspect-[16/9] overflow-hidden rounded-t-[10px] border-b border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-900">
            @if ($picture === null)
                <span class="flex h-full items-center justify-center text-gray-400">
                    <x-menu.icon name="presentation" class="h-8 w-8" aria-hidden="true" />
                </span>
            @else
                <img
                    src="{{ $picture }}"
                    width="640"
                    height="360"
                    alt=""
                    class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                    @if (! $eager) loading="lazy" @endif
                    decoding="async"
                >
            @endif
        </div>
    </div>

    <div class="relative z-10 flex flex-1 flex-col p-4 pointer-events-none">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <{{ $heading }} class="line-clamp-2 break-words text-base font-semibold tracking-tight text-gray-900 dark:text-white/90 sm:text-lg">{{ $lesson->title }}</{{ $heading }}>
                <p class="mt-1 line-clamp-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $lesson->summary }}</p>
            </div>
            @if ($lesson->draft)
                <span data-lesson-draft class="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-brand-50 px-2.5 py-1 text-[11px] font-semibold text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                    <x-menu.icon name="edit" class="h-3.5 w-3.5" aria-hidden="true" />
                    {{ __('lessons.page.draft') }}
                </span>
            @endif
        </div>

        <div class="mt-3 flex flex-wrap gap-2 text-[11px] font-medium text-gray-500 dark:text-gray-400">
            @foreach ($lesson->chips($opens) as $icon => $text)
                <span data-chip class="inline-flex max-w-full shrink-0 items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                    <x-menu.icon :name="$icon" class="h-3.5 w-3.5 shrink-0 text-brand-500" aria-hidden="true" />
                    <span class="min-w-0 truncate">{{ $text }}</span>
                </span>
            @endforeach
        </div>

        <div class="mt-3 flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
            <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" aria-hidden="true" />
            <span class="min-w-0 truncate">{{ __('games.by_author', ['name' => $lesson::AUTHOR]) }}</span>
        </div>

        <div class="mt-auto flex flex-col gap-2 pt-4 pointer-events-auto">
            <a
                href="{{ $lesson->presentUrl() }}"
                class="relative z-20 inline-flex h-11 w-full whitespace-nowrap items-center justify-center gap-2 rounded-2xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-sm transition hover:-translate-y-0.5 hover:bg-brand-600 hover:shadow-theme-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-brand-300 dark:focus-visible:ring-offset-gray-900"
            >
                <x-menu.icon name="play-circle" class="h-4 w-4" aria-hidden="true" />
                {{ __('lessons.page.start') }}
            </a>
            <a
                href="{{ $lesson->url() }}"
                class="inline-flex h-11 w-full whitespace-nowrap items-center justify-center gap-2 rounded-2xl border border-gray-200 bg-white/90 px-4 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:-translate-y-0.5 hover:border-brand-200 hover:text-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30 dark:focus-visible:ring-brand-300"
            >
                <x-menu.icon name="presentation" class="h-4 w-4" aria-hidden="true" />
                {{ __('lessons.page.view') }}
            </a>
        </div>
    </div>
</article>
