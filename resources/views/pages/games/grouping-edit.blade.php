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
            'title' => old('title', $set->title),
            'description' => old('description', $set->description),
            'language' => old('language', $set->language),
            'grade_id' => old('grade_id', collect(old('grade_ids', data_get($set->config, 'grade_ids', [$set->grade_id])))->first()),
            'grade_other' => old('grade_other', (string) data_get($set->config, 'grade_other', '')),
            'subject_id' => old('subject_id', $set->subject_id ?: data_get($set->config, 'subject_fallback', '')),
            'visibility' => old('visibility', $set->visibility),
            'cover_media_uuid' => $oldCoverMediaUuid,
            'existing_cover_media_uuid' => (string) ($set->coverMedia?->uuid ?? ''),
            'cover_url' => $oldCoverMediaUuid !== '' ? route('games.cover-temp-image', ['locale' => app()->getLocale(), 'mediaAsset' => $oldCoverMediaUuid], false) : $set->cover_url,
            'cover_name' => $oldCoverMediaUuid !== '' ? __('games.cover_selected') : $set->coverMedia?->original_name,
            // The saved cover, resolved from the set: `cover_url` holds the temporary upload's url
            // on a replay, and a refusal falling back to it would restore a purged row.
            'existing_cover_url' => (string) ($set->cover_url ?? ''),
            'existing_cover_name' => (string) ($set->coverMedia?->original_name ?? ''),
            'remove_cover_image' => filter_var(old('remove_cover_image', false), FILTER_VALIDATE_BOOLEAN),
            'ground' => (string) \App\Support\GameBackground::known(old('ground', data_get($set->config, 'ground', ''))),
        ];
    @endphp

    @include('partials.form-feedback', ['builderErrorSummary' => true])
    @include('pages.games.partials.grouping-form', [
        'formAction' => route('games.update', ['locale' => app()->getLocale(), 'contentSet' => $set]),
        'formMethod' => 'PUT',
        'metadata' => $metadata,
        'submitLabel' => __('grouping.builder.update'),
    ])
@endsection
