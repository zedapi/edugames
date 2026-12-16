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

            @php
                $boardKeys = array_keys($boards);
                $boardPanelPrefix = 'odd-one-out-board-panel-';
                $boardTabs = array_map(fn (string $key): array => ['key' => $key, 'label' => __('odd_one_out.boards.'.$key)], $boardKeys);
                $boardCell = 'px-2 py-3 align-middle sm:px-4';
                $boardName = fn (string $name): string => preg_match('/^user-\d+$/i', $name) === 1
                    ? __('games.free_games.common.leaderboard_anonymous')
                    : $name;
            @endphp

            <div class="dashboard-surface-body" x-data="{ board: @js($boardKeys[0] ?? '') }" data-odd-one-out-boards>
                <div class="flex items-center gap-2">
                    <x-menu.icon name="trophy" class="h-5 w-5 shrink-0 text-brand-500" aria-hidden="true" />
                    <h2 class="min-w-0 text-lg font-semibold text-gray-900 dark:text-white/90">{{ __('odd_one_out.boards.title') }}</h2>
                </div>
                <p class="mt-2 max-w-3xl text-sm leading-6 text-gray-600 dark:text-gray-400">{{ __('odd_one_out.play.board_hint') }}</p>

                <x-ui.tabs
                    class="mt-4"
                    :items="$boardTabs"
                    :aria-label="__('odd_one_out.boards.levels_label')"
                    state="board"
                    select="board = :key"
                    :panel-prefix="$boardPanelPrefix"
                    :initial="$boardKeys[0] ?? null"
                />

                @foreach ($boards as $key => $rows)
                    <div
                        x-show="board === @js($key)"
                        x-cloak
                        id="{{ $boardPanelPrefix }}{{ $key }}"
                        role="tabpanel"
                        aria-labelledby="{{ $boardPanelPrefix }}tab-{{ $key }}"
                        data-board="{{ $key }}"
                        data-board-rows="{{ count($rows) }}"
                    >
                        @if ($rows === [])
                            <div class="dashboard-empty-state">
                                <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                                    <x-menu.icon name="trophy" class="h-7 w-7 text-brand-500" aria-hidden="true" />
                                </div>
                                <p class="max-w-md text-sm text-gray-600 dark:text-gray-400">{{ __('games.free_games.common.leaderboard_empty') }}</p>
                            </div>
                        @else
                            <div class="mt-4">
                                <table class="w-full table-fixed text-left text-sm">
                                    <thead class="border-b border-gray-100 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-gray-800 dark:text-gray-400">
                                        <tr>
                                            <th scope="col" class="{{ $boardCell }} w-14 sm:w-20">{{ __('games.free_games.rankings.rank') }}</th>
                                            <th scope="col" class="{{ $boardCell }}">{{ __('games.free_games.rankings.player') }}</th>
                                            <th scope="col" class="{{ $boardCell }} w-16 text-right sm:w-24">{{ __('games.free_games.common.score') }}</th>
                                            <th scope="col" class="{{ $boardCell }} w-16 text-right sm:w-24">{{ __('games.free_games.common.time') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                        @foreach ($rows as $row)
                                            <tr class="transition hover:bg-gray-50 dark:hover:bg-white/5">
                                                <td class="{{ $boardCell }} font-semibold tabular-nums text-gray-600 dark:text-gray-300">{{ $row['rank'] }}</td>
                                                <td class="{{ $boardCell }} text-gray-800 dark:text-white/90">
                                                    <div class="min-w-0 break-words">{{ $boardName($row['username']) }}</div>
                                                </td>
                                                <td class="{{ $boardCell }} text-right font-semibold tabular-nums text-gray-800 dark:text-white/90">{{ $row['score'] }}</td>
                                                <td class="{{ $boardCell }} text-right tabular-nums text-gray-600 dark:text-gray-300">{{ sprintf('%02d:%02d', intdiv($row['time'], 60), $row['time'] % 60) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>

            @include('pages.games.partials.hub-about', ['aboutKey' => 'odd_one_out'])
        </section>

        @include('pages.games.partials.hub-delete-modal', ['titleId' => 'odd-one-out-delete-set-modal-title'])

        @include('pages.games.partials.hub-edit-modal')

        @include('pages.games.partials.hub-share-private-modal')
    </div>
@endsection
