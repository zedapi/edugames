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
                @include('pages.games.partials.hub-controls', [
                    'title' => __('odd_one_out.hub_title'),
                    'description' => __('odd_one_out.hub_description'),
                    'hubRouteName' => 'games.odd-one-out.hub',
                    'createGameKey' => 'odd-one-out',
                ])
            </div>

            @include('pages.games.partials.hub-sets-panel', [
                'sets' => $publicSets,
                'panelScope' => 'public',
                'gameKey' => 'odd-one-out',
                'playRouteName' => 'games.odd-one-out.play',
                'playText' => __('games.play'),
                'createGameKey' => 'odd-one-out',
                'requiresAuthToPlay' => false,
            ])

            @if ($canViewPrivateTab && $mineSets)
                @include('pages.games.partials.hub-sets-panel', [
                    'sets' => $mineSets,
                    'panelScope' => 'me',
                    'gameKey' => 'odd-one-out',
                    'playRouteName' => 'games.odd-one-out.play',
                    'playText' => __('games.play'),
                    'createGameKey' => 'odd-one-out',
                    'requiresAuthToPlay' => false,
                ])
            @endif

            @include('pages.games.partials.hub-about', ['aboutKey' => 'odd_one_out'])
        </section>

        @include('pages.games.partials.hub-delete-modal', ['titleId' => 'odd-one-out-delete-set-modal-title'])

        @include('pages.games.partials.hub-edit-modal')

        @include('pages.games.partials.hub-share-private-modal')
    </div>
@endsection
