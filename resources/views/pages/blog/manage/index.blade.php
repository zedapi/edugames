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

    @include('partials.form-feedback')

    @if ($errors->any())
        <div class="mb-6 rounded-2xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200">
            {{ $errors->first() }}
        </div>
    @endif

    <div
        class="space-y-6"
        x-data="{
            deleteModalOpen: false,
            deleteAction: '',
            deleteTitle: '',
            openDeleteModal(action, title) {
                this.deleteAction = action;
                this.deleteTitle = title;
                this.deleteModalOpen = true;
            },
            closeDeleteModal() {
                this.deleteModalOpen = false;
                this.deleteAction = '';
                this.deleteTitle = '';
            },
        }"
    >
        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="max-w-3xl">
                    <h1 class="text-2xl font-semibold text-gray-800 dark:text-white/90">{{ __('blog.manage_title') }}</h1>
                    <p class="mt-2 text-sm leading-7 text-gray-500 dark:text-gray-400">{{ __('blog.manage_subtitle') }}</p>
                </div>

                <div class="flex flex-wrap gap-3">
                    <a href="{{ route('blog.manage.categories.index', ['locale' => app()->getLocale()]) }}" class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                        <x-menu.icon name="article" class="h-4 w-4" />
                        {{ __('blog.manage_categories') }}
                    </a>
                    <a href="{{ route('blog.manage.create', ['locale' => app()->getLocale()]) }}" class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-brand-600">
                        <x-menu.icon name="plus" class="h-4 w-4" />
                        {{ __('blog.create_post') }}
                    </a>
                </div>
            </div>
        </section>

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <form method="get" action="{{ route('blog.manage.index', ['locale' => app()->getLocale()]) }}" class="grid gap-4 md:grid-cols-4">
                <div>
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.filter_locale') }}</label>
                    <select name="locale" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        <option value="">{{ __('blog.all_categories') }}</option>
                        @foreach (\App\Support\Localization::enabled() as $locale => $meta)
                            <option value="{{ $locale }}" @selected($filters['locale'] === $locale)>{{ $meta['native'] }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.filter_category') }}</label>
                    <select name="category" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        <option value="0">{{ __('blog.all_categories') }}</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->getKey() }}" @selected($filters['category'] === (int) $category->getKey())>[{{ strtoupper($category->locale) }}] {{ $category->title }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.filter_status') }}</label>
                    <select name="status" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        <option value="">{{ __('blog.filters') }}</option>
                        <option value="draft" @selected($filters['status'] === 'draft')>{{ __('blog.draft') }}</option>
                        <option value="scheduled" @selected($filters['status'] === 'scheduled')>{{ __('blog.scheduled') }}</option>
                        <option value="published" @selected($filters['status'] === 'published')>{{ __('blog.published') }}</option>
                    </select>
                </div>

                <div class="flex items-end gap-3">
                    <button type="submit" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600">
                        <x-menu.icon name="filter" class="h-4 w-4" />
                        {{ __('blog.filters') }}
                    </button>
                    <a href="{{ route('blog.manage.index', ['locale' => app()->getLocale()]) }}" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                        <x-menu.icon name="refresh" class="h-4 w-4" />
                        {{ __('blog.reset_filters') }}
                    </a>
                </div>
            </form>
        </section>

        <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            @if ($posts->count() > 0)
                <div class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach ($posts as $post)
                        @php
                            $state = $post->publicationState();
                            $stateClass = match ($state) {
                                'published' => 'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-300',
                                'scheduled' => 'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-300',
                                default => 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300',
                            };
                        @endphp
                        <div class="px-5 py-5">
                            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                        <span class="rounded-full bg-gray-100 px-3 py-1 dark:bg-white/5">{{ strtoupper($post->locale) }}</span>
                                        <span class="rounded-full px-3 py-1 {{ $stateClass }}">{{ __('blog.' . $state) }}</span>
                                        @if ($post->category)
                                            <span>{{ $post->category->title }}</span>
                                        @endif
                                    </div>

                                    <h2 class="mt-3 text-lg font-semibold text-gray-800 dark:text-white/90">{{ $post->title }}</h2>
                                    <p class="mt-2 text-sm leading-7 text-gray-500 dark:text-gray-400">{{ $post->excerpt }}</p>
                                    <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-xs text-gray-500 dark:text-gray-400">
                                        <span class="inline-flex items-center gap-1.5">
                                            <x-menu.icon name="eye" class="h-4 w-4 text-gray-400" />
                                            {{ number_format($post->views_count) }} {{ __('blog.views') }}
                                        </span>
                                        <span class="inline-flex items-center gap-1.5">
                                            <x-menu.icon name="calendar" class="h-4 w-4 text-gray-400" />
                                            {{ $formatBlogDate($post->published_at, true) }}
                                        </span>
                                        @if ($post->author?->name)
                                            <span class="inline-flex items-center gap-1.5">
                                                <x-menu.icon name="user-profile" class="h-4 w-4 text-gray-400" />
                                                {{ $post->author->name }}
                                                <x-verified-badge :user="$post->author" />
                                            </span>
                                        @endif
                                    </div>
                                </div>

                                <div class="flex flex-wrap gap-2">
                                    @if ($post->publicationState() === 'published')
                                        <a href="{{ $post->publicUrl() }}" class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                                            <x-menu.icon name="eye" class="h-4 w-4" />
                                            {{ __('blog.view_post') }}
                                        </a>
                                    @endif
                                    <a href="{{ route('blog.manage.edit', ['locale' => app()->getLocale(), 'post' => $post]) }}" class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                                        <x-menu.icon name="edit" class="h-4 w-4" />
                                        {{ __('blog.edit_post') }}
                                    </a>
                                    <button
                                        type="button"
                                        class="inline-flex items-center justify-center gap-2 rounded-xl border border-error-200 px-4 py-2 text-sm font-medium text-error-600 transition hover:bg-error-50 dark:border-error-500/30 dark:text-error-300 dark:hover:bg-error-500/10"
                                        @click="openDeleteModal(@js(route('blog.manage.destroy', ['locale' => app()->getLocale(), 'post' => $post])), @js($post->title))"
                                    >
                                        <x-menu.icon name="trash" class="h-4 w-4" />
                                        {{ __('blog.delete') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>

                @if ($posts->hasPages())
                    <div class="border-t border-gray-100 px-5 py-4 dark:border-gray-800">
                        {{ $posts->links() }}
                    </div>
                @endif
            @else
                <div class="px-6 py-16 text-center">
                    <h2 class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('blog.empty_manage_posts') }}</h2>
                </div>
            @endif
        </section>

        <x-ui.confirm-modal
            open="deleteModalOpen"
            cancel="closeDeleteModal()"
            :title="__('blog.delete_post_title')"
            :description="__('blog.delete_post_description')"
            icon="trash-can"
            tone="danger"
            title-id="blog-post-delete-modal-title"
        >
            <p class="text-sm leading-6 text-gray-500 dark:text-gray-400" x-text="deleteTitle"></p>

            <x-slot:actions>
                <button
                    type="button"
                    data-modal-cancel
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
                    @click="closeDeleteModal()"
                >
                    <x-menu.icon name="chevron-left" class="h-4 w-4" />
                    {{ __('profile.cancel') }}
                </button>
                <form method="POST" x-bind:action="deleteAction" class="w-full">
                    @csrf
                    @method('DELETE')
                    <button
                        type="submit"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600"
                    >
                        <x-menu.icon name="trash-can" class="h-4 w-4" />
                        {{ __('blog.delete') }}
                    </button>
                </form>
            </x-slot:actions>
        </x-ui.confirm-modal>
    </div>
@endsection
