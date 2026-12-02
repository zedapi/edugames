@extends('layouts.app')

@push('head')
    @vite('resources/js/pages/video-form.js')
@endpush

@section('content')
    @include('partials.form-feedback')

    @if ($errors->any())
        <div class="mb-6 rounded-2xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200">
            <ul class="list-inside list-disc space-y-1">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form
        method="post"
        action="{{ $formAction }}"
        data-video-form
        x-data="videoForm(@js([
            'embedOrigin' => \App\Support\Localization::configuredOrigin(),
            'locale' => app()->getLocale(),
            'published' => (bool) old('is_published', $lesson->is_published),
        ]))"
        @submit.prevent="submitForm"
    >
        @csrf
        @if ($formMethod === 'PUT')
            @method('PUT')
        @endif

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            {{-- Main column --}}
            <div class="space-y-6 lg:col-span-2">
                {{-- Basic info --}}
                <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                    <h2 class="mb-4 text-base font-semibold text-gray-800 dark:text-white/90">{{ __('videos.section_main') }}</h2>

                    <div class="space-y-4">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">
                                {{ __('videos.field_title') }}<span class="text-error-500">*</span>
                            </label>
                            <input type="text" name="title" id="title"
                                value="{{ old('title', $lesson->title) }}"
                                required maxlength="255"
                                @input="syncSlug"
                                class="h-11 w-full rounded-xl border border-gray-300 bg-transparent px-4 text-sm text-gray-800 placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" />
                        </div>

                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">
                                {{ __('videos.field_slug') }}<span class="text-error-500">*</span>
                            </label>
                            <input type="text" name="slug" id="slug"
                                x-ref="slug"
                                value="{{ old('slug', $lesson->slug) }}"
                                required maxlength="255"
                                class="h-11 w-full rounded-xl border border-gray-300 bg-transparent px-4 font-mono text-sm text-gray-800 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" />
                        </div>

                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">
                                {{ __('videos.field_description') }}
                            </label>
                            <textarea name="description" rows="5" maxlength="5000"
                                class="w-full rounded-xl border border-gray-300 bg-transparent px-4 py-3 text-sm text-gray-800 placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90">{{ old('description', $lesson->description) }}</textarea>
                        </div>
                    </div>
                </section>

                {{-- YouTube --}}
                <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                    <h2 class="mb-4 text-base font-semibold text-gray-800 dark:text-white/90">{{ __('videos.section_youtube') }}</h2>

                    <div class="space-y-4">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">
                                {{ __('videos.field_youtube_url') }}<span class="text-error-500">*</span>
                            </label>
                            <input type="url" name="youtube_url" id="youtube_url"
                                value="{{ old('youtube_url', $lesson->youtube_url) }}"
                                required maxlength="500"
                                @change="previewVideo"
                                placeholder="https://www.youtube.com/watch?v=..."
                                class="h-11 w-full rounded-xl border border-gray-300 bg-transparent px-4 text-sm text-gray-800 placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" />
                            <p class="mt-1 text-xs text-gray-400">{{ __('videos.youtube_hint') }}</p>
                        </div>

                        {{-- Preview --}}
                        <div x-show="embedUrl" class="relative w-full overflow-hidden rounded-xl" style="padding-bottom: 56.25%; display:none;">
                            <iframe
                                :src="embedUrl"
                                class="absolute inset-0 h-full w-full"
                                frameborder="0"
                                allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                                allowfullscreen
                                referrerpolicy="strict-origin-when-cross-origin"
                            ></iframe>
                        </div>

                        @if ($lesson->youtube_id)
                            <div class="relative w-full overflow-hidden rounded-xl" style="padding-bottom: 56.25%;" x-show="!embedUrl">
                                <iframe
                                    src="{{ $lesson->embedUrl() }}"
                                    class="absolute inset-0 h-full w-full"
                                    frameborder="0"
                                    allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                                    allowfullscreen
                                    referrerpolicy="strict-origin-when-cross-origin"
                                ></iframe>
                            </div>
                        @endif
                    </div>
                </section>
            </div>

            {{-- Sidebar --}}
            <div class="space-y-6">
                {{-- Publish --}}
                <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                    <h2 class="mb-4 text-base font-semibold text-gray-800 dark:text-white/90">{{ __('videos.section_publish') }}</h2>

                    <div class="space-y-4">
                        <div class="flex items-center justify-between">
                            <label for="is_published" class="text-sm font-medium text-gray-700 dark:text-gray-300">
                                {{ __('videos.field_is_published') }}
                            </label>
                            <div>
                                {{-- Static value too: if Alpine never boots, an empty submit would
                                     silently unpublish a live lesson. --}}
                                <input type="hidden" name="is_published" value="{{ old('is_published', $lesson->is_published) ? '1' : '0' }}" :value="published ? '1' : '0'" />
                                <button
                                    type="button"
                                    @click="togglePublished()"
                                    :class="published ? 'bg-brand-500' : 'bg-gray-200 dark:bg-gray-700'"
                                    class="relative inline-flex h-6 w-11 flex-shrink-0 cursor-pointer items-center rounded-full transition-colors">
                                    <span
                                        :class="published ? 'translate-x-6' : 'translate-x-1'"
                                        class="inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform"></span>
                                </button>
                            </div>
                        </div>

                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">
                                {{ __('videos.field_published_at') }}
                            </label>
                            <input type="datetime-local" name="published_at"
                                value="{{ old('published_at', $lesson->published_at?->format('Y-m-d\TH:i')) }}"
                                class="h-11 w-full rounded-xl border border-gray-300 bg-transparent px-4 text-sm text-gray-800 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" />
                        </div>
                    </div>
                </section>

                {{-- Settings --}}
                <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                    <h2 class="mb-4 text-base font-semibold text-gray-800 dark:text-white/90">{{ __('videos.section_settings') }}</h2>

                    <div class="space-y-4">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('videos.locale') }}<span class="text-error-500">*</span></label>
                            <select name="locale"
                                class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                                @foreach (\App\Support\Localization::enabled() as $locale => $meta)
                                    <option value="{{ $locale }}" @selected(old('locale', $lesson->locale) === $locale)>
                                        {{ $meta['native'] }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('videos.field_sort_order') }}</label>
                            <input type="number" name="sort_order" min="0" max="9999"
                                value="{{ old('sort_order', $lesson->sort_order ?? 0) }}"
                                class="h-11 w-full rounded-xl border border-gray-300 bg-transparent px-4 text-sm text-gray-800 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-hidden dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" />
                        </div>
                    </div>
                </section>

                {{-- Actions --}}
                <div class="flex flex-col gap-3">
                    <button type="submit"
                        class="inline-flex w-full items-center justify-center rounded-xl bg-brand-500 px-4 py-3 text-sm font-medium text-white transition hover:bg-brand-600">
                        {{ $formMethod === 'POST' ? __('videos.create') : __('videos.save') }}
                    </button>
                    <a href="{{ route('videos.manage.index', ['locale' => app()->getLocale()]) }}"
                        class="inline-flex w-full items-center justify-center rounded-xl border border-gray-200 px-4 py-3 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                        {{ __('videos.cancel') }}
                    </a>
                </div>
            </div>
        </div>
    </form>
@endsection
