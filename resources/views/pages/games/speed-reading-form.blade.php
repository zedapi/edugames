@extends('layouts.app')

@push('head')
    @vite('resources/js/speed-reading-form.js')
@endpush

@section('content')
    @php
        $fieldClass = 'w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90';
        $labelClass = 'mb-1 inline-flex items-center gap-1.5 text-xs font-semibold text-gray-600 dark:text-gray-300';
        $hintClass = 'mt-1 text-xs text-gray-500 dark:text-gray-400';
        $buttonClass = 'inline-flex h-10 items-center justify-center gap-2 rounded-lg border border-gray-200 px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/5';
        $brandButtonClass = 'inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600';
    @endphp

    @include('partials.form-feedback')

    <div
        class="dashboard-page"
        x-data="speedReadingForm({
            generateUrl: @js($generateUrl),
            attemptStatusUrlTemplate: @js($attemptStatusUrlTemplate),
            messages: {
                waiting: @js(__('speed_reading.generate.waiting')),
                done: @js(__('speed_reading.generate.done')),
                failed: @js(__('speed_reading.errors.save_failed')),
            },
        })"
    >
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="book-open" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ $title }}</h1>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid gap-6 lg:grid-cols-[2fr_1fr]">
                <form method="POST" action="{{ $action }}" enctype="multipart/form-data" class="flex flex-col gap-4">
                    @csrf
                    @if ($passage)
                        @method('PUT')
                    @endif

                    <div>
                        <label class="{{ $labelClass }}" for="passage-title">{{ __('speed_reading.fields.title') }}</label>
                        <input id="passage-title" name="title" type="text" class="{{ $fieldClass }}" maxlength="120" required
                               value="{{ old('title', $passage?->title) }}" x-ref="title">
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="{{ $labelClass }}" for="passage-language">{{ __('speed_reading.fields.language') }}</label>
                            <select id="passage-language" name="language" class="{{ $fieldClass }}" required x-ref="language">
                                @foreach (\App\Support\ContentLanguages::all() as $entry)
                                    <option value="{{ $entry['code'] }}" @selected(old('language', $passage?->language ?? app()->getLocale()) === $entry['code'])>
                                        {{ $entry['native'] }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label class="{{ $labelClass }}" for="passage-grade">{{ __('speed_reading.fields.grade') }}</label>
                            <input id="passage-grade" name="grade_label" type="text" class="{{ $fieldClass }}" maxlength="32"
                                   value="{{ old('grade_label', $passage?->grade_label) }}" x-ref="grade">
                            <p class="{{ $hintClass }}">{{ __('speed_reading.hints.grade') }}</p>
                        </div>
                    </div>

                    <div>
                        <label class="{{ $labelClass }}" for="passage-body">{{ __('speed_reading.fields.body') }}</label>
                        <textarea id="passage-body" name="body" rows="14" class="{{ $fieldClass }}" required x-ref="body">{{ old('body', $passage?->body) }}</textarea>
                        <p class="{{ $hintClass }}">{{ __('speed_reading.hints.body') }}</p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="{{ $labelClass }}" for="passage-visibility">{{ __('speed_reading.fields.visibility') }}</label>
                            <select id="passage-visibility" name="visibility" class="{{ $fieldClass }}" required>
                                <option value="private" @selected(old('visibility', $passage?->visibility ?? 'private') === 'private')>
                                    {{ __('speed_reading.visibility.private') }}
                                </option>
                                <option value="public" @selected(old('visibility', $passage?->visibility) === 'public')>
                                    {{ __('speed_reading.visibility.public') }}
                                </option>
                            </select>
                            <p class="{{ $hintClass }}">{{ __('speed_reading.hints.visibility') }}</p>
                        </div>

                        <div>
                            <label class="{{ $labelClass }}" for="passage-cover">{{ __('speed_reading.fields.cover_image') }}</label>
                            <input id="passage-cover" name="cover_image" type="file" class="{{ $fieldClass }}"
                                   accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}">
                            <p class="{{ $hintClass }}">{{ __('speed_reading.hints.cover_image') }}</p>

                            @if ($passage?->cover_media_id)
                                <label class="mt-2 inline-flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300">
                                    <input type="checkbox" name="remove_cover_image" value="1">
                                    {{ __('speed_reading.fields.remove_cover_image') }}
                                </label>
                            @endif
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-3">
                        <button type="submit" class="{{ $brandButtonClass }}">
                            <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.actions.save') }}
                        </button>
                        <a href="{{ route('games.speed-reading.hub', ['locale' => $locale]) }}" class="{{ $buttonClass }}">
                            <x-menu.icon name="arrow-left" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.actions.cancel') }}
                        </a>

                        @if ($passage)
                            <button type="button" class="{{ $buttonClass }} ms-auto text-error-600" x-on:click="deleteOpen = true">
                                <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                                {{ __('speed_reading.actions.delete') }}
                            </button>
                        @endif
                    </div>
                </form>

                @if ($passage)
                    <form method="POST" x-ref="deleteForm" class="hidden"
                          action="{{ route('games.speed-reading.destroy', ['locale' => $locale, 'passage' => $passage->public_id]) }}">
                        @csrf
                        @method('DELETE')
                    </form>

                    <x-ui.confirm-modal
                        open="deleteOpen"
                        cancel="deleteOpen = false"
                        :title="__('speed_reading.delete_confirm_title')"
                        :description="__('speed_reading.delete_confirm_body')"
                        title-id="speed-reading-delete-modal-title"
                    >
                        <x-slot:actions>
                            <button type="button" class="{{ $buttonClass }}" data-modal-cancel x-on:click="deleteOpen = false">
                                {{ __('speed_reading.actions.cancel') }}
                            </button>
                            <button type="button" class="{{ $brandButtonClass }}" x-on:click="$refs.deleteForm.submit()">
                                {{ __('speed_reading.actions.delete') }}
                            </button>
                        </x-slot:actions>
                    </x-ui.confirm-modal>
                @endif

                <aside class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                    <h2 class="text-sm font-semibold text-gray-800 dark:text-white/90">{{ __('speed_reading.generate.title') }}</h2>

                    <div>
                        <label class="{{ $labelClass }}" for="generate-topic">{{ __('speed_reading.fields.topic') }}</label>
                        <input id="generate-topic" type="text" class="{{ $fieldClass }}" maxlength="200" x-model="topic">
                    </div>

                    <div>
                        <label class="{{ $labelClass }}" for="generate-words">{{ __('speed_reading.fields.word_count') }}</label>
                        <input id="generate-words" type="number" min="30" max="300" step="10" class="{{ $fieldClass }}" x-model.number="wordCount">
                    </div>

                    <button type="button" class="{{ $brandButtonClass }}" x-bind:disabled="busy" x-on:click="generate()">
                        <x-menu.icon name="sparkles" class="h-4 w-4" aria-hidden="true" />
                        {{ __('speed_reading.actions.generate') }}
                    </button>

                    <p class="text-xs text-gray-500 dark:text-gray-400" x-cloak x-show="message !== ''" x-text="message"></p>
                </aside>
            </div>
        </section>
    </div>
@endsection
