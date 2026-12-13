@extends('layouts.app')

@php
    use App\Support\Localization;

    $selectedGradeIds = collect(old('grade_ids', old('grade_id') ? [old('grade_id')] : []))
        ->map(fn ($value): string => trim((string) $value))
        ->filter()
        ->unique()
        ->values()
        ->all();

    $builderBoot = [
        'title' => (string) old('title', ''),
        'description' => (string) old('description', ''),
        'language' => Localization::normalize(old('language', app()->getLocale())) ?? app()->getLocale(),
        'maxQuestionsPerTicket' => $ticketsConfig['maxQuestionsPerTicket'],
        'maxTickets' => $ticketsConfig['maxTickets'],
        'maxQuestions' => $ticketsConfig['maxQuestions'],
        'questions' => collect($initialQuestions ?? [])->values()->all(),
        'selectedGrades' => $selectedGradeIds,
        'gradeOther' => (string) old('grade_other', ''),
        'subjectId' => (string) old('subject_id', ''),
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
        'visibility' => old('visibility', 'private'),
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
            :back-href="$gameMeta['hub_url']"
            :back-label="__('games.back_to_hub')"
            :title="__('tickets.create_title')"
            :description="__('tickets.hub_description')"
        />

        @include('pages.games.partials.creation-gate-notice')

        @include('pages.games.partials.tickets-form', [
            'formAction' => route('games.store', ['locale' => app()->getLocale()]),
            'httpMethod' => null,
            'submitLabel' => __('tickets.builder.create_submit'),
            'cancelHref' => $gameMeta['hub_url'],
            'gameKey' => $gameKey,
            'existingCoverMediaId' => '',
            'languages' => $languages,
            'gradeOptions' => $gradeOptions,
            'builderBoot' => $builderBoot,
        ])
    </div>
@endsection
