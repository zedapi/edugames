@extends('layouts.app')

@section('content')
    @include('partials.form-feedback')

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
        {{-- Header --}}
        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold text-gray-800 dark:text-white/90">{{ __('videos.manage_title') }}</h1>
                    <p class="mt-2 text-sm leading-7 text-gray-500 dark:text-gray-400">{{ __('videos.manage_subtitle') }}</p>
                </div>
                <a href="{{ route('videos.manage.create', ['locale' => app()->getLocale()]) }}"
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-brand-600">
                    <x-menu.icon name="plus" class="h-4 w-4" />
                    {{ __('videos.create') }}
                </a>
            </div>
        </section>

        {{-- Filters --}}
        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <form method="get" action="{{ route('videos.manage.index', ['locale' => app()->getLocale()]) }}" class="grid gap-4 md:grid-cols-3">
                <div>
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('videos.locale') }}</label>
                    <select name="locale" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        <option value="">{{ __('videos.all_locales') }}</option>
                        @foreach (\App\Support\Localization::enabled() as $locale => $meta)
                            <option value="{{ $locale }}" @selected($filters['locale'] === $locale)>{{ $meta['native'] }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('videos.status') }}</label>
                    <select name="status" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        <option value="">{{ __('videos.all_statuses') }}</option>
                        <option value="published" @selected($filters['status'] === 'published')>{{ __('videos.published') }}</option>
                        <option value="draft" @selected($filters['status'] === 'draft')>{{ __('videos.draft') }}</option>
                    </select>
                </div>

                <div class="flex items-end gap-3">
                    <button type="submit" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600">
                        <x-menu.icon name="filter" class="h-4 w-4" />
                        {{ __('videos.filter') }}
                    </button>
                    <a href="{{ route('videos.manage.index', ['locale' => app()->getLocale()]) }}" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                        <x-menu.icon name="refresh" class="h-4 w-4" />
                        {{ __('videos.reset') }}
                    </a>
                </div>
            </form>
        </section>

        {{-- List --}}
        <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            @if ($lessons->count() > 0)
                <div class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach ($lessons as $lesson)
                        <div class="flex flex-col gap-4 p-5 lg:flex-row lg:items-center lg:justify-between">
                            {{-- Thumbnail --}}
                            <div class="flex items-start gap-4">
                                <a href="{{ $lesson->publicUrl() }}" target="_blank" class="flex-shrink-0">
                                    <img
                                        src="{{ $lesson->thumbnailUrl() }}"
                                        alt="{{ $lesson->title }}"
                                        class="h-16 w-28 rounded-lg object-cover"
                                        loading="lazy"
                                    />
                                </a>
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                        <span class="rounded-full bg-gray-100 px-3 py-1 dark:bg-white/5">{{ strtoupper($lesson->locale) }}</span>
                                        @if ($lesson->is_published)
                                            <span class="rounded-full bg-success-50 px-3 py-1 text-success-700 dark:bg-success-500/10 dark:text-success-300">{{ __('videos.published') }}</span>
                                        @else
                                            <span class="rounded-full bg-gray-100 px-3 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-400">{{ __('videos.draft') }}</span>
                                        @endif
                                        <span>{{ __('videos.sort') }}: {{ $lesson->sort_order }}</span>
                                    </div>
                                    <h2 class="mt-1.5 text-base font-semibold text-gray-800 dark:text-white/90">{{ $lesson->title }}</h2>
                                    @if ($lesson->description)
                                        <p class="mt-1 line-clamp-2 text-sm text-gray-500 dark:text-gray-400">{{ $lesson->description }}</p>
                                    @endif
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        YouTube ID: <span class="font-mono">{{ $lesson->youtube_id }}</span>
                                    </p>
                                </div>
                            </div>

                            {{-- Actions --}}
                            <div class="flex flex-wrap gap-2 lg:flex-shrink-0">
                                <a href="{{ $lesson->publicUrl() }}" target="_blank"
                                    class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                                    <x-menu.icon name="eye" class="h-4 w-4" />
                                    {{ __('videos.view') }}
                                </a>
                                <a href="{{ route('videos.manage.edit', ['locale' => app()->getLocale(), 'lesson' => $lesson]) }}"
                                    class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                                    <x-menu.icon name="edit" class="h-4 w-4" />
                                    {{ __('videos.edit') }}
                                </a>
                                <button
                                    type="button"
                                    class="inline-flex items-center justify-center gap-2 rounded-xl border border-error-200 px-4 py-2 text-sm font-medium text-error-600 transition hover:bg-error-50 dark:border-error-500/30 dark:text-error-300 dark:hover:bg-error-500/10"
                                    @click="openDeleteModal(@js(route('videos.manage.destroy', ['locale' => app()->getLocale(), 'lesson' => $lesson])), @js($lesson->title))"
                                >
                                    <x-menu.icon name="trash" class="h-4 w-4" />
                                    {{ __('videos.delete') }}
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>

                @if ($lessons->hasPages())
                    <div class="border-t border-gray-100 px-5 py-4 dark:border-gray-800">
                        {{ $lessons->links() }}
                    </div>
                @endif
            @else
                <div class="px-6 py-16 text-center">
                    <h2 class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('videos.empty_manage') }}</h2>
                    <a href="{{ route('videos.manage.create', ['locale' => app()->getLocale()]) }}"
                        class="mt-4 inline-flex items-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white hover:bg-brand-600">
                        {{ __('videos.create') }}
                    </a>
                </div>
            @endif
        </section>

        <x-ui.confirm-modal
            open="deleteModalOpen"
            cancel="closeDeleteModal()"
            :title="__('videos.confirm_delete')"
            icon="trash-can"
            tone="danger"
            title-id="video-delete-modal-title"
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
                        {{ __('videos.delete') }}
                    </button>
                </form>
            </x-slot:actions>
        </x-ui.confirm-modal>
    </div>
@endsection
