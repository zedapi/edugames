@extends('layouts.app')

@php
    use App\Support\Localization;

    $title = __('games.free_games.rankings.page_title');
    $description = __('games.free_games.rankings.page_description');
    $slugs = array_column($games, 'slug');
    $seo = [
        'title' => $title.' - EduGames.uz',
        'description' => $description,
        'canonical' => url()->current(),
        'robots' => 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
    ];
    $displayName = fn (string $name): string => preg_match('/^user-\d+$/i', $name) === 1
        ? __('games.free_games.common.leaderboard_anonymous')
        : $name;
    $panelPrefix = 'rankings-panel-';
    $cellClass = 'px-2 py-3 align-middle sm:px-4';
    $tabItems = array_map(
        fn (array $game): array => ['key' => $game['slug'], 'label' => __($game['config']['label'])],
        $games,
    );
@endphp

@section('content')
    <div
        class="dashboard-page"
        x-data="gameHubPage({
            tabs: @js($slugs),
            initialTab: @js($slugs[0] ?? ''),
        })"
    >
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <div class="dashboard-header-bar">
                    <x-page-header
                        :title="$title"
                        :description="$description"
                        :back-url="Localization::path('/games')"
                        :back-label="__('games.back_to_games')"
                    />

                    <x-ui.tabs
                        :items="$tabItems"
                        :aria-label="$title"
                        :panel-prefix="$panelPrefix"
                        :initial="$slugs[0] ?? null"
                    />
                </div>
            </div>

            @foreach ($games as $game)
                @php
                    $rows = $game['rows'];
                    $best = $game['personal_best'];
                    $failed = $game['failed'];
                @endphp

                <div
                    x-show="activeTab === @js($game['slug'])"
                    x-cloak
                    id="{{ $panelPrefix }}{{ $game['slug'] }}"
                    class="scroll-mt-24"
                    role="tabpanel"
                    aria-labelledby="{{ $panelPrefix }}tab-{{ $game['slug'] }}"
                    data-rankings-game="{{ $game['slug'] }}"
                    data-rankings-rows="{{ count($rows) }}"
                >
                    <div class="dashboard-surface-body">
                        <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">{{ __($game['config']['label']) }}</h2>
                        <p class="mt-2 max-w-3xl text-sm leading-6 text-gray-600 dark:text-gray-400">{{ __('games.free_games.rankings.about_'.str_replace('-', '_', $game['slug'])) }}</p>

                        @if ($failed || $rows === [])
                            <div class="dashboard-empty-state">
                                <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                                    <x-menu.icon name="trophy" class="h-7 w-7 text-brand-500" aria-hidden="true" />
                                </div>
                                <p class="max-w-md text-sm text-gray-600 dark:text-gray-400">{{ $failed ? __('games.free_games.common.leaderboard_failed') : __('games.free_games.common.leaderboard_empty') }}</p>
                            </div>
                        @else
                            <div class="mt-4">
                                <table class="w-full table-fixed text-left text-sm">
                                    <thead class="border-b border-gray-100 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-gray-800 dark:text-gray-400">
                                        <tr>
                                            <th scope="col" class="{{ $cellClass }} w-14 sm:w-20">{{ __('games.free_games.rankings.rank') }}</th>
                                            <th scope="col" class="{{ $cellClass }}">{{ __('games.free_games.rankings.player') }}</th>
                                            <th scope="col" class="{{ $cellClass }} w-16 text-right sm:w-24">{{ __('games.free_games.common.score') }}</th>
                                            <th scope="col" class="{{ $cellClass }} hidden w-14 text-right sm:table-cell sm:w-24">{{ __('games.free_games.common.level') }}</th>
                                            <th scope="col" class="{{ $cellClass }} hidden w-14 text-right sm:table-cell sm:w-24">{{ __('games.free_games.common.time') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                        @foreach ($rows as $index => $row)
                                            @php $isOwn = $row['own']; @endphp
                                            <tr @class(['transition hover:bg-gray-50 dark:hover:bg-white/5', 'bg-brand-50/70 dark:bg-brand-500/10' => $isOwn]) @if ($isOwn) data-rankings-own aria-current="true" @endif>
                                                <td class="{{ $cellClass }} font-semibold tabular-nums text-gray-600 dark:text-gray-300">{{ $row['rank'] }}</td>
                                                <td class="{{ $cellClass }} text-gray-800 dark:text-white/90">
                                                    <div class="min-w-0 break-words">
                                                        {{ $displayName($row['username']) }}
                                                        @if ($isOwn)
                                                            <span class="ml-1 inline-flex rounded-full bg-brand-100 px-2 py-0.5 text-[11px] font-semibold text-brand-700 dark:bg-brand-500/20 dark:text-brand-300">{{ __('games.free_games.rankings.you') }}</span>
                                                        @endif
                                                    </div>
                                                </td>
                                                <td class="{{ $cellClass }} text-right font-semibold tabular-nums text-gray-800 dark:text-white/90">{{ $row['score'] }}</td>
                                                <td class="{{ $cellClass }} hidden text-right tabular-nums text-gray-600 sm:table-cell dark:text-gray-300">{{ $row['level'] }}</td>
                                                <td class="{{ $cellClass }} hidden text-right tabular-nums text-gray-600 sm:table-cell dark:text-gray-300">{{ __('games.free_games.rankings.seconds', ['count' => $row['time']]) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                    @if ($best !== null && ! collect($rows)->contains('own', true))
                                        <tfoot class="border-t-2 border-brand-200 dark:border-brand-500/30">
                                            <tr class="bg-brand-50/70 dark:bg-brand-500/10" data-rankings-pinned>
                                                <td class="{{ $cellClass }} font-semibold text-gray-600 dark:text-gray-300">—</td>
                                                <td class="{{ $cellClass }} text-gray-800 dark:text-white/90">
                                                    <div class="min-w-0 break-words">
                                                        {{ $displayName($best['username']) }}
                                                        <span class="ml-1 inline-flex rounded-full bg-brand-100 px-2 py-0.5 text-[11px] font-semibold text-brand-700 dark:bg-brand-500/20 dark:text-brand-300">{{ __('games.free_games.rankings.you') }}</span>
                                                    </div>
                                                </td>
                                                <td class="{{ $cellClass }} text-right font-semibold tabular-nums text-gray-800 dark:text-white/90">{{ $best['score'] }}</td>
                                                <td class="{{ $cellClass }} hidden text-right tabular-nums text-gray-600 sm:table-cell dark:text-gray-300">{{ $best['level'] }}</td>
                                                <td class="{{ $cellClass }} hidden text-right tabular-nums text-gray-600 sm:table-cell dark:text-gray-300">{{ __('games.free_games.rankings.seconds', ['count' => $best['time']]) }}</td>
                                            </tr>
                                        </tfoot>
                                    @endif
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            @endforeach
        </section>
    </div>
@endsection
