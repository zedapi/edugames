@extends('layouts.app')

@php
    use App\Services\Games\GameContentService;
    use App\Support\Localization;
    use Illuminate\Support\Js;

    $scalarText = fn ($value): string => is_scalar($value) ? trim((string) $value) : '';
    $scalarString = fn ($value): string => is_scalar($value) ? (string) $value : '';
    $currentLocale = Localization::normalize($scalarString(old('language', $set->language))) ?? $set->language;
    $selectedGradeIds = collect(old('grade_ids', data_get($set->config, 'grade_ids', $set->grade_id ? [$set->grade_id] : [])))
        ->map($scalarText)
        ->filter()
        ->unique()
        ->values()
        ->all();
    $subjectSeed = $set->subject_id ? (string) $set->subject_id : (data_get($set->config, 'subject_fallback') === 'other' ? 'other' : '');
    $pointStep = max(1, (int) old('point_step', data_get($set->config, 'point_step', $jeopardyConfig['pointStep'])));
    // Cover media is a uuid string; the legacy int key is only a deprecated replay fallback.
    $oldCoverMediaId = $scalarText(old('cover_media_uuid', old('cover_media_id', '')));
    $existingCoverMediaId = $scalarString(old('existing_cover_media_uuid', $set->coverMedia?->uuid ?? ''));
    $oldCoverPreviewUrl = $scalarString(old('cover_preview_url', $set->cover_url ?? ''));
    // The saved cover, resolved from the set: a replay carries the temporary upload's url in
    // `coverPreviewUrl`, and a refusal that fell back to it would restore a purged row.
    $savedCoverPreviewUrl = $scalarString($set->cover_url ?? '');
    $savedCoverName = $scalarString($set->coverMedia?->original_name ?? '');
    $questionsSeed = collect($initialQuestions ?: $existingQuestions)->values();
    $storedRows = (int) data_get($set->config, 'board_rows', 0);
    $derivedRows = (int) $questionsSeed
        ->map(fn (array $question): int => max(0, (int) ceil(((int) ($question['points'] ?? 0)) / max(1, $pointStep))))
        ->max();
    $rowsSeed = $storedRows > 0 ? $storedRows : ($derivedRows > 0 ? $derivedRows : $jeopardyConfig['defaultRows']);
    $rowsValue = max($jeopardyConfig['minRows'], min($jeopardyConfig['maxRows'], (int) old('board_rows', $rowsSeed)));
    $oldCategories = old('categories');
    $initialCategories = is_array($oldCategories)
        ? collect($oldCategories)->map($scalarText)->filter()->values()->all()
        : collect(data_get($set->config, 'categories', $questionsSeed->pluck('category')->all()))->map($scalarText)->filter()->unique()->values()->all();

    if ($initialCategories === []) {
        $initialCategories = collect(range(1, $jeopardyConfig['minCategories']))
            ->map(fn (int $index): string => __('jeopardy.builder.labels.category_default').' '.$index)
            ->all();
    }

    $postedQuestionSlots = collect((array) old('questions', []))
        ->values()
        ->map(fn ($question): array => [
            'category' => $scalarText(data_get($question, 'category', '')),
            'points' => (int) data_get($question, 'points', 0),
        ])
        ->all();
    $errorOrder = \App\Support\BuilderErrorOrder::jeopardy(
        $initialCategories,
        max(count($initialCategories), min((int) $jeopardyConfig['minCategories'], (int) $jeopardyConfig['maxCategories'])),
        $postedQuestionSlots,
        $rowsValue,
        $pointStep,
    );

    $builderLabels = array_merge(trans('jeopardy.builder.labels'), [
        'image_only' => __('uploads.image_invalid_type'),
        'image_size_limit' => __('uploads.image_too_large', ['max' => ':max']),
        'upload_failed' => __('uploads.image_upload_failed'),
        'image_processing' => __('uploads.image_processing'),
        'draft_superseded' => __('games.draft_superseded'),
        'plan_limit_reached' => __('games.errors.question_limit_reached', ['max' => $jeopardyConfig['maxCells']]),
        'title_required' => __('games.validation.title_required'),
        'title_min' => __('games.validation.title_min'),
        'title_max' => __('games.validation.title_max', ['max' => 150]),
        'description_max' => __('games.validation.description_max', ['max' => 300]),
        'description_min' => __('games.validation.description_min', ['min' => 20]),
        'description_required' => __('games.validation.description_required'),
        'grade_required' => __('games.validation.grade_required'),
        'language_required' => __('games.validation.language_required'),
        'subject_required' => __('games.validation.subject_required'),
        'subject_grade' => __('games.validation.subject_grade'),
        'category_max' => __('jeopardy.validation.category_max', ['max' => 120]),
        'complete_board' => __('jeopardy.validation.complete_board'),
        'prompt_max' => __('jeopardy.validation.prompt_max', ['max' => 2000]),
        'caption_max' => __('jeopardy.validation.caption_max', ['max' => 255]),
        'answer_max' => __('jeopardy.validation.answer_max', ['max' => 2000]),
        'no_changes' => __('games.builder.no_changes'),
    ]);
    $builderBoot = [
        'gameKey' => $gameKey,
        'isEdit' => true,
        'categories' => $initialCategories,
        'questions' => $questionsSeed->all(),
        'minCategories' => $jeopardyConfig['minCategories'],
        'maxCategories' => $jeopardyConfig['maxCategories'],
        'minRows' => $jeopardyConfig['minRows'],
        'rows' => $rowsValue,
        'maxRows' => $jeopardyConfig['maxRows'],
        'maxCells' => $jeopardyConfig['maxCells'],
        'pointStep' => $pointStep,
        'csrfToken' => csrf_token(),
        'draftKey' => $draftKey,
        'draftSyncUrl' => app(\App\Services\Games\GameBuilderDraftService::class)->syncUrl(app()->getLocale()),
        'draftLoadUrl' => route('games.drafts.show', ['locale' => app()->getLocale()]),
        'draftClearUrl' => route('games.drafts.destroy', ['locale' => app()->getLocale()]),
        'draftServerDebounceMs' => (int) config('games.drafts.server_debounce_ms', 7000),
        'contentSetUuid' => $set->uuid,
        'restoreDraft' => ! session()->hasOldInput(),
        'allowDraftRestoreOnSeed' => true,
        'selectedGradeIds' => $selectedGradeIds,
        'selectedSubjectId' => $scalarString(old('subject_id', $subjectSeed)),
        'subjects' => $subjectOptions,
        'imageMaxKb' => (int) config('games.questions.image_max_kb', \App\Support\UploadPolicy::DEFAULT_IMAGE_MAX_KB),
        'coverMaxKb' => (int) config('games.cover.max_kb', \App\Support\UploadPolicy::DEFAULT_IMAGE_MAX_KB),
        'coverPreviewUrl' => $oldCoverMediaId !== '' ? route('games.cover-temp-image', ['locale' => app()->getLocale(), 'mediaAsset' => $oldCoverMediaId], false) : $oldCoverPreviewUrl,
        'coverMediaId' => $oldCoverMediaId,
        'coverName' => $oldCoverMediaId !== '' ? '' : ($set->coverMedia?->original_name ?? ''),
        'existingCoverPreviewUrl' => $savedCoverPreviewUrl,
        'existingCoverName' => $savedCoverName,
        'labels' => $builderLabels,
        'languageCodes' => \App\Support\ContentLanguages::codes(),
        'serverErrors' => $errors->getMessages(),
        'postedQuestionSlots' => $postedQuestionSlots,
        'rejectedSubmission' => $errors->any() || session()->hasOldInput(),
        'urls' => [
            'upload' => $imageUploadUrl,
            'coverUpload' => $coverUploadUrl,
            'tempMediaDeleteTemplate' => route('games.temp-media.destroy', ['locale' => app()->getLocale(), 'mediaAsset' => '__MEDIA__'], false),
            'mediaStateTemplate' => route('games.temp-media.state', ['locale' => app()->getLocale(), 'mediaAsset' => '__MEDIA__'], false),
            'play' => route('games.jeopardy.play', ['locale' => app()->getLocale(), 'contentSet' => $set]),
            'renameCategory' => route('games.jeopardy.category.update', ['locale' => app()->getLocale(), 'contentSet' => $set]),
        ],
    ];
@endphp

@push('head')
    @include('partials.mathjax-head')
    <script nonce="{{ $cspNonce }}">
        window.QUIZ_BOARD_BOOT = {{ Js::from($builderBoot) }};
    </script>
    @include('partials.formula-editor-boot')
    @vite('resources/js/jeopardy-builder.js')
    @vite('resources/js/games-formula.js')
@endpush

@section('content')
    @include('partials.form-feedback', ['builderErrorSummary' => true])

    <div class="space-y-6">
        <x-games.builder-page-header
            :back-href="Localization::path('/games/'.$set->uuid)"
            :back-label="__('games.back_to_games')"
            :title="__('jeopardy.edit_title', ['title' => $set->title])"
            :description="__('jeopardy.hub_description')"
        />

        @include('pages.games.partials.jeopardy-form', [
            'formAction' => route('games.update', ['locale' => app()->getLocale(), 'contentSet' => $set]),
            'httpMethod' => 'PUT',
            'submitLabel' => __('games.update_set'),
            'cancelHref' => Localization::path('/games/'.$set->uuid),
            'titleValue' => $scalarString(old('title', $set->title)),
            'descriptionValue' => $scalarString(old('description', $set->description ?? '')),
            'languageValue' => $currentLocale,
            'gradeValue' => $scalarString(old('grade_id', $set->grade_id ? (string) $set->grade_id : '')),
            'gradeValues' => $selectedGradeIds,
            'gradeOtherValue' => (string) old('grade_other', (string) data_get($set->config, 'grade_other', '')),
            'subjectValue' => $scalarString(old('subject_id', $subjectSeed)),
            'existingCoverMediaId' => $existingCoverMediaId,
            'coverMediaId' => $oldCoverMediaId,
            'coverPreviewUrl' => $oldCoverMediaId !== '' ? route('games.cover-temp-image', ['locale' => app()->getLocale(), 'mediaAsset' => $oldCoverMediaId], false) : $oldCoverPreviewUrl,
            'coverName' => $oldCoverMediaId !== '' ? '' : ($set->coverMedia?->original_name ?? ''),
            'existingCoverPreviewUrl' => $savedCoverPreviewUrl,
            'existingCoverName' => $savedCoverName,
            'visibility' => old('visibility', $set->visibility),
        ])
    </div>
@endsection
