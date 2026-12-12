@extends('layouts.app')

@php
    use App\Services\Games\GameContentService;
    use App\Support\Localization;
    use Illuminate\Support\Js;

    $scalarText = fn ($value): string => is_scalar($value) ? trim((string) $value) : '';
    $scalarString = fn ($value): string => is_scalar($value) ? (string) $value : '';
    $currentLocale = Localization::normalize($scalarString(old('language', app()->getLocale()))) ?? app()->getLocale();
    $selectedGradeIds = collect(old('grade_ids', old('grade_id') ? [old('grade_id')] : []))
        ->map($scalarText)
        ->filter()
        ->unique()
        ->values()
        ->all();
    $pointStep = max(1, (int) old('point_step', $jeopardyConfig['pointStep']));
    // Cover media is a uuid string; the legacy int key is only a deprecated replay fallback.
    $oldCoverMediaId = $scalarText(old('cover_media_uuid', old('cover_media_id', '')));
    $initialBoardQuestions = collect($initialQuestions ?? [])->values()->all();
    $oldCategories = old('categories');
    $initialCategories = is_array($oldCategories)
        ? collect($oldCategories)->map($scalarText)->filter()->values()->all()
        : collect($initialBoardQuestions)->pluck('category')->map($scalarText)->filter()->unique()->values()->all();

    if ($initialCategories === []) {
        $initialCategories = collect(range(1, $jeopardyConfig['minCategories']))
            ->map(fn (int $index): string => __('jeopardy.builder.labels.category_default').' '.$index)
            ->all();
    }

    // A board seeded past the plan ceiling could not be saved at all, so the
    // default row count shrinks to fit it. Old input wins, because clamping a
    // resubmitted board would delete a row of the author's own work.
    $defaultRows = (int) $jeopardyConfig['defaultRows'];

    if ($jeopardyConfig['maxCells'] > 0 && $initialCategories !== []) {
        $defaultRows = max(
            (int) $jeopardyConfig['minRows'],
            min($defaultRows, intdiv((int) $jeopardyConfig['maxCells'], count($initialCategories))),
        );
    }

    $rowsValue = max($jeopardyConfig['minRows'], min($jeopardyConfig['maxRows'], (int) old('board_rows', $defaultRows)));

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
        'isEdit' => false,
        'categories' => $initialCategories,
        'questions' => $initialBoardQuestions,
        'minCategories' => $jeopardyConfig['minCategories'],
        'maxCategories' => $jeopardyConfig['maxCategories'],
        'minRows' => $jeopardyConfig['minRows'],
        'rows' => $rowsValue,
        'maxRows' => $jeopardyConfig['maxRows'],
        'maxCells' => $jeopardyConfig['maxCells'],
        'pointStep' => $pointStep,
        'csrfToken' => csrf_token(),
        'draftKey' => $draftKey ?? 'edugames:builder:jeopardy:draft',
        'draftSyncUrl' => app(\App\Services\Games\GameBuilderDraftService::class)->syncUrl(app()->getLocale()),
        'draftLoadUrl' => route('games.drafts.show', ['locale' => app()->getLocale()]),
        'draftClearUrl' => route('games.drafts.destroy', ['locale' => app()->getLocale()]),
        'draftServerDebounceMs' => (int) config('games.drafts.server_debounce_ms', 7000),
        'contentSetUuid' => null,
        'restoreDraft' => ! session()->hasOldInput(),
        'allowDraftRestoreOnSeed' => false,
        'selectedGradeIds' => $selectedGradeIds,
        'selectedSubjectId' => $scalarString(old('subject_id', '')),
        'subjects' => $subjectOptions,
        'imageMaxKb' => (int) config('games.questions.image_max_kb', \App\Support\UploadPolicy::DEFAULT_IMAGE_MAX_KB),
        'coverMaxKb' => (int) config('games.cover.max_kb', \App\Support\UploadPolicy::DEFAULT_IMAGE_MAX_KB),
        'coverPreviewUrl' => $oldCoverMediaId !== '' ? route('games.cover-temp-image', ['locale' => app()->getLocale(), 'mediaAsset' => $oldCoverMediaId], false) : '',
        'coverMediaId' => $oldCoverMediaId,
        'coverName' => '',
        'existingCoverPreviewUrl' => '',
        'existingCoverName' => '',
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
            'play' => null,
            'renameCategory' => null,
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
            :back-href="$gameMeta['hub_url']"
            :back-label="__('games.back_to_hub')"
            :title="__('jeopardy.create_title')"
            :description="__('jeopardy.hub_description')"
        />

        @include('pages.games.partials.creation-gate-notice')

        @include('pages.games.partials.jeopardy-form', [
            'formAction' => route('games.store', ['locale' => app()->getLocale()]),
            'submitLabel' => __('games.create_set'),
            'cancelHref' => $gameMeta['hub_url'],
            'titleValue' => $scalarString(old('title', '')),
            'descriptionValue' => $scalarString(old('description', '')),
            'languageValue' => $currentLocale,
            'gradeValue' => $scalarString(old('grade_id', '')),
            'gradeValues' => $selectedGradeIds,
            'gradeOtherValue' => (string) old('grade_other', ''),
            'subjectValue' => $scalarString(old('subject_id', '')),
            'existingCoverMediaId' => '',
            'coverMediaId' => $oldCoverMediaId,
            'coverPreviewUrl' => $oldCoverMediaId !== '' ? route('games.cover-temp-image', ['locale' => app()->getLocale(), 'mediaAsset' => $oldCoverMediaId], false) : '',
            'coverName' => '',
            'existingCoverPreviewUrl' => '',
            'existingCoverName' => '',
            'visibility' => old('visibility', GameContentService::VISIBILITY_PRIVATE),
        ])
    </div>
@endsection
