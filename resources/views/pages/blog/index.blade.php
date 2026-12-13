@extends('layouts.app')

@section('content')
    @php
        $sortRouteName = $selectedCategory ? 'blog.category' : 'blog.index';
        $sortRouteParams = array_filter([
            'locale' => app()->getLocale(),
            'slug' => $selectedCategory?->slug,
        ]);
        $categoryTabs = [[
            'key' => 'all',
            'label' => __('blog.all_categories'),
            'icon' => 'article',
            'url' => route('blog.index', ['locale' => app()->getLocale(), 'sort' => $sort]),
            'active' => $selectedCategory === null,
        ]];

        foreach ($categories as $category) {
            $categoryTabs[] = [
                'key' => $category->slug,
                'label' => $category->title,
                'icon' => 'article',
                'count' => $category->published_posts_count,
                'url' => route('blog.category', ['locale' => app()->getLocale(), 'slug' => $category->slug, 'sort' => $sort]),
                'active' => $selectedCategory?->is($category) ?? false,
            ];
        }

        $sortTabs = [
            [
                'key' => 'latest',
                'label' => __('blog.latest'),
                'icon' => 'clock',
                'url' => route($sortRouteName, $sortRouteParams + ['sort' => 'latest']),
                'active' => $sort === 'latest',
            ],
            [
                'key' => 'popular',
                'label' => __('blog.popular'),
                'icon' => 'trending-up',
                'url' => route($sortRouteName, $sortRouteParams + ['sort' => 'popular']),
                'active' => $sort === 'popular',
            ],
        ];

        $formatBlogDate = static function ($date): string {
            if (! $date) {
                return '-';
            }

            return $date->format('j').'-'.__('blog.months.'.((int) $date->format('n'))).', '.$date->format('Y');
        };
    @endphp

    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <div class="dashboard-header-bar">
                    <x-page-header
                        icon="article"
                        :title="$selectedCategory ? $selectedCategory->title : __('blog.overview_title')"
                        :description="$selectedCategory?->description ?: __('blog.page_description')"
                    />

                    <div class="dashboard-page-actions">
                        <x-ui.tabs
                            :items="$sortTabs"
                            :aria-label="__('blog.sort_label')"
                        />
                    </div>
                </div>

                {{-- The category list is open-ended, so it takes its own row under the
                     header instead of a column inside it. --}}
                <x-ui.tabs
                    class="mt-4"
                    :items="$categoryTabs"
                    :aria-label="__('blog.categories_label')"
                    wide
                />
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
