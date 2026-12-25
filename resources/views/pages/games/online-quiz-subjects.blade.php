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
                @include('pages.games.partials.hub-controls', [
                    'title' => __('online-quiz.manage.index_title'),
                    'description' => __('online-quiz.manage.index_description'),
                    'hubRouteName' => 'games.online-quiz.hub',
                    'createUrl' => $createUrl,
                    'createGate' => $createGate,
                    'secondaryActions' => [
                        // The bare session page now returns a signed-in host here, so the
                        // link that opened it would lead back to this page.
                        ['label' => __('online-quiz.manage.open_join_page'), 'url' => $joinUrl, 'icon' => 'game'],
                        ['label' => __('online-quiz.manage.hosted_reports_title'), 'url' => route('games.online-quiz.reports.index', ['locale' => app()->getLocale()]), 'icon' => 'trending-up'],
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

        <div
            x-data="{ launchOpen: false, launchTitle: '', launchUrl: '', launchSubjectId: 0, launchButton: null, launching: false, launchMeta: [] }"
            x-on:oq-confirm-launch.window="launchOpen = true; launchTitle = $event.detail.title || ''; launchUrl = $event.detail.url || ''; launchSubjectId = Number($event.detail.subjectId || 0); launchButton = $event.detail.button || null; launching = false; launchMeta = Array.isArray($event.detail.meta) ? $event.detail.meta : []"
        >
            <x-ui.confirm-modal
                open="launchOpen"
                cancel="launchOpen = false; $nextTick(() => { if (launchButton && typeof launchButton.focus === 'function') launchButton.focus() })"
                :title="__('online-quiz.manage.launch_confirm_title')"
                tone="primary"
                icon="play-circle"
                max-width-class="max-w-[27rem] max-h-[85dvh] md:max-w-[40rem] max-sm:fixed max-sm:inset-x-0 max-sm:bottom-0 max-sm:max-w-none max-sm:rounded-b-none max-sm:pb-[env(safe-area-inset-bottom,0px)] [&_[data-modal-body]]:overflow-y-auto"
                :close-on-backdrop="true"
                :close-watcher="true"
            >
                <p x-text="@js(__('online-quiz.manage.launch_confirm_body')).replace(':title', launchTitle)"></p>
                <ul class="mt-3 flex flex-wrap gap-2">
                    <template x-for="item in launchMeta" :key="item">
                        <li class="inline-flex max-w-full items-center gap-1.5 break-words rounded-full bg-gray-50 px-2.5 py-1 text-xs font-medium text-gray-600 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:text-gray-300 dark:ring-gray-800" x-text="item"></li>
                    </template>
                </ul>
                <p class="mt-3">{{ __('online-quiz.manage.launch_confirm_warning') }}</p>
                <x-slot:actions>
                    <button type="button" data-modal-cancel class="inline-flex h-11 items-center justify-center rounded-xl border border-gray-200 px-4 text-sm font-semibold text-gray-700" @click="requestClose()">
                        {{ __('online-quiz.manage.launch_confirm_cancel') }}
                    </button>
                    <button
                        type="button"
                        class="inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white disabled:opacity-60"
                        :disabled="launching"
                        x-text="launching ? @js(__('online-quiz.manage.launch_confirm_opening')) : @js(__('online-quiz.manage.launch_confirm_accept'))"
                        @click="
                            if (launching || !launchUrl || !launchSubjectId) return;
                            launching = true;
                            const id = (window.crypto && typeof window.crypto.randomUUID === 'function')
                                ? window.crypto.randomUUID()
                                : ('oq' + Date.now().toString(36) + Math.random().toString(36).slice(2) + 'attempt');
                            const marker = { id: id, subjectId: launchSubjectId, accountId: {{ (int) optional(auth()->user())->id }}, createdAt: Date.now(), submitted: false };
                            try { sessionStorage.setItem('edugames.oq.createAttempt', JSON.stringify(marker)); } catch (e) {}
                            launchOpen = false;
                            window.location.assign(launchUrl);
                        "
                    >{{ __('online-quiz.manage.launch_confirm_accept') }}</button>
                </x-slot:actions>
            </x-ui.confirm-modal>
        </div>
    </div>
@endsection
