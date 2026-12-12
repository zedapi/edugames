@extends('layouts.app')

@section('content')
    @php
        use App\Services\Games\GameContentService;

        $currentTab = in_array($selectedVisibility, [
            GameContentService::VISIBILITY_PUBLIC,
            GameContentService::VISIBILITY_PRIVATE,
        ], true) ? $selectedVisibility : GameContentService::VISIBILITY_PUBLIC;
    @endphp

    @include('partials.form-feedback')

    <div
        class="dashboard-page"
        x-data="gameHubPage({
            maxTitle: 180,
            maxDescription: 500,
            metaUpdatedMessage: @js(__('games.messages.meta_updated')),
            actionFailedMessage: @js(__('games.copy_failed')),
            titleRequiredMessage: @js(__('games.card_edit.name_required')),
            descriptionMin: 0,
            descriptionMinMessage: @js(__('games.validation.description_min', ['min' => 20])),
            initialTab: @js($currentTab),
            tabs: @js([GameContentService::VISIBILITY_PUBLIC, GameContentService::VISIBILITY_PRIVATE]),
            tabParam: 'visibility',
        })"
        x-on:open-delete="openDeleteModal($event.detail.action, $event.detail.title)"
        x-on:open-edit-meta="openEditMeta($event.detail.action, $event.detail.title, $event.detail.description)"
    >
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                @include('pages.games.partials.hub-header', [
                    'title' => __('online-quiz.manage.index_title'),
                    'description' => __('online-quiz.manage.index_description'),
                ])

                @include('pages.games.partials.hub-controls', [
                    'hubRouteName' => 'games.online-quiz.hub',
                    'createUrl' => $createUrl,
                    'createGate' => $createGate,
                    'secondaryActions' => [
                        ['label' => __('online-quiz.manage.open_session_page'), 'url' => $liveUrl, 'icon' => 'play-circle'],
                        ['label' => __('online-quiz.manage.open_join_page'), 'url' => $joinUrl, 'icon' => 'game'],
                    ],
                    'tabParam' => 'visibility',
                    'publicTab' => GameContentService::VISIBILITY_PUBLIC,
                    'mineTab' => GameContentService::VISIBILITY_PRIVATE,
                    'panelPrefix' => 'online-quiz-panel-',
                    'canViewPrivateTab' => true,
                    'subjectCatalog' => $subjectOptions,
                    'extraQuery' => ['q' => $searchQuery, 'status' => $selectedStatus],
                    'extraLabels' => [
                        'q' => __('online-quiz.manage.search_chip', ['query' => $searchQuery]),
                        'status' => $selectedStatus === 'ready' ? __('online-quiz.manage.ready') : __('online-quiz.manage.not_ready'),
                    ],
                ])
            </div>

            @include('pages.games.partials.online-quiz-subjects-panel', [
                'subjects' => $publicSubjects,
                'panelScope' => GameContentService::VISIBILITY_PUBLIC,
            ])

            @include('pages.games.partials.online-quiz-subjects-panel', [
                'subjects' => $privateSubjects,
                'panelScope' => GameContentService::VISIBILITY_PRIVATE,
            ])
        </section>

        @include('pages.games.partials.hub-delete-modal', [
            'titleId' => 'delete-subject-modal-title',
            'modalTitle' => __('online-quiz.manage.delete_subject_title'),
            'modalDescription' => __('online-quiz.manage.delete_subject_text'),
            'confirmLabel' => __('online-quiz.manage.delete_subject_confirm'),
        ])

        @include('pages.games.partials.hub-edit-modal')
    </div>
@endsection
