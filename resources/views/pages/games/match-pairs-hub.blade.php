@extends('layouts.app')

@section('content')
    @include('partials.form-feedback')

    <div
        class="dashboard-page"
        x-data="gameHubPage({
            metaUpdatedMessage: @js(__('games.messages.meta_updated')),
            actionFailedMessage: @js(__('games.copy_failed')),
            linkCopiedMessage: @js(__('games.link_copied')),
            setPublishedMessage: @js(__('games.private_share.published')),
            publishedNotCopiedMessage: @js(__('games.private_share.published_copy_failed')),
            publishFailedCopiedMessage: @js(__('games.private_share.publish_failed_copied')),
            publishFailedNotCopiedMessage: @js(__('games.private_share.publish_failed_not_copied')),
            titleRequiredMessage: @js(__('games.card_edit.name_required')),
            descriptionMin: 20,
            descriptionMinMessage: @js(__('games.validation.description_min', ['min' => 20])),
            initialTab: @js($currentTab),
            tabs: @js($canViewPrivateTab ? ['public', 'me'] : ['public']),
        })"
        x-on:open-delete="openDeleteModal($event.detail.action, $event.detail.title)"
        x-on:open-edit-meta="openEditMeta($event.detail.action, $event.detail.title, $event.detail.description)"
        x-on:open-private-share="openPrivateShare($event.detail)"
    >
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                @include('pages.games.partials.hub-header', [
                    'title' => __('games.match_pairs_hub_title'),
                    'description' => __('games.match_pairs_description'),
                ])

                @include('pages.games.partials.hub-controls', ['hubRouteName' => 'games.match-pairs.hub', 'createGameKey' => 'match-pairs'])
            </div>

            @include('pages.games.partials.hub-sets-panel', [
                'sets' => $publicSets,
                'panelScope' => 'public',
                'gameKey' => 'match-pairs',
                'playRouteName' => 'games.match-pairs.play',
                'playText' => __('games.play'),
                'createGameKey' => 'match-pairs',
                'requiresAuthToPlay' => false,
                'countTransKey' => 'games.match_pairs.pair_count',
            ])

            @if ($canViewPrivateTab && $mineSets)
                @include('pages.games.partials.hub-sets-panel', [
                    'sets' => $mineSets,
                    'panelScope' => 'me',
                    'gameKey' => 'match-pairs',
                    'playRouteName' => 'games.match-pairs.play',
                    'playText' => __('games.play'),
                    'createGameKey' => 'match-pairs',
                    'requiresAuthToPlay' => false,
                    'countTransKey' => 'games.match_pairs.pair_count',
                ])
            @endif

            @include('pages.games.partials.hub-about', ['aboutKey' => 'match_pairs'])
        </section>

        @include('pages.games.partials.hub-delete-modal', ['titleId' => 'match-pairs-delete-set-modal-title'])

        @include('pages.games.partials.hub-edit-modal')

        @include('pages.games.partials.hub-share-private-modal')
    </div>
@endsection
