@extends('layouts.app')

@section('content')
    @include('partials.form-feedback', ['builderErrorSummary' => true])

    <div class="space-y-6">
        <x-games.builder-page-header
            :back-href="route('games.online-quiz.hub', ['locale' => app()->getLocale()])"
            :back-label="__('games.back_to_hub')"
            :title="__('online-quiz.manage.new_subject_title')"
            :description="__('online-quiz.manage.new_subject_description')"
        />

        @include('pages.games.partials.creation-gate-notice')

        @include('pages.games.partials.online-quiz-subject-form', [
            'action' => route('games.online-quiz.subjects.store', ['locale' => app()->getLocale()]),
            'subject' => null,
        ])
    </div>
@endsection
