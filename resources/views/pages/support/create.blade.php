@extends('layouts.app')

@section('content')
    @php
        use App\Models\SupportTicket;

        $attachmentAccept = implode(',', (array) config('support.attachments.accept', []));
    @endphp

    @include('partials.form-feedback')

    <div class="dashboard-page">
        <section class="dashboard-surface">
            <div class="dashboard-surface-header block">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="support" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('support.new_ticket') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('support.new_ticket_description') }}</p>
                </div>
            </div>

            <form
                method="post"
                action="{{ \App\Support\Localization::path('/support/new') }}"
                enctype="multipart/form-data"
                class="dashboard-surface-body space-y-5"
                x-data="supportAttachmentUpload({{ \Illuminate\Support\Js::from([
                    'upload' => $uploadPolicy,
                    'labels' => [
                        'selectedFiles' => __('support.selected_files'),
                        'uploadError' => __('support.upload_error'),
                        'fileTooLarge' => __('support.file_too_large', ['name' => ':name', 'size' => ':size']),
                        'filesTooLargeTotal' => __('support.files_too_large_total', ['size' => ':size']),
                        'fileCountExceeded' => __('support.file_count_exceeded', ['count' => ':count']),
                        'imageProcessingError' => __('support.image_processing_error'),
                        'removeAttachment' => __('support.remove_attachment'),
                    ],
                ]) }})"
                x-on:paste="handlePaste($event)"
            >
                @csrf

                <div class="grid gap-5 md:grid-cols-2">
                    <label class="block">
                        <span class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('support.fields.category') }}<span class="text-error-500">*</span></span>
                        <select
                            name="category"
                            required
                            class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-800 shadow-theme-xs outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
                        >
                            @foreach (SupportTicket::categories() as $category)
                                <option value="{{ $category }}" @selected(old('category') === $category)>{{ __('support.categories.'.$category) }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label class="block">
                        <span class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('support.fields.subject') }}<span class="text-error-500">*</span></span>
                        <input
                            type="text"
                            name="subject"
                            value="{{ old('subject') }}"
                            required
                            maxlength="200"
                            class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-800 shadow-theme-xs outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
                        />
                    </label>
                </div>

                <label class="block">
                    <span class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('support.fields.message') }}<span class="text-error-500">*</span></span>
                    <textarea
                        name="message"
                        rows="8"
                        required
                        maxlength="{{ (int) config('support.messages.max_length', 8000) }}"
                        class="w-full rounded-xl border border-gray-300 bg-white px-3 py-3 text-sm text-gray-800 shadow-theme-xs outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
                    >{{ old('message') }}</textarea>
                </label>

                <label
                    class="block rounded-2xl transition"
                    :class="{ 'ring-2 ring-brand-300 ring-offset-2 ring-offset-white dark:ring-offset-gray-900': dragOver }"
                    x-on:dragenter.prevent="handleDragOver($event)"
                    x-on:dragover.prevent="handleDragOver($event)"
                    x-on:dragleave="handleDragLeave($event)"
                    x-on:drop.prevent="handleDrop($event)"
                >
                    <span class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('support.fields.attachments') }}</span>
                    <input
                        x-ref="fileInput"
                        x-on:change="onFilesChanged($event)"
                        type="file"
                        name="attachments[]"
                        multiple
                        accept="{{ $attachmentAccept }}"
                        class="block w-full rounded-xl border border-gray-300 bg-white px-3 py-2.5 text-sm text-gray-700 shadow-theme-xs file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-brand-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:file:bg-brand-500/10 dark:file:text-brand-300"
                    />
                    <template x-if="error">
                        <span class="mt-2 block text-xs text-error-600 dark:text-error-300" x-text="error"></span>
                    </template>
                    <span class="mt-2 block text-xs text-gray-500 dark:text-gray-400">{{ __('support.attachment_hint', ['size' => $uploadPolicy['maxFileSizeLabel']]) }}</span>
                    <div x-show="selectedFiles.length" x-cloak class="mt-3 space-y-2">
                        <div class="text-xs font-medium text-gray-500 dark:text-gray-400" x-text="selectedFilesLabel()"></div>
                        <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                            <template x-for="file in selectedFiles" :key="file.id">
                                <div class="inline-flex max-w-full items-center gap-2 rounded-full border border-gray-200 bg-gray-50 px-3 py-1.5 text-xs text-gray-600 dark:border-gray-700 dark:bg-white/5 dark:text-gray-300">
                                    <template x-if="file.previewUrl">
                                        <img :src="file.previewUrl" :alt="file.name" class="h-6 w-6 rounded-md object-cover" />
                                    </template>
                                    <span class="min-w-0 break-all sm:max-w-56" x-text="file.name"></span>
                                    <span class="shrink-0 text-gray-400" x-text="fileSize(file.size)"></span>
                                    <button type="button" x-on:click="removeSelectedFile(file.id)" class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-gray-400 transition hover:bg-gray-200 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-100" :aria-label="labels.removeAttachment" :title="labels.removeAttachment">
                                        <x-menu.icon name="x" class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                            </template>
                        </div>
                    </div>
                </label>

                <div class="flex flex-col-reverse gap-3 border-t border-gray-100 pt-5 dark:border-gray-800 sm:flex-row sm:items-center sm:justify-end">
                    <a href="{{ \App\Support\Localization::path('/support') }}" class="inline-flex w-full items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5 sm:w-auto">
                        <x-menu.icon name="chevron-left" class="h-4 w-4" />
                        {{ __('support.back_to_support') }}
                    </a>

                    <button type="submit" x-bind:disabled="processing" class="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                        <x-menu.icon name="telegram" class="h-4 w-4" />
                        {{ __('support.submit_ticket') }}
                    </button>
                </div>
            </form>
        </section>
    </div>
@endsection
