@extends('layouts.app')

@php
    $initialContent = old('content', $post->content ?? '');
    $publishedAtValue = old('published_at', $post->published_at?->format('Y-m-d\TH:i'));
    $isPublished = (bool) old('is_published', $post->is_published ?? false);
    $isScheduled = filled($publishedAtValue);
@endphp

@push('head')
    @vite('resources/js/pages/blog-post-form.js')
@endpush

@section('content')
    @if ($errors->any())
        <div class="mb-6 rounded-2xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200">
            {{ $errors->first() }}
        </div>
    @endif

    <form
        method="post"
        action="{{ $formAction }}"
        enctype="multipart/form-data"
        class="space-y-6"
        id="blog-post-form"
        x-data="blogPostForm(@js([
            'published' => $isPublished,
            'scheduleOpen' => $isScheduled,
            'initialContent' => $initialContent,
            'contentPlaceholder' => __('blog.content'),
        ]))"
    >
        @csrf
        @if ($formMethod !== 'POST')
            @method($formMethod)
        @endif

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="grid gap-6 md:grid-cols-2">
                <div>
                    <label for="blog-post-locale" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.locale') }}<span class="text-error-500">*</span></label>
                    <select id="blog-post-locale" name="locale" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        @foreach (\App\Support\Localization::enabled() as $locale => $meta)
                            <option value="{{ $locale }}" @selected(old('locale', $post->locale) === $locale)>{{ $meta['native'] }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="blog-post-category" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.category') }}</label>
                    <select id="blog-post-category" name="category_id" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        <option value="">{{ __('blog.no_category') }}</option>
                        @foreach ($categories as $category)
                            <option
                                value="{{ $category->getKey() }}"
                                data-locale="{{ $category->locale }}"
                                @selected((string) old('category_id', $post->category_id) === (string) $category->getKey())
                            >
                                [{{ strtoupper($category->locale) }}] {{ $category->title }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="md:col-span-2">
                    <label for="blog-post-title" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.title') }}<span class="text-error-500">*</span></label>
                    <input id="blog-post-title" type="text" name="title" value="{{ old('title', $post->title) }}" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                </div>

                <div class="md:col-span-2">
                    <label for="blog-post-slug" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.slug') }}</label>
                    <input id="blog-post-slug" type="text" name="slug" value="{{ old('slug', $post->slug) }}" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                </div>

                <div class="md:col-span-2">
                    <label for="blog-post-excerpt" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.excerpt') }}</label>
                    <textarea id="blog-post-excerpt" name="excerpt" rows="4" class="w-full rounded-2xl border border-gray-300 bg-white px-4 py-3 text-sm leading-7 text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">{{ old('excerpt', $post->excerpt) }}</textarea>
                </div>

                <div class="md:col-span-2">
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.content') }}<span class="text-error-500">*</span></label>
                    <input type="hidden" name="content" id="blog-content-input" value="{{ $initialContent }}">
                    <div class="blog-editor rounded-2xl border border-gray-300 bg-white dark:border-gray-700 dark:bg-gray-900">
                        <div id="blog-content-editor"></div>
                    </div>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('blog.content_help') }}</p>
                </div>

                <div class="md:col-span-2">
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.cover_image') }}</label>
                    <input type="file" name="cover_image" accept=".jpg,.jpeg,.png,.webp" class="block w-full rounded-xl border border-gray-300 bg-white px-3 py-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                    @if ($post->cover_url)
                        <div class="mt-4">
                            <p class="mb-2 text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.current_image') }}</p>
                            <div class="flex h-48 w-full items-center justify-center rounded-2xl border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-900/40 sm:w-80">
                                <img src="{{ $post->cover_url }}" alt="{{ $post->title }}" class="max-h-full max-w-full object-contain" />
                            </div>
                            <label class="mt-3 inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <input type="checkbox" name="remove_cover_image" value="1" class="h-4 w-4 rounded border-gray-300 text-brand-500 dark:border-gray-600 dark:bg-gray-900">
                                <x-menu.icon name="trash" class="h-4 w-4 text-gray-400" aria-hidden="true" />
                                {{ __('blog.remove_image') }}
                            </label>
                        </div>
                    @endif
                </div>

                <div class="md:col-span-2 rounded-2xl border border-gray-200 p-4 dark:border-gray-700">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex flex-wrap items-center gap-3">
                            <label class="inline-flex items-center gap-3 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <input x-model="published" type="checkbox" name="is_published" value="1" @checked($isPublished) class="peer sr-only">
                                <span class="relative inline-flex h-7 w-12 items-center rounded-full bg-gray-200 transition peer-checked:bg-brand-500 dark:bg-gray-700">
                                    <span class="absolute left-1 h-5 w-5 rounded-full bg-white shadow-theme-xs transition" :class="published ? 'translate-x-5' : 'translate-x-0'"></span>
                                </span>
                                {{ __('blog.is_published') }}
                            </label>

                            <label class="inline-flex items-center gap-3 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $post->is_featured ?? false)) class="h-4 w-4 rounded border-gray-300 text-brand-500 focus:ring-brand-500">
                                {{ __('blog.is_featured') }}
                            </label>
                        </div>

                        <button
                            type="button"
                            class="inline-flex h-10 items-center justify-center gap-2 rounded-xl border px-4 text-sm font-medium transition"
                            :class="scheduleOpen ? 'border-brand-200 bg-brand-50 text-brand-600 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5'"
                            x-on:click="toggleSchedule()"
                        >
                            <x-menu.icon name="clock" class="h-4 w-4" aria-hidden="true" />
                            {{ __('blog.schedule') }}
                        </button>
                    </div>

                    <div x-show="scheduleOpen" x-transition class="mt-4" style="display: none;">
                        <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.published_at') }}</label>
                        <input x-bind:disabled="!scheduleOpen" type="datetime-local" name="published_at" value="{{ $publishedAtValue }}" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('blog.schedule_help') }}</p>
                    </div>
                </div>

                <div>
                    <label for="blog-post-meta-title" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.meta_title') }}</label>
                    <input id="blog-post-meta-title" type="text" name="meta_title" value="{{ old('meta_title', $post->meta_title) }}" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                </div>

                <div class="md:col-span-2">
                    <label for="blog-post-meta-description" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.meta_description') }}</label>
                    <textarea id="blog-post-meta-description" name="meta_description" rows="4" class="w-full rounded-2xl border border-gray-300 bg-white px-4 py-3 text-sm leading-7 text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">{{ old('meta_description', $post->meta_description) }}</textarea>
                </div>
            </div>
        </section>

        <div class="flex flex-wrap gap-3">
            <button type="submit" class="inline-flex items-center justify-center rounded-xl bg-brand-500 px-5 py-3 text-sm font-medium text-white transition hover:bg-brand-600">
                {{ $formMethod === 'POST' ? __('blog.save') : __('blog.update') }}
            </button>
            <a href="{{ route('blog.manage.index', ['locale' => app()->getLocale()]) }}" class="inline-flex items-center justify-center rounded-xl border border-gray-200 px-5 py-3 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                {{ __('blog.cancel') }}
            </a>
        </div>
    </form>
@endsection
