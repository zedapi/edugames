@php
    use App\Support\Localization;

    $panelPrefix = $panelPrefix ?? 'hub-panel-';
    $demoSets = $demoSets ?? collect();
    $showDemos = $demoSets->isNotEmpty() && $sets->onFirstPage();
    $filtersApplied = ($selectedGradeId ?? '') !== '' || ($selectedSubjectId ?? '') !== '' || ($selectedLanguage ?? '') !== '';
    $isMine = $panelScope !== 'public';
@endphp

@if (! $isMine)
    <div x-show="false" class="dashboard-surface-body" aria-hidden="true">
        <div class="grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
            @for ($i = 0; $i < 6; $i++)
                <div class="h-80 rounded-[10px] border border-gray-100 bg-gray-50 motion-safe:animate-pulse dark:border-gray-800 dark:bg-white/[0.03]"></div>
            @endfor
        </div>
    </div>
@endif

<div x-show="activeTab === @js($panelScope)" x-cloak id="{{ $panelPrefix }}{{ $panelScope }}" class="scroll-mt-24" role="tabpanel" aria-labelledby="{{ $panelPrefix }}tab-{{ $panelScope }}">
    @if ($showDemos || $sets->count() > 0)
        <div class="dashboard-surface-body">
            <div class="grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                @if ($showDemos)
                    @foreach ($demoSets as $demo)
                        @include('pages.games.partials.tug-demo-card', ['demo' => $demo])
                    @endforeach
                @endif

                @foreach ($sets as $set)
                    @include('pages.games.partials.hub-set-card', [
                        'set' => $set,
                        'gameKey' => $gameKey,
                        'playRouteName' => $playRouteName,
                        'playText' => $playText,
                        'panelScope' => $panelScope,
                        'countTransKey' => $countTransKey ?? 'games.questions_count',
                        'requiresAuthToPlay' => $requiresAuthToPlay ?? true,
                        'launchAttribute' => $launchAttribute ?? null,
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
                <x-menu.icon :name="$filtersApplied ? 'filter' : 'game'" class="h-7 w-7 text-brand-500" aria-hidden="true" />
            </div>
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">
                @if ($filtersApplied)
                    {{ __('games.empty_filtered_title') }}
                @else
                    {{ $isMine ? __('games.my_empty_title') : __('games.empty_title') }}
                @endif
            </h2>
            <p class="mt-2 max-w-md text-sm text-gray-600 dark:text-gray-400">
                @if ($filtersApplied)
                    {{ __('games.empty_filtered_text') }}
                @else
                    {{ $isMine ? __('games.my_empty_text') : __('games.empty_text') }}
                @endif
            </p>

            @if ($filtersApplied)
                <a
                    href="{{ url()->current() }}"
                    :href="tabUrl(@js(url()->current()))"
                    class="mt-5 inline-flex min-h-10 items-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5 dark:active:bg-white/10"
                >
                    <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                    {{ __('games.reset_filters') }}
                </a>
            @elseif ($isMine)
                @auth
                    <a
                        href="{{ $createUrl ?? Localization::path('/games/create?game='.$createGameKey) }}"
                        class="mt-5 inline-flex min-h-10 items-center gap-2 rounded-xl border border-brand-300 bg-white px-4 py-2.5 text-sm font-semibold text-brand-600 shadow-theme-xs transition hover:bg-brand-50 active:bg-brand-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 dark:border-brand-500/40 dark:bg-transparent dark:text-brand-300 dark:hover:bg-brand-500/10 dark:active:bg-brand-500/20"
                    >
                        <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                        {{ __('games.create_set_action') }}
                    </a>
                @endauth
            @endif
        </div>
    @endif
</div>
