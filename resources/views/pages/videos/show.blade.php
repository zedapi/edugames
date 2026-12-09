@extends('layouts.app')

@section('content')
    @php
        $authorName = $lesson->oembed_author_name ?: $lesson->creator?->name;
        $platformAuthor = blank($lesson->oembed_author_name) ? $lesson->creator : null;
    @endphp

    <div class="space-y-6">
        {{-- Video player --}}
        <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="relative w-full" style="padding-bottom: 56.25%;">
                <iframe
                    src="{{ $lesson->embedUrl() }}"
                    title="{{ $lesson->title }}"
                    class="absolute inset-0 h-full w-full"
                    frameborder="0"
                    allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                    allowfullscreen
                    loading="lazy"
                    referrerpolicy="strict-origin-when-cross-origin"
                ></iframe>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 px-5 py-4 text-sm dark:border-gray-800">
                <span class="text-gray-500 dark:text-gray-400">{{ __('videos.open_on_youtube_hint') }}</span>
                <a
                    href="{{ $lesson->watchUrl() }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center gap-2 font-medium text-brand-500 hover:text-brand-600 dark:text-brand-400"
                >
                    <x-menu.icon name="youtube" class="h-4 w-4" />
                    {{ __('videos.open_on_youtube') }}
                </a>
            </div>
        </section>

        {{-- Title & description --}}
        <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="flex items-start gap-4">
                <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-sky-50 text-sky-600 ring-1 ring-sky-100 dark:bg-sky-500/10 dark:text-sky-300 dark:ring-sky-500/20">
                    <x-menu.icon name="play-circle" class="h-6 w-6" />
                </span>
                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold text-gray-800 dark:text-white/90">{{ $lesson->title }}</h1>

                    <div class="mt-3 flex flex-wrap items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                            <x-menu.icon name="youtube" class="h-3.5 w-3.5 text-error-500" />
                            YouTube
                        </span>
                        @if ($authorName)
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                <x-menu.icon name="user-profile" class="h-3.5 w-3.5 text-brand-500" />
                                {{ __('videos.youtube_author', ['author' => $authorName]) }}
                                <x-verified-badge :user="$platformAuthor" size="xs" />
                            </span>
                        @endif
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                            <x-menu.icon name="play-circle" class="h-3.5 w-3.5 text-sky-500" />
                            {{ strtoupper($lesson->locale) }}
                        </span>
                        @if ($lesson->published_at)
                            <time datetime="{{ $lesson->published_at->toIso8601String() }}" class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                <x-menu.icon name="calendar" class="h-3.5 w-3.5 text-sky-500" />
                                {{ $lesson->published_at->format('d.m.Y') }}
                            </time>
                        @endif
                    </div>
                </div>
            </div>

            @if ($lesson->description)
                <div class="mt-4 text-sm leading-7 text-gray-600 dark:text-gray-400 whitespace-pre-line">
                    {{ $lesson->description }}
                </div>
            @endif
        </section>

        {{-- Back link --}}
        <div>
            <a href="{{ \App\Support\Localization::path('/videos') }}"
                class="inline-flex items-center gap-2 text-sm text-brand-500 hover:text-brand-600 dark:text-brand-400">
                <x-menu.icon name="chevron-left" class="h-4 w-4" />
                {{ __('videos.back_to_list') }}
            </a>
        </div>
    </div>
@endsection
