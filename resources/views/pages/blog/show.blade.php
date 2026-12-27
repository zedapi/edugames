@extends('layouts.app')

@section('content')
    @php
        $formatBlogDate = static function ($date, bool $withTime = false): string {
            if (! $date) {
                return '-';
            }

            $formatted = $date->format('j').'-'.__('blog.months.'.((int) $date->format('n'))).', '.$date->format('Y');

            return $withTime ? $formatted.' '.$date->format('H:i') : $formatted;
        };
    @endphp

    <div class="space-y-6">
        <article class="overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            @if ($post->cover_url)
                @php($coverSrcset = \App\Support\MediaAssetUrl::srcset($post->coverImage))
                <div class="aspect-[16/10] w-full overflow-hidden border-b border-gray-100 bg-gray-100 dark:border-gray-800 dark:bg-gray-900/40">
                    <img
                        src="{{ $post->cover_url }}"
                        @if ($coverSrcset) srcset="{{ $coverSrcset }}" sizes="(min-width: 1024px) 50rem, 100vw" @endif
                        alt="{{ $post->title }}"
                        width="1280"
                        height="800"
                        fetchpriority="high"
                        class="h-full w-full object-cover"
                    />
                </div>
            @endif

            <div class="px-5 py-6 sm:px-7 sm:py-7 lg:px-10">
                <div class="flex items-start gap-4">
                    <a
                        href="{{ route('blog.index', ['locale' => app()->getLocale()]) }}"
                        class="dashboard-page-tile dashboard-page-tile--back mt-0.5"
                        aria-label="{{ __('blog.back_to_blog') }}"
                        title="{{ __('blog.back_to_blog') }}"
                    >
                        <x-menu.icon name="arrow-left" class="h-5 w-5" aria-hidden="true" />
                    </a>
                    <div class="min-w-0">
                        <h1 class="hyphens-auto break-words text-2xl font-semibold leading-tight text-gray-900 sm:text-3xl dark:text-white/90">
                            {{ $post->title }}
                        </h1>
                        @if ($post->excerpt)
                            <p class="mt-3 text-base leading-7 text-gray-500 dark:text-gray-400">
                                {{ $post->excerpt }}
                            </p>
                        @endif
                    </div>
                </div>

                <div class="mt-5 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-gray-500 dark:text-gray-400">
                    @if ($post->category)
                        <a href="{{ $post->category->publicUrl() }}" class="inline-flex items-center gap-1.5 font-medium text-brand-600 transition hover:text-brand-700 dark:text-brand-300 dark:hover:text-brand-200">
                            <x-menu.icon name="article" class="h-4 w-4" aria-hidden="true" />
                            {{ $post->category->title }}
                        </a>
                    @endif
                    @if ($post->author?->name)
                        <span class="inline-flex items-center gap-1.5">
                            <x-menu.icon name="user-profile" class="h-4 w-4 text-gray-400" aria-hidden="true" />
                            {{ __('blog.written_by') }} {{ $post->author->name }}
                            <x-verified-badge :user="$post->author" />
                        </span>
                    @endif
                    <time datetime="{{ $post->published_at?->toIso8601String() }}" class="inline-flex items-center gap-1.5">
                        <x-menu.icon name="calendar" class="h-4 w-4 text-gray-400" aria-hidden="true" />
                        {{ $formatBlogDate($post->published_at, true) }}
                    </time>
                    <span class="inline-flex items-center gap-1.5">
                        <x-menu.icon name="eye" class="h-4 w-4 text-gray-400" aria-hidden="true" />
                        {{ number_format($post->views_count) }} {{ __('blog.views') }}
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <x-menu.icon name="clock" class="h-4 w-4 text-gray-400" aria-hidden="true" />
                        {{ $post->reading_time_minutes === 1 ? __('blog.minute_read') : __('blog.minutes_read', ['count' => $post->reading_time_minutes]) }}
                    </span>
                </div>

                <div class="blog-content mt-7 text-gray-700 dark:text-gray-300">
                    {!! $post->content !!}
                </div>

                @auth
                    <div
                        class="mt-8 flex flex-wrap items-center gap-3 border-t border-gray-100 pt-6 dark:border-gray-800"
                        x-data="blogReaction({
                            url: @js(route('api.blog.reaction', ['post' => $post->getKey()])),
                            likes: {{ (int) $post->likes_count }},
                            dislikes: {{ (int) $post->dislikes_count }},
                            mine: {{ (int) ($viewerReaction ?? 0) }},
                        })"
                    >
                        <button
                            type="button"
                            x-on:click="react(1)"
                            x-bind:disabled="pending"
                            x-bind:aria-pressed="(mine === 1).toString()"
                            x-bind:class="mine === 1 ? 'border-brand-200 bg-brand-50 text-brand-700 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-200' : 'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-300'"
                            class="inline-flex min-h-10 items-center gap-2 rounded-xl border px-4 py-2 text-sm font-medium transition disabled:opacity-60"
                        >
                            <x-menu.icon name="thumb-up" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ __('blog.reaction.like') }}</span>
                            <span class="tabular-nums" x-text="likes"></span>
                        </button>

                        <button
                            type="button"
                            x-on:click="react(-1)"
                            x-bind:disabled="pending"
                            x-bind:aria-pressed="(mine === -1).toString()"
                            x-bind:class="mine === -1 ? 'border-error-200 bg-error-50 text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200' : 'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-300'"
                            class="inline-flex min-h-10 items-center gap-2 rounded-xl border px-4 py-2 text-sm font-medium transition disabled:opacity-60"
                        >
                            <x-menu.icon name="thumb-down" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ __('blog.reaction.dislike') }}</span>
                            <span class="tabular-nums" x-text="dislikes"></span>
                        </button>

                        <p class="text-sm text-error-600 dark:text-error-300" x-show="error" x-cloak x-text="@js(__('blog.reaction.failed'))"></p>
                    </div>
                @else
                    <div class="mt-8 flex flex-wrap items-center gap-3 border-t border-gray-100 pt-6 text-sm text-gray-500 dark:border-gray-800 dark:text-gray-400">
                        <span class="inline-flex items-center gap-1.5">
                            <x-menu.icon name="thumb-up" class="h-4 w-4 text-gray-400" aria-hidden="true" />
                            {{ number_format($post->likes_count) }}
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <x-menu.icon name="thumb-down" class="h-4 w-4 text-gray-400" aria-hidden="true" />
                            {{ number_format($post->dislikes_count) }}
                        </span>
                        <a href="{{ route('games.guest-gate.login', ['locale' => app()->getLocale(), 'path' => route('blog.show', ['locale' => app()->getLocale(), 'slug' => $post->slug], false)]) }}" class="font-medium text-brand-600 transition hover:text-brand-700 dark:text-brand-300">
                            {{ __('blog.reaction.sign_in') }}
                        </a>
                    </div>
                @endauth
            </div>
        </article>

        @if ($gameCard)
            <section class="rounded-[10px] border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03] sm:p-6">
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">{{ __('blog.game_card.heading') }}</h2>

                <a href="{{ $gameCard['url'] }}" class="blog-game-card group mt-4 flex min-w-0 gap-3 rounded-[10px] border border-gray-200 p-4 transition hover:border-brand-200 hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-800 dark:hover:border-brand-500/30 dark:hover:bg-white/[0.04]">
                    <span class="mt-0.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-[10px] bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                        <x-menu.icon name="game" class="h-5 w-5" aria-hidden="true" />
                    </span>
                    <span class="min-w-0">
                        <span class="line-clamp-2 text-sm font-semibold leading-6 text-gray-900 transition group-hover:text-brand-600 dark:text-white/90 dark:group-hover:text-brand-300">{{ $gameCard['title'] }}</span>
                        <span class="mt-1 line-clamp-3 text-sm leading-6 sm:line-clamp-2 text-gray-500 dark:text-gray-400">{{ $gameCard['text'] }}</span>
                        <span class="mt-2 inline-flex items-center gap-1.5 text-sm font-medium text-brand-500 dark:text-brand-300">
                            {{ $gameCard['action'] }}
                            <x-menu.icon name="arrow-right" class="h-3.5 w-3.5" aria-hidden="true" />
                        </span>
                    </span>
                </a>
            </section>
        @endif

        @if ($relatedPosts->isNotEmpty())
            <section class="rounded-[10px] border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03] sm:p-6">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">{{ __('blog.related_posts') }}</h2>
                    <a href="{{ route('blog.index', ['locale' => app()->getLocale()]) }}" class="text-sm font-medium text-brand-500 hover:text-brand-600">
                        {{ __('blog.browse_blog') }}
                    </a>
                </div>

                <div class="blog-related-list mt-4 grid gap-3 md:grid-cols-3">
                    @foreach ($relatedPosts as $related)
                        <a href="{{ $related->publicUrl() }}" class="blog-related-item group flex min-w-0 gap-3 rounded-[10px] border border-gray-200 p-4 transition hover:border-brand-200 hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-800 dark:hover:border-brand-500/30 dark:hover:bg-white/[0.04]">
                            <span class="mt-0.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-[10px] bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                                <x-menu.icon name="article" class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <span class="min-w-0">
                                <span class="line-clamp-2 text-sm font-semibold leading-6 text-gray-900 transition group-hover:text-brand-600 dark:text-white/90 dark:group-hover:text-brand-300">{{ $related->title }}</span>
                                <span class="mt-1 line-clamp-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $related->excerpt }}</span>
                                <span class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                                    <span class="inline-flex items-center gap-1.5">
                                        <x-menu.icon name="clock" class="h-3.5 w-3.5 text-gray-400" aria-hidden="true" />
                                        {{ $related->reading_time_minutes === 1 ? __('blog.minute_read') : __('blog.minutes_read', ['count' => $related->reading_time_minutes]) }}
                                    </span>
                                </span>
                            </span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
@endsection

@push('scripts')
    <script type="application/ld+json">
        {!! json_encode([
            '@'.'context' => 'https://schema.org',
            '@type' => 'Article',
            'headline' => $post->title,
            'description' => $post->meta_description ?: $post->excerpt,
            'datePublished' => $post->published_at?->toAtomString(),
            'dateModified' => $post->updated_at?->toAtomString(),
            'author' => $post->author?->name ? (
                (int) $post->author_id === config('edugames.blog.platform_author.id')
                    ? [
                        '@type' => 'Person',
                        'name' => config('edugames.blog.platform_author.name'),
                        'jobTitle' => config('edugames.blog.platform_author.job_title'),
                    ]
                    : [
                        '@type' => 'Person',
                        'name' => $post->author->name,
                    ]
            ) : null,
            'image' => $post->cover_url ? [$post->cover_url] : null,
            'mainEntityOfPage' => url()->current(),
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE) !!}
    </script>
@endpush
