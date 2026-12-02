@extends('layouts.app')

@section('content')
    @include('partials.form-feedback')

    <div class="space-y-6">
        <x-games.builder-page-header
            :back-href="$gameMeta['hub_url']"
            :back-label="__('games.back_to_hub')"
            :title="$title"
        />

        @include('pages.games.partials.creation-limit-panel', ['variant' => 'page'])
    </div>
@endsection
