@extends('layouts.app')

@push('head')
    @include('partials.mathjax-head')
    @include('partials.formula-editor-boot')
    @vite('resources/js/grouping-builder.js')
    @vite('resources/js/games-formula.js')
@endpush

@section('content')
    @php
        // Cover media is a uuid string; the legacy int key is only a deprecated replay fallback.
        $oldCoverMediaUuid = trim((string) old('cover_media_uuid', old('cover_media_id', '')));
        $metadata = [
            'title' => old('title', ''),
            'description' => old('description', ''),
            'language' => old('language', app()->getLocale()),
            'grade_id' => old('grade_id', collect(old('grade_ids', []))->first()),
            'grade_other' => old('grade_other', ''),
            'subject_id' => old('subject_id', ''),
            'visibility' => old('visibility', \App\Services\Games\GameContentService::VISIBILITY_PRIVATE),
            'cover_media_uuid' => $oldCoverMediaUuid,
            'existing_cover_media_uuid' => '',
            'cover_url' => $oldCoverMediaUuid !== '' ? route('games.cover-temp-image', ['locale' => app()->getLocale(), 'mediaAsset' => $oldCoverMediaUuid], false) : '',
            'cover_name' => $oldCoverMediaUuid !== '' ? __('games.cover_selected') : '',
            'existing_cover_url' => '',
            'existing_cover_name' => '',
            'remove_cover_image' => filter_var(old('remove_cover_image', false), FILTER_VALIDATE_BOOLEAN),
            'ground' => (string) \App\Support\GameBackground::known(old('ground', '')),
        ];
    @endphp

    @include('partials.form-feedback', ['builderErrorSummary' => true])
    @include('pages.games.partials.grouping-form', [
        'formAction' => route('games.store', ['locale' => app()->getLocale()]),
        'formMethod' => 'POST',
        'metadata' => $metadata,
        'submitLabel' => __('grouping.builder.save'),
    ])
@endsection
