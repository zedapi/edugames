@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="game" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('games.hub_heading') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('games.games_hub_subtitle') }}</p>
                </div>
            </div>

            @if (($ownedGamesCount ?? 0) > 0)
                <div class="px-5 pt-5 sm:px-6">
                    <a
                        href="{{ route('games.mine', ['locale' => app()->getLocale()]) }}"
                        class="flex flex-col gap-2 rounded-2xl border border-brand-100 bg-brand-50/70 px-4 py-3 text-sm transition hover:border-brand-200 hover:bg-brand-50 dark:border-brand-500/20 dark:bg-brand-500/10 dark:hover:border-brand-500/30 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <span class="inline-flex items-center gap-2 font-medium text-gray-800 dark:text-gray-100">
                            <x-menu.icon name="folder" class="h-5 w-5 shrink-0 text-brand-500" />
                            {{ trans_choice('games.my_games.owned_count', $ownedGamesCount, ['count' => $ownedGamesCount]) }}
                        </span>
                        <span class="inline-flex items-center gap-1.5 font-semibold text-brand-600 dark:text-brand-300">
                            {{ __('navigation.my_games') }}
                            <x-menu.icon name="arrow-right" class="h-4 w-4" />
                        </span>
                    </a>
                </div>
            @endif

            <div class="px-5 pt-5 sm:px-6">
                <a
                    href="{{ \App\Support\Localization::path('/games/ratings') }}"
                    class="flex items-center justify-between gap-2 rounded-2xl border border-gray-200 bg-white px-4 py-3 text-sm font-semibold text-gray-800 transition hover:border-brand-200 hover:bg-brand-50/70 dark:border-gray-800 dark:bg-transparent dark:text-gray-100 dark:hover:border-brand-500/30"
                    data-rankings-link
                >
                    <span class="inline-flex min-w-0 items-center gap-2">
                        <x-menu.icon name="trophy" class="h-5 w-5 shrink-0 text-brand-500" aria-hidden="true" />
                        <span class="min-w-0 break-words">{{ __('games.free_games.rankings.page_title') }}</span>
                    </span>
                    <x-menu.icon name="arrow-right" class="h-4 w-4 shrink-0 text-brand-500" aria-hidden="true" />
                </a>
            </div>

            <div class="dashboard-surface-body">
                <div class="grid w-full gap-6 [grid-template-columns:repeat(auto-fit,minmax(min(100%,280px),1fr))]">
                    @foreach ($games as $game)
                        <article class="group relative flex h-full flex-col overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-1 hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30">
                            <a href="{{ $game['url'] }}" class="absolute inset-0 z-0 rounded-[10px]" aria-label="{{ $game['label'] }}"></a>

                            <div class="relative z-10 pointer-events-none">
                                <div class="aspect-[4/3] w-full overflow-hidden bg-gray-50 dark:bg-gray-900">
                                    <img
                                        src="{{ $game['image'] }}"
                                        alt="{{ $game['label'] }}"
                                        class="h-full w-full object-cover"
                                        loading="lazy"
                                    >
                                </div>
                            </div>

                            <div class="relative z-10 flex flex-1 flex-col p-5 pointer-events-none">
                                @unless ($game['guest_playable'])
                                    <div class="mb-3 flex flex-wrap gap-2">
                                        <span
                                            data-game-access-badge="sign-in"
                                            class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-[11px] font-semibold text-gray-600 ring-1 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700"
                                        >
                                            <x-menu.icon name="lock" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                            <span class="whitespace-nowrap">{{ __('games.hub_badges.sign_in_to_host') }}</span>
                                        </span>
                                    </div>
                                @endunless
                                <h2 class="text-2xl font-semibold tracking-tight text-gray-900 dark:text-white/90">{{ $game['label'] }}</h2>
                                <p class="mt-3 line-clamp-3 min-w-0 break-words text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $game['description'] }}</p>

                                <a
                                    href="{{ $game['url'] }}"
                                    class="pointer-events-auto relative z-20 mt-auto inline-flex w-full items-center justify-center gap-2 rounded-2xl bg-brand-500 px-4 py-3 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600"
                                >
                                    <x-menu.icon name="play-circle" class="h-4 w-4" />
                                    {{ __('games.start_game') }}
                                </a>
                            </div>
                        </article>
                    @endforeach
                </div>

                <section class="games-hub-intro mt-8 rounded-2xl border border-gray-100 bg-gray-50/70 p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                    <div class="flex items-start gap-2">
                        <x-menu.icon name="question-circle" class="mt-0.5 h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
                        <h2 class="min-w-0 text-base font-semibold text-gray-900 dark:text-white/90">{{ __('games.hub_intro.definition_title') }}</h2>
                    </div>

                    <div class="games-hub-intro__copy mt-3 w-full min-w-0 break-words text-sm leading-7 text-gray-500 dark:text-gray-400">
                        <p>{{ __('games.hub_intro.definition') }}</p>
                    </div>

                    <div class="mt-6 flex items-start gap-2">
                        <x-menu.icon name="info" class="mt-0.5 h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
                        <h2 class="min-w-0 text-base font-semibold text-gray-900 dark:text-white/90">{{ __('games.hub_intro.title') }}</h2>
                    </div>

                    <div class="games-hub-intro__copy mt-3 w-full min-w-0 space-y-3 break-words text-sm leading-7 text-gray-500 dark:text-gray-400">
                        <p>{{ __('games.hub_intro.formats') }}</p>
                        <p>{{ __('games.hub_intro.lesson') }}</p>
                        <p>{{ __('games.hub_intro.home') }}</p>
                    </div>
                </section>

                <section class="games-hub-faq mt-6 rounded-2xl border border-gray-100 bg-gray-50/70 p-4 dark:border-gray-800 dark:bg-white/[0.02]" aria-labelledby="games-hub-faq-title">
                    <div class="flex items-start gap-2">
                        <x-menu.icon name="support" class="mt-0.5 h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
                        <h2 id="games-hub-faq-title" class="min-w-0 text-base font-semibold text-gray-900 dark:text-white/90">{{ __('games.hub_faq.title') }}</h2>
                    </div>

                    <div class="mt-3">
                        @include('pages.games.partials.faq-list', ['items' => $faqItems])
                    </div>
                </section>
            </div>
        </section>
    </div>
@endsection
