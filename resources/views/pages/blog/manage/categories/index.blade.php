@extends('layouts.app')

@section('content')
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
                    <h1 class="text-2xl font-semibold text-gray-800 dark:text-white/90">{{ __('blog.manage_categories') }}</h1>
                    <p class="mt-2 text-sm leading-7 text-gray-500 dark:text-gray-400">{{ __('blog.categories_subtitle') }}</p>
                </div>

                <div class="flex flex-wrap gap-3">
                    <a href="{{ route('blog.manage.index', ['locale' => app()->getLocale()]) }}" class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                        <x-menu.icon name="article" class="h-4 w-4" />
                        {{ __('blog.manage_title') }}
                    </a>
                    <a href="{{ route('blog.manage.categories.create', ['locale' => app()->getLocale()]) }}" class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-brand-600">
                        <x-menu.icon name="plus" class="h-4 w-4" />
                        {{ __('blog.create_category') }}
                    </a>
                </div>
            </div>
        </section>

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <form method="get" action="{{ route('blog.manage.categories.index', ['locale' => app()->getLocale()]) }}" class="flex flex-wrap items-end gap-3">
                <div class="min-w-[180px]">
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.filter_locale') }}</label>
                    <select name="locale" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        <option value="">{{ __('blog.all_categories') }}</option>
                        @foreach (\App\Support\Localization::enabled() as $locale => $meta)
                            <option value="{{ $locale }}" @selected($filterLocale === $locale)>{{ $meta['native'] }}</option>
                        @endforeach
                    </select>
                </div>

                <button type="submit" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600">
                    <x-menu.icon name="filter" class="h-4 w-4" />
                    {{ __('blog.filters') }}
                </button>

                <a href="{{ route('blog.manage.categories.index', ['locale' => app()->getLocale()]) }}" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                    <x-menu.icon name="refresh" class="h-4 w-4" />
                    {{ __('blog.reset_filters') }}
                </a>
            </form>
        </section>

        <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            @if ($categories->count() > 0)
                <div class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach ($categories as $category)
                        <div class="px-5 py-5">
                            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                        <span class="rounded-full bg-gray-100 px-3 py-1 dark:bg-white/5">{{ strtoupper($category->locale) }}</span>
                                        <span class="rounded-full px-3 py-1 {{ $category->is_active ? 'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-300' : 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300' }}">
                                            {{ $category->is_active ? __('blog.is_active') : __('blog.draft') }}
                                        </span>
                                        <span class="inline-flex items-center gap-1.5">
                                            <x-menu.icon name="article" class="h-4 w-4 text-gray-400" />
                                            {{ $category->posts_count }} {{ __('blog.posts') }}
                                        </span>
                                    </div>

                                    <h2 class="mt-3 text-lg font-semibold text-gray-800 dark:text-white/90">{{ $category->title }}</h2>
                                    @if ($category->description)
                                        <p class="mt-2 text-sm leading-7 text-gray-500 dark:text-gray-400">{{ $category->description }}</p>
                                    @endif
                                </div>

                                <div class="flex flex-wrap gap-2">
                                    <a href="{{ route('blog.manage.categories.edit', ['locale' => app()->getLocale(), 'category' => $category]) }}" class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                                        <x-menu.icon name="edit" class="h-4 w-4" />
                                        {{ __('blog.edit_category') }}
                                    </a>
                                    <button
                                        type="button"
                                        class="inline-flex items-center justify-center gap-2 rounded-xl border border-error-200 px-4 py-2 text-sm font-medium text-error-600 transition hover:bg-error-50 dark:border-error-500/30 dark:text-error-300 dark:hover:bg-error-500/10"
                                        @click="openDeleteModal(@js(route('blog.manage.categories.destroy', ['locale' => app()->getLocale(), 'category' => $category])), @js($category->title))"
                                    >
                                        <x-menu.icon name="trash" class="h-4 w-4" />
                                        {{ __('blog.delete') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>

                @if ($categories->hasPages())
                    <div class="border-t border-gray-100 px-5 py-4 dark:border-gray-800">
                        {{ $categories->links() }}
                    </div>
                @endif
            @else
                <div class="px-6 py-16 text-center">
                    <h2 class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('blog.empty_manage_categories') }}</h2>
                </div>
            @endif
        </section>

        <x-ui.confirm-modal
            open="deleteModalOpen"
            cancel="closeDeleteModal()"
            :title="__('blog.delete_category_title')"
            :description="__('blog.delete_category_description')"
            icon="trash-can"
            tone="danger"
            title-id="blog-category-delete-modal-title"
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
