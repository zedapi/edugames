@extends('layouts.app')

@push('head')
    @include('partials.mathjax-head')
    @include('partials.formula-editor-boot')
    @vite('resources/js/games-formula.js')
@endpush

@section('content')
    @php
        use App\Services\Games\GameContentService;
        use App\Support\Localization;

        $currentLocale = Localization::normalize(old('language', app()->getLocale())) ?? app()->getLocale();
        // Cover media is a uuid string; the legacy int key is only a deprecated replay fallback.
        $oldCoverMediaId = trim((string) old('cover_media_uuid', old('cover_media_id', '')));
        $selectedGradeIds = collect(old('grade_ids', old('grade_id') ? [old('grade_id')] : []))
            ->map(fn ($value): string => trim((string) $value))
            ->filter()
            ->unique()
            ->values()
            ->all();
    @endphp

    @include('partials.form-feedback', ['builderErrorSummary' => true])

    <div
        x-data="gameContentBuilder({
            min: @js($limits['min']),
            max: @js($limits['max']),
            draftKey: @js($draftKey),
            imageUploadUrl: @js($imageUploadUrl),
            coverUploadUrl: @js($coverUploadUrl),
            tempMediaDeleteUrlTemplate: @js(route('games.temp-media.destroy', ['locale' => app()->getLocale(), 'mediaAsset' => '__MEDIA__'], false)),
            mediaStateUrlTemplate: @js(route('games.temp-media.state', ['locale' => app()->getLocale(), 'mediaAsset' => '__MEDIA__'], false)),
            draftSyncUrl: @js(app(\App\Services\Games\GameBuilderDraftService::class)->syncUrl(app()->getLocale())),
            draftLoadUrl: @js(route('games.drafts.show', ['locale' => app()->getLocale()])),
            draftClearUrl: @js(route('games.drafts.destroy', ['locale' => app()->getLocale()])),
            draftServerDebounceMs: @js((int) config('games.drafts.server_debounce_ms', 7000)),
            contentSetUuid: null,
            subjects: @js($subjectOptions),
            imageMaxKb: @js((int) config('games.questions.image_max_kb', \App\Support\UploadPolicy::DEFAULT_IMAGE_MAX_KB)),
            coverMaxKb: @js((int) config('games.cover.max_kb', \App\Support\UploadPolicy::DEFAULT_IMAGE_MAX_KB)),
            restoreDraft: @js(!session()->hasOldInput()),
            allowDraftRestoreOnSeed: false,
            initial: {
                game_key: @js(old('game_key', $gameKey)),
                title: @js(old('title', '')),
                description: @js(old('description', '')),
                coverPreviewUrl: @js($oldCoverMediaId !== '' ? route('games.cover-temp-image', ['locale' => app()->getLocale(), 'mediaAsset' => $oldCoverMediaId], false) : ''),
                coverMediaId: @js($oldCoverMediaId),
                existingCoverMediaId: '',
                existingCoverPreviewUrl: '',
                coverIsTemporary: @js($oldCoverMediaId !== ''),
                hasExistingCover: false,
                removeCover: @js((bool) old('remove_cover_image')),
                language: @js($currentLocale),
                grade_id: @js(old('grade_id', '')),
                grade_ids: @js($selectedGradeIds),
                grade_other: @js(old('grade_other', '')),
                subject_id: @js(old('subject_id', '')),
                visibility: @js(old('visibility', GameContentService::VISIBILITY_PRIVATE)),
                questions: @js($initialQuestions),
            },
            serverErrors: @js($errors->getMessages()),
@if ($imageReuseEnabled ?? false)
            imageReuse: {
                enabled: true,
                applied: @js(__('games.builder.reuse_image_applied', ['count' => ':count'])),
                hasImage: @js(__('games.builder.reuse_image_has_image')),
                noImage: @js(__('games.builder.reuse_image_no_image')),
            },
@endif
            labels: {
                draftSaved: '',
                draftRestored: '',
                draftSuperseded: @js(__('games.draft_superseded')),
                count: @js(__('games.builder.count')),
                countPlural: @js(__('games.builder.count_plural')),
                maxReached: @js(__('games.builder.max_reached')),
                limitReached: @js(__('games.errors.question_limit_reached', ['max' => $limits['max']])),
                optionPlaceholder: @js(__('games.builder.option_placeholder')),
                optionOptionalPlaceholder: @js(__('games.builder.option_optional_placeholder')),
                legacyTestTitle: @js(__('games.builder.legacy_test_title')),
                testQuestion: @js(__('games.builder.test_question')),
                yesNoQuestion: @js(__('games.builder.yes_no_question')),
                imageSelected: @js(__('games.builder.image_selected')),
                imageUploading: @js(__('games.builder.image_uploading')),
                imageUploadFailed: @js(__('uploads.image_upload_failed')),
                imageProcessing: @js(__('uploads.image_processing')),
                imageTooLarge: @js(__('uploads.image_too_large', ['max' => ':max'])),
                imageInvalidType: @js(__('uploads.image_invalid_type')),
                coverSelected: @js(__('games.cover_selected')),
                titleRequired: @js(__('games.validation.title_required')),
                titleMin: @js(__('games.validation.title_min')),
                languageRequired: @js(__('games.validation.language_required')),
                gradeRequired: @js(__('games.validation.grade_required')),
                subjectRequired: @js(__('games.validation.subject_required')),
                subjectGrade: @js(__('games.validation.subject_grade')),
                titleMax: @js(__('games.validation.title_max', ['max' => 150])),
                descriptionMax: @js(__('games.validation.description_max', ['max' => 300])),
                descriptionMin: @js(__('games.validation.description_min', ['min' => 20])),
                descriptionRequired: @js(__('games.validation.description_required')),
                promptMax: @js(__('games.validation.prompt_max', ['max' => 1000])),
                optionMax: @js(__('games.validation.option_max', ['max' => 500])),
                promptRequired: @js(__('games.validation.prompt_required')),
                questionsMin: @js(__('games.validation.questions_min', ['min' => $limits['min']])),
                testOptionsRequired: @js(__('games.validation.test_options')),
                testOptionsFourRequired: @js(__('games.validation.test_options_four')),
                correctOptionRequired: @js(__('games.validation.correct_option')),
                correctBoolRequired: @js(__('games.validation.correct_bool')),
            },
        })"
        x-on:input.debounce.400ms="persistDraft()"
        x-on:change.debounce.400ms="persistDraft()"
        x-on:keydown.escape.window="closePreview()"
        class="space-y-6"
    >
        <x-games.builder-page-header
            :back-href="$gameMeta['hub_url']"
            :back-label="__('games.back_to_hub')"
            :title="__('games.create_title')"
        />

        @include('pages.games.partials.creation-gate-notice')

        @include('pages.games.partials.content-set-form', [
            'panelIntro' => __('games.create_subtitle'),
            'formAction' => route('games.store', ['locale' => app()->getLocale()]),
            'submitLabel' => __('games.create_set'),
            'secondaryLabel' => __('games.clear_short'),
            'secondaryType' => 'button',
            'secondaryClick' => 'clearDraft()',
            'secondaryIcon' => 'trash-can',
            'secondaryBackHref' => $gameMeta['hub_url'],
            'secondaryBackLabel' => __('games.back_to_hub'),
        ])

        <div
            x-data="uiModal({ close() { closePreview() } })"
            x-effect="sync(previewModal.open)"
            x-show="previewModal.open"
            x-cloak
            x-on:keydown.escape.window="requestClose()"
            x-on:keydown.tab="trapFocus($event)"
            class="fixed inset-0 z-[100120] flex items-center justify-center bg-gray-950/55 p-4 backdrop-blur-sm print:hidden sm:p-6"
        >
            <div
                x-ref="dialog"
                role="dialog"
                aria-modal="true"
                aria-labelledby="image-preview-modal-title"
                tabindex="-1"
                class="relative w-full max-w-3xl rounded-2xl border border-gray-200 bg-white p-4 shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900 sm:p-5">
                <div class="mb-3 flex items-center justify-between gap-3">
                    <div id="image-preview-modal-title" class="min-w-0 truncate text-base font-semibold text-gray-800 dark:text-white/90" x-text="previewModal.name || @js(__('games.builder.image_selected'))"></div>
                    <button type="button" class="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-gray-200 text-gray-500 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5" @click="closePreview()" aria-label="{{ __('navigation.close') }}">
                        <x-menu.icon name="x" class="h-5 w-5" />
                    </button>
                </div>
                <div class="overflow-hidden rounded-xl bg-gray-100 dark:bg-gray-800">
                    <img :src="previewModal.url" :alt="previewModal.name" class="max-h-[75vh] w-full object-contain">
                </div>
            </div>
        </div>

        @if ($imageReuseEnabled ?? false)
            @include('pages.games.partials.question-image-reuse-dialog')
        @endif
    </div>
@endsection
