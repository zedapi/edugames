@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="play-circle" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('videos.title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('videos.subtitle') }}</p>
                </div>
            </div>

            @if ($lessons->count() > 0)
                <div class="dashboard-surface-body">
                    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($lessons as $lesson)
                            @php
                                $authorName = $lesson->oembed_author_name ?: $lesson->creator?->name;
                                $platformAuthor = blank($lesson->oembed_author_name) ? $lesson->creator : null;
                            @endphp

                            <article
                                x-data="{ playing: false }"
                                class="group flex h-full flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-0.5 hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30"
                            >
                                <div class="relative aspect-video overflow-hidden bg-gray-100 dark:bg-gray-800">
                                    <div class="pointer-events-none absolute left-3 top-3 z-10 inline-flex items-center gap-1.5 rounded-full bg-white/90 px-2.5 py-1 text-xs font-semibold text-gray-700 shadow-theme-xs backdrop-blur dark:bg-gray-900/80 dark:text-gray-200">
                                        <x-menu.icon name="youtube" class="h-3.5 w-3.5 text-error-500" />
                                        YouTube
                                    </div>

                                    <template x-if="playing">
                                        <iframe
                                            src="{{ $lesson->embedUrl(true) }}"
                                            title="{{ $lesson->title }}"
                                            class="absolute inset-0 h-full w-full"
                                            frameborder="0"
                                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                                            allowfullscreen
                                            referrerpolicy="strict-origin-when-cross-origin"
                                        ></iframe>
                                    </template>

                                    <button
                                        type="button"
                                        x-show="! playing"
                                        @click="playing = true"
                                        class="absolute inset-0 block h-full w-full"
                                        aria-label="{{ __('videos.play', ['title' => $lesson->title]) }}"
                                    >
                                        <img
                                            src="{{ $lesson->thumbnailUrl() }}"
                                            alt="{{ $lesson->title }}"
                                            class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                                            loading="lazy"
                                        />
                                        <span class="absolute inset-0 flex items-center justify-center bg-gray-950/10 transition group-hover:bg-gray-950/20">
                                            <span class="flex h-14 w-14 items-center justify-center rounded-full bg-white text-brand-600 shadow-theme-md transition group-hover:bg-brand-500 group-hover:text-white dark:bg-gray-900 dark:text-brand-300">
                                                <x-menu.icon name="play-circle" class="h-8 w-8" />
                                            </span>
                                        </span>
                                    </button>
                                </div>

                                <div class="flex flex-1 flex-col p-4">
                                    <h2 class="text-base font-semibold leading-6 text-gray-800 transition group-hover:text-brand-600 dark:text-white/90 dark:group-hover:text-brand-300">
                                        {{ $lesson->title }}
                                    </h2>

                                    <div class="mt-3 flex flex-wrap items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                                        @if ($authorName)
                                            <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                                <x-menu.icon name="user-profile" class="h-3.5 w-3.5 text-brand-500" />
                                                {{ __('videos.youtube_author', ['author' => $authorName]) }}
                                                <x-verified-badge :user="$platformAuthor" size="xs" />
                                            </span>
                                        @endif
                                        @if ($lesson->published_at)
                                            <time datetime="{{ $lesson->published_at->toIso8601String() }}" class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                                <x-menu.icon name="calendar" class="h-3.5 w-3.5 text-brand-500" />
                                                {{ $lesson->published_at->format('d.m.Y') }}
                                            </time>
                                        @endif
                                    </div>

                                    @if ($lesson->description)
                                        <p class="mt-3 line-clamp-3 text-sm leading-6 text-gray-500 dark:text-gray-400">
                                            {{ $lesson->description }}
                                        </p>
                                    @endif

                                    <div class="mt-auto flex flex-col gap-2 pt-4 sm:flex-row">
                                        <button
                                            type="button"
                                            @click="playing = true"
                                        class="inline-flex min-h-10 flex-1 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2 text-sm font-semibold text-white transition hover:bg-brand-600"
                                        >
                                            <x-menu.icon name="play-circle" class="h-4 w-4" />
                                            {{ __('videos.view') }}
                                        </button>

                                        <a
                                            href="{{ $lesson->watchUrl() }}"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="inline-flex min-h-10 flex-1 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]"
                                        >
                                            <x-menu.icon name="youtube" class="h-4 w-4 text-error-500" />
                                            {{ __('videos.open_on_youtube') }}
                                        </a>
                                    </div>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </div>

                @if ($lessons->hasPages())
                    <div class="dashboard-surface-footer">
                        {{ $lessons->links() }}
                    </div>
                @endif
            @else
                <div class="dashboard-surface-body flex flex-1 flex-col items-center justify-center text-center">
                    <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                        <x-menu.icon name="play-circle" class="h-8 w-8" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('videos.empty') }}</h2>
                </div>
            @endif
        </section>
    </div>
@endsection
