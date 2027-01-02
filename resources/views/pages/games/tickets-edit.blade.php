@extends('layouts.app')

@php
    use App\Support\Localization;

    $selectedGradeIds = collect(old('grade_ids', data_get($set->config, 'grade_ids', $set->grade_id ? [$set->grade_id] : [])))
        ->map(fn ($value): string => trim((string) $value))
        ->filter()
        ->unique()
        ->values()
        ->all();

    $questionsSeed = collect($initialQuestions ?: $existingQuestions)->values()->all();
    $oldCoverMediaUuid = $editing['coverMediaUuid'];
    $coverPreview = $oldCoverMediaUuid !== ''
        ? (string) route('games.cover-temp-image', ['locale' => app()->getLocale(), 'mediaAsset' => $oldCoverMediaUuid], false)
        : (string) ($set->cover_url ?? '');

    $builderBoot = [
        'title' => (string) old('title', $set->title),
        'description' => (string) old('description', $set->description ?? ''),
        'language' => Localization::normalize(old('language', $set->language)) ?? $set->language,
        'maxQuestionsPerTicket' => $ticketsConfig['maxQuestionsPerTicket'],
        'maxTickets' => $ticketsConfig['maxTickets'],
        'maxQuestions' => $ticketsConfig['maxQuestions'],
        'questions' => $questionsSeed,
        'selectedGrades' => $selectedGradeIds,
        'gradeOther' => (string) old('grade_other', (string) data_get($set->config, 'grade_other', '')),
        'subjectId' => (string) old('subject_id', $set->subject_id ? (string) $set->subject_id : (data_get($set->config, 'subject_fallback') === 'other' ? 'other' : '')),
        'subjects' => $subjectOptions,
        'imageUploadUrl' => $imageUploadUrl,
        'mediaStateUrlTemplate' => route('games.temp-media.state', ['locale' => app()->getLocale(), 'mediaAsset' => '__MEDIA__'], false),
        'imageMaxKb' => (int) config('games.questions.image_max_kb', 2048),
        'labels' => [
            'imageTooLarge' => __('games.builder.image_too_large'),
            'imageInvalid' => __('games.builder.image_invalid_type'),
            'uploadFailed' => __('games.builder.image_upload_failed'),
            'imageProcessing' => __('uploads.image_processing'),
            'limitReached' => __('games.errors.question_limit_reached', ['max' => $ticketsConfig['maxQuestions']]),
        ],
        'visibility' => old('visibility', $set->visibility),
        'coverName' => $oldCoverMediaUuid !== '' ? '' : (string) ($set->coverMedia?->original_name ?? ''),
        'coverPreview' => $coverPreview,
        'coverUploadUrl' => route('games.cover-image.upload', ['locale' => app()->getLocale()]),
        'coverMediaUuid' => $oldCoverMediaUuid,
        'removeCover' => filter_var(old('remove_cover_image', false), FILTER_VALIDATE_BOOLEAN),
    ];
@endphp

@push('head')
    @include('partials.mathjax-head')
    @include('partials.formula-editor-boot')
    @vite('resources/js/tickets.js')
    @vite('resources/js/games-formula.js')
@endpush

@section('content')
    @include('partials.form-feedback', ['builderErrorSummary' => true])

    <div class="space-y-6">
        <x-games.builder-page-header
            :back-href="Localization::path('/games/'.$set->uuid)"
            :back-label="__('games.back_to_games')"
            :title="__('tickets.edit_title', ['title' => $set->title])"
            :description="__('tickets.hub_description')"
        />

        @include('pages.games.partials.tickets-form', [
            'formAction' => route('games.update', ['locale' => app()->getLocale(), 'contentSet' => $set]),
            'httpMethod' => 'PUT',
            'submitLabel' => __('tickets.builder.update_submit'),
            'cancelHref' => Localization::path('/games/'.$set->uuid),
            'gameKey' => $gameKey,
            'existingCoverMediaId' => (string) ($set->coverMedia?->uuid ?? ''),
            'languages' => $languages,
            'gradeOptions' => $gradeOptions,
            'builderBoot' => $builderBoot,
        ])
    </div>
@endsection
