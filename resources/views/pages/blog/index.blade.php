@extends('layouts.app')

@section('content')
    @php
        $sortRouteName = $selectedCategory ? 'blog.category' : 'blog.index';
        $sortRouteParams = array_filter([
            'locale' => app()->getLocale(),
            'slug' => $selectedCategory?->slug,
        ]);
        $formatBlogDate = static function ($date): string {
            if (! $date) {
                return '-';
            }

            return $date->format('j').'-'.__('blog.months.'.((int) $date->format('n'))).', '.$date->format('Y');
        };
    @endphp

    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="article" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            @if ($selectedCategory)
                                <h1 class="dashboard-page-title">
                                    {{ $selectedCategory->title }}
                                </h1>
                            @else
                                <h1 class="dashboard-page-title">
                                    {{ __('blog.overview_title') }}
                                </h1>
                            @endif
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">
                        {{ $selectedCategory?->description ?: __('blog.page_description') }}
                    </p>

                    <nav class="mt-5 w-full min-w-0" aria-labelledby="blog-categories-label">
                        <p id="blog-categories-label" class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ __('blog.categories_label') }}</p>

                        <div class="mt-2 flex w-full flex-wrap gap-1 rounded-xl bg-gray-100 p-1 dark:bg-white/[0.06] sm:w-fit sm:max-w-full">
                            <a
                                href="{{ route('blog.index', ['locale' => app()->getLocale(), 'sort' => $sort]) }}"
                                @if ($selectedCategory === null) aria-current="page" @endif
                                class="inline-flex min-h-10 items-center gap-2 rounded-lg px-3.5 py-1.5 text-sm transition {{ $selectedCategory === null ? 'bg-white font-semibold text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'font-medium text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200' }}"
                            >
                                <x-menu.icon name="article" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                {{ __('blog.all_categories') }}
                            </a>

                            @foreach ($categories as $category)
                                <a
                                    href="{{ route('blog.category', ['locale' => app()->getLocale(), 'slug' => $category->slug, 'sort' => $sort]) }}"
                                    @if ($selectedCategory?->is($category)) aria-current="page" @endif
                                    class="inline-flex min-h-10 min-w-0 max-w-full items-center gap-2 rounded-lg px-3.5 py-1.5 text-sm transition {{ $selectedCategory?->is($category) ? 'bg-white font-semibold text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'font-medium text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200' }}"
                                >
                                    <x-menu.icon name="article" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    <span class="min-w-0 truncate">{{ $category->title }}</span>
                                    <span class="rounded-full px-1.5 py-0.5 text-[11px] font-semibold {{ $selectedCategory?->is($category) ? 'bg-gray-100 text-gray-600 dark:bg-white/10 dark:text-gray-200' : 'bg-gray-200/70 text-gray-500 dark:bg-white/10 dark:text-gray-300' }}">
                                        {{ $category->published_posts_count }}
                                    </span>
                                </a>
                            @endforeach
                        </div>
                    </nav>
                </div>

                <div class="dashboard-page-actions self-start">
                    <nav class="min-w-0" aria-labelledby="blog-sort-label">
                        <p id="blog-sort-label" class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ __('blog.sort_label') }}</p>

                        <div class="mt-2 flex w-full min-w-0 rounded-xl bg-gray-100 p-1 dark:bg-white/[0.06] sm:inline-flex sm:w-auto">
                            <a
                                href="{{ route($sortRouteName, $sortRouteParams + ['sort' => 'latest']) }}"
                                @if ($sort === 'latest') aria-current="page" @endif
                                class="inline-flex min-h-10 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-lg px-3 text-sm font-semibold transition sm:flex-none sm:px-3.5 {{ $sort === 'latest' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200' }}"
                            >
                                <x-menu.icon name="clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="min-w-0 truncate">{{ __('blog.latest') }}</span>
                            </a>
                            <a
                                href="{{ route($sortRouteName, $sortRouteParams + ['sort' => 'popular']) }}"
                                @if ($sort === 'popular') aria-current="page" @endif
                                class="inline-flex min-h-10 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-lg px-3 text-sm font-semibold transition sm:flex-none sm:px-3.5 {{ $sort === 'popular' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200' }}"
                            >
                                <x-menu.icon name="trending-up" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="min-w-0 truncate">{{ __('blog.popular') }}</span>
                            </a>
                        </div>
                    </nav>
                </div>
            </div>

            @if ($posts->count() > 0)
                <div class="dashboard-surface-body">
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        @foreach ($posts as $post)
                            <article class="dashboard-subcard dashboard-subcard--interactive group flex h-full flex-col overflow-hidden">
                                <a href="{{ $post->publicUrl() }}" class="block" tabindex="-1" aria-hidden="true">
                                    @if ($post->cover_url)
                                        <div class="aspect-[16/10] w-full overflow-hidden bg-gray-50 dark:bg-gray-900">
                                            <img src="{{ $post->cover_url }}" alt="{{ $post->title }}" class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]" loading="lazy" />
                                        </div>
                                    @else
                                        <div class="flex aspect-[16/10] w-full items-center justify-center bg-brand-50 text-brand-300 dark:bg-brand-500/10 dark:text-brand-500/40">
                                            <x-menu.icon name="article" class="h-10 w-10" aria-hidden="true" />
                                        </div>
                                    @endif
                                </a>

                                <div class="flex flex-1 flex-col p-4">
                                    <a href="{{ $post->publicUrl() }}" class="block">
                                        <h2 class="line-clamp-2 text-base font-semibold leading-6 text-gray-900 transition group-hover:text-brand-600 dark:text-white/90 dark:group-hover:text-brand-300">
                                            {{ $post->title }}
                                        </h2>
                                    </a>

                                    <p class="mt-2 line-clamp-2 min-h-12 text-sm leading-6 text-gray-500 dark:text-gray-400">
                                        {{ $post->excerpt }}
                                    </p>

                                    <div class="mt-4 flex flex-wrap items-center gap-x-3 gap-y-2 text-xs text-gray-500 dark:text-gray-400">
                                        <time datetime="{{ $post->published_at?->toIso8601String() }}" class="inline-flex items-center gap-1.5">
                                            <x-menu.icon name="calendar" class="h-3.5 w-3.5 text-gray-400" aria-hidden="true" />
                                            {{ $formatBlogDate($post->published_at) }}
                                        </time>
                                        <span class="inline-flex items-center gap-1.5">
                                            <x-menu.icon name="clock" class="h-3.5 w-3.5 text-gray-400" aria-hidden="true" />
                                            {{ $post->reading_time_minutes === 1 ? __('blog.minute_read') : __('blog.minutes_read', ['count' => $post->reading_time_minutes]) }}
                                        </span>
                                    </div>

                                    <div class="mt-auto flex items-center justify-between gap-3 pt-4">
                                        <span class="inline-flex items-center gap-1.5 text-sm text-gray-500 dark:text-gray-400">
                                            <x-menu.icon name="eye" class="h-4 w-4 text-gray-400" aria-hidden="true" />
                                            {{ number_format($post->views_count) }} {{ __('blog.views') }}
                                        </span>
                                        <a href="{{ $post->publicUrl() }}" class="inline-flex min-h-10 items-center gap-1.5 text-sm font-medium text-brand-600 transition hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300 dark:text-brand-300">
                                            {{ __('blog.read_more') }}
                                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                        </a>
                                    </div>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </div>

                @if ($posts->hasPages())
                    <div class="dashboard-surface-footer">
                        {{ $posts->links() }}
                    </div>
                @endif
            @else
                <div class="dashboard-empty-state">
                    <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                        <x-menu.icon name="article" class="h-7 w-7" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('blog.no_posts_title') }}</h2>
                    <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('blog.no_posts_text') }}</p>
                </div>
            @endif
        </section>
    </div>
@endsection
