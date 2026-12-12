@extends('layouts.app')

@section('content')
    @php
        use App\Http\Controllers\MyGamesController;
        use App\Services\Games\GameContentService;

        $segActive = 'inline-flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-lg bg-white px-4 py-1.5 text-sm font-semibold text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white sm:flex-none';
        $segIdle = 'inline-flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-lg px-4 py-1.5 text-sm font-medium text-gray-500 transition hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200 sm:flex-none';
        $fieldClass = 'h-10 w-full rounded-lg border border-gray-200 bg-white px-3 text-sm text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90';
        $labelClass = 'mb-1 inline-flex items-center gap-1.5 text-xs font-semibold text-gray-600 dark:text-gray-300';
        $hasQuiz = $quizSubjects->total() > 0;
        $setsTab = MyGamesController::TAB_SETS;
        $quizTab = MyGamesController::TAB_QUIZ;
    @endphp

    @include('partials.form-feedback')

    <div
        class="dashboard-page"
        x-data="gameHubPage({
            tabs: @js($hasQuiz ? [$setsTab, $quizTab] : [$setsTab]),
            initialTab: @js($currentTab),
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
        })"
        x-on:open-delete="openDeleteModal($event.detail.action, $event.detail.title)"
        x-on:open-edit-meta="openEditMeta($event.detail.action, $event.detail.title, $event.detail.description)"
        x-on:open-private-share="openPrivateShare($event.detail)"
    >
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading">
                            <span class="dashboard-page-icon">
                                <x-menu.icon name="game" class="h-6 w-6" />
                            </span>
                            <div class="dashboard-page-copy">
                                <h1 class="dashboard-page-title">{{ __('games.my_games.title') }}</h1>
                            </div>
                        </div>
                        <p class="dashboard-page-subtitle">{{ __('games.my_games.subtitle') }}</p>
                    </div>

                    @include('pages.games.partials.my-games-create-menu', ['wrapperClass' => 'shrink-0'])
                </div>

                @if ($hasQuiz)
                    <div class="mt-4 flex w-full rounded-xl bg-gray-100 p-1 dark:bg-white/[0.06] sm:inline-flex sm:w-auto" role="tablist">
                        <button type="button" role="tab" @click="selectTab(@js($setsTab))" :aria-selected="(activeTab === @js($setsTab)).toString()" aria-controls="hub-panel-{{ $setsTab }}" :class="activeTab === @js($setsTab) ? @js($segActive) : @js($segIdle)">
                            <x-menu.icon name="game" class="h-4 w-4" />
                            {{ __('games.my_games.tab_sets') }}
                        </button>
                        <button type="button" role="tab" @click="selectTab(@js($quizTab))" :aria-selected="(activeTab === @js($quizTab)).toString()" aria-controls="hub-panel-{{ $quizTab }}" :class="activeTab === @js($quizTab) ? @js($segActive) : @js($segIdle)">
                            <x-menu.icon name="play-circle" class="h-4 w-4" />
                            {{ __('games.my_games.tab_quiz') }}
                        </button>
                    </div>
                @endif

                <form
                    method="GET"
                    action="{{ route('games.mine', ['locale' => app()->getLocale()]) }}"
                    x-show="activeTab === @js($setsTab)"
                    x-cloak
                    class="mt-4 grid gap-2 rounded-2xl border border-gray-200 bg-gray-50/70 p-3 dark:border-gray-800 dark:bg-white/[0.03] sm:grid-cols-2 sm:p-3.5 lg:grid-cols-[minmax(0,0.95fr)_minmax(0,0.75fr)_minmax(12rem,1.1fr)_minmax(0,1fr)_auto]"
                >
                    <input type="hidden" name="tab" value="{{ $setsTab }}">
                    <input type="hidden" name="quiz_sort" value="{{ $quizSort }}">
                    <label class="block">
                        <span class="{{ $labelClass }}"><x-menu.icon name="game" class="h-3.5 w-3.5 text-brand-500" />{{ __('games.my_games.filter_game') }}</span>
                        <select name="game" class="{{ $fieldClass }}">
                            <option value="">{{ __('games.my_games.filter_all_games') }}</option>
                            @foreach ($gameOptions as $gameKey => $gameLabel)
                                <option value="{{ $gameKey }}" @selected($filters['game'] === $gameKey)>{{ $gameLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block">
                        <span class="{{ $labelClass }}"><x-menu.icon name="shield-check" class="h-3.5 w-3.5 text-brand-500" />{{ __('games.my_games.filter_visibility') }}</span>
                        <select name="visibility" class="{{ $fieldClass }}">
                            <option value="">{{ __('games.my_games.filter_all_visibility') }}</option>
                            <option value="{{ GameContentService::VISIBILITY_PUBLIC }}" @selected($filters['visibility'] === GameContentService::VISIBILITY_PUBLIC)>{{ __('games.public_label') }}</option>
                            <option value="{{ GameContentService::VISIBILITY_PRIVATE }}" @selected($filters['visibility'] === GameContentService::VISIBILITY_PRIVATE)>{{ __('games.private_label') }}</option>
                        </select>
                    </label>
                    <label class="block sm:col-span-2 lg:col-span-1">
                        <span class="{{ $labelClass }}"><x-menu.icon name="sort" class="h-3.5 w-3.5 text-brand-500" />{{ __('games.my_games.sort_label') }}</span>
                        <select name="sort" class="{{ $fieldClass }}">
                            @foreach ($sortOptions as $sortOption)
                                <option value="{{ $sortOption }}" @selected($sort === $sortOption)>{{ __('games.my_games.sort_'.$sortOption) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block sm:col-span-2 lg:col-span-1">
                        <span class="{{ $labelClass }}"><x-menu.icon name="search" class="h-3.5 w-3.5 text-brand-500" />{{ __('games.my_games.filter_search') }}</span>
                        <input type="search" name="q" value="{{ $filters['q'] }}" maxlength="100" placeholder="{{ __('games.my_games.search_placeholder') }}" class="{{ $fieldClass }}">
                    </label>
                    <div class="flex items-end gap-2 sm:col-span-2 lg:col-span-1">
                        <button type="submit" class="inline-flex h-10 flex-1 items-center justify-center gap-2 rounded-lg bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 lg:flex-none">
                            <x-menu.icon name="check" class="h-4 w-4" />
                            {{ __('games.my_games.sort_apply') }}
                        </button>
                        @if ($hasFilters)
                            <a href="{{ route('games.mine', array_filter(['locale' => app()->getLocale(), 'sort' => $sort, 'quiz_sort' => $quizSort], fn (string $value): bool => $value !== 'recent')) }}" class="inline-flex h-10 flex-1 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-white/[0.04] lg:flex-none">
                                <x-menu.icon name="refresh" class="h-4 w-4" />
                                {{ __('games.reset_filters') }}
                            </a>
                        @endif
                    </div>
                </form>
            </div>

            <div x-show="activeTab === @js($setsTab)" x-cloak id="hub-panel-{{ $setsTab }}" class="scroll-mt-24" role="tabpanel">
                @if ($sets->count() > 0)
                    <div class="dashboard-surface-body">
                        <div class="grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                            @foreach ($sets as $set)
                                @php
                                    $setGameKey = (string) data_get($set->config, 'game_key', '');
                                    $presentation = $cardPresentation[$setGameKey] ?? $cardPresentation[GameContentService::GAME_TUG_OF_WAR];
                                @endphp
                                @include('pages.games.partials.hub-set-card', [
                                    'set' => $set,
                                    'gameKey' => $setGameKey !== '' ? $setGameKey : GameContentService::GAME_TUG_OF_WAR,
                                    'gameTypeLabel' => $presentation['label'],
                                    'playRouteName' => $presentation['play_route_name'],
                                    'playText' => $presentation['play_text'],
                                    'panelScope' => 'me',
                                    'countTransKey' => $presentation['count_key'],
                                    'requiresAuthToPlay' => true,
                                    'launchAttribute' => $presentation['launch_attribute'],
                                ])
                            @endforeach
                        </div>
                    </div>

                    @if ($sets->hasPages())
                        <div class="border-t border-gray-100 px-5 py-4 dark:border-gray-800">
                            {{ $sets->links() }}
                        </div>
                    @endif
                @else
                    <div class="dashboard-empty-state">
                        <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                            <x-menu.icon name="{{ $hasFilters ? 'filter' : 'game' }}" class="h-7 w-7 text-brand-500" />
                        </div>
                        <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">
                            {{ $hasFilters ? __('games.my_games.empty_filtered_title') : __('games.my_games.empty_title') }}
                        </h2>
                        <p class="mt-2 max-w-md text-sm text-gray-500 dark:text-gray-400">
                            {{ $hasFilters ? __('games.my_games.empty_filtered_text') : __('games.my_games.empty_text') }}
                        </p>
                        @if ($hasFilters)
                            <a href="{{ route('games.mine', array_filter(['locale' => app()->getLocale(), 'sort' => $sort, 'quiz_sort' => $quizSort], fn (string $value): bool => $value !== 'recent')) }}" class="mt-5 inline-flex items-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                                <x-menu.icon name="refresh" class="h-4 w-4" />
                                {{ __('games.reset_filters') }}
                            </a>
                        @else
                            @include('pages.games.partials.my-games-create-menu', ['wrapperClass' => 'mt-5', 'menuAlign' => 'left-1/2 -translate-x-1/2'])
                        @endif
                    </div>
                @endif
            </div>

            @if ($hasQuiz)
                <div x-show="activeTab === @js($quizTab)" x-cloak id="hub-panel-{{ $quizTab }}" class="scroll-mt-24" role="tabpanel">
                    <form
                        method="GET"
                        action="{{ route('games.mine', ['locale' => app()->getLocale()]) }}"
                        class="mb-4 grid gap-2 rounded-2xl border border-gray-200 bg-gray-50/70 p-3 dark:border-gray-800 dark:bg-white/[0.03] sm:grid-cols-[minmax(12rem,18rem)_auto] sm:p-3.5"
                    >
                        <input type="hidden" name="tab" value="{{ $quizTab }}">
                        <input type="hidden" name="game" value="{{ $filters['game'] }}">
                        <input type="hidden" name="visibility" value="{{ $filters['visibility'] }}">
                        <input type="hidden" name="q" value="{{ $filters['q'] }}">
                        <input type="hidden" name="sort" value="{{ $sort }}">
                        <label class="block">
                            <span class="{{ $labelClass }}"><x-menu.icon name="sort" class="h-3.5 w-3.5 text-brand-500" />{{ __('games.my_games.sort_label') }}</span>
                            <select name="quiz_sort" class="{{ $fieldClass }}">
                                @foreach ($quizSortOptions as $quizSortOption)
                                    <option value="{{ $quizSortOption }}" @selected($quizSort === $quizSortOption)>{{ __('games.my_games.sort_'.$quizSortOption) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <div class="flex items-end">
                            <button type="submit" class="inline-flex h-10 w-full items-center justify-center gap-2 rounded-lg bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 lg:w-auto">
                                <x-menu.icon name="check" class="h-4 w-4" />
                                {{ __('games.my_games.sort_apply') }}
                            </button>
                        </div>
                    </form>
                    <div class="dashboard-surface-body">
                        <div class="grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                            @foreach ($quizSubjects as $entry)
                                @include('pages.games.partials.my-games-quiz-card', ['entry' => $entry])
                            @endforeach
                        </div>
                        <div class="mt-5">
                            <a href="{{ route('games.online-quiz.hub', ['locale' => app()->getLocale()]) }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-brand-600 transition hover:text-brand-700 dark:text-brand-300">
                                {{ __('games.my_games.quiz_manage_all') }}
                                <x-menu.icon name="arrow-right" class="h-4 w-4" />
                            </a>
                        </div>
                    </div>

                    @if ($quizSubjects->hasPages())
                        <div class="border-t border-gray-100 px-5 py-4 dark:border-gray-800">
                            {{ $quizSubjects->links() }}
                        </div>
                    @endif
                </div>
            @endif
        </section>

        <x-ui.confirm-modal
            open="deleteModalOpen"
            cancel="closeDeleteModal()"
            :title="__('games.delete_confirm_title')"
            :description="__('games.delete_confirm_text')"
            icon="trash-can"
            tone="danger"
            title-id="my-games-delete-set-modal-title"
        >
            <p class="text-sm font-medium text-gray-700 dark:text-gray-200" x-show="deleteTitle" x-text="deleteTitle"></p>

            <x-slot:actions>
                <button
                    type="button"
                    data-modal-cancel
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/[0.03]"
                    x-on:click="closeDeleteModal()"
                >
                    <x-menu.icon name="chevron-left" class="h-4 w-4" />
                    {{ __('games.delete_cancel_btn') }}
                </button>
                <form method="POST" x-bind:action="deleteAction" class="w-full">
                    @csrf
                    @method('DELETE')
                    <button
                        type="submit"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600"
                    >
                        <x-menu.icon name="trash-can" class="h-4 w-4" />
                        {{ __('games.delete_confirm_btn') }}
                    </button>
                </form>
            </x-slot:actions>
        </x-ui.confirm-modal>

        @include('pages.games.partials.hub-edit-modal')

        @include('pages.games.partials.hub-share-private-modal')
    </div>

    <script nonce="{{ $cspNonce }}">
        document.addEventListener('click', (event) => {
            const link = event.target.closest('[data-baraban-launch]');

            if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }

            event.preventDefault();

            try {
                sessionStorage.setItem('edugames:baraban:autostart', '1');
            } catch (error) {
            }

            window.location.assign(link.href);
        });
    </script>
@endsection
