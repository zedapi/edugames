@php
    use App\Support\Localization;

    $createGameKey = $createGameKey ?? null;
    $secondaryActions = $secondaryActions ?? [];
    // A hub whose create route carries no content-set quota passes `createUrl`
    // alone, and a null gate reads as allowed.
    $createGate = $createGate ?? null;
    $headerIcon = $headerIcon ?? 'game';
    // A second-level page passes its own hub so the trail names the screen it came from.
    $parentCrumb = $parentCrumb ?? null;
    $createLabel = $createLabel ?? __('games.create_set_action');
@endphp

<div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
    <div class="dashboard-page-header">
        <div class="dashboard-page-heading">
            <span class="dashboard-page-icon">
                <x-menu.icon :name="$headerIcon" class="h-6 w-6" aria-hidden="true" />
            </span>
            <div class="dashboard-page-copy">
                <nav aria-label="{{ __('games.breadcrumb_label') }}">
                    <ol class="flex min-w-0 items-center gap-1.5 text-xs font-medium text-gray-500 dark:text-gray-400">
                        <li class="shrink-0">
                            <a
                                href="{{ Localization::path('/games') }}"
                                class="inline-flex min-h-10 min-w-10 items-center rounded-lg transition hover:text-brand-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 dark:hover:text-brand-300"
                            >
                                {{ __('games.page_title') }}
                            </a>
                        </li>
                        @if ($parentCrumb)
                            <li class="flex min-w-0 items-center gap-1.5">
                                <x-menu.icon name="chevron-right" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                <a
                                    href="{{ $parentCrumb['url'] }}"
                                    class="inline-flex min-h-10 min-w-0 items-center truncate rounded-lg transition hover:text-brand-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 dark:hover:text-brand-300"
                                >
                                    {{ $parentCrumb['label'] }}
                                </a>
                            </li>
                        @endif
                        <li class="flex min-w-0 items-center gap-1.5">
                            <x-menu.icon name="chevron-right" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            <span class="truncate" aria-current="page">{{ $title }}</span>
                        </li>
                    </ol>
                </nav>
                <h1 class="dashboard-page-title mt-1.5">{{ $title }}</h1>
            </div>
        </div>
        @if ($description)
            <p class="dashboard-page-subtitle line-clamp-2">{{ $description }}</p>
        @endif
    </div>

    @auth
        @php
            if (! isset($createUrl) && $createGameKey) {
                $createUrl = Localization::path('/games/create?game='.$createGameKey);
                $createGate = app(\App\Services\Games\GameSetQuota::class)->creationGate(
                    auth()->user(),
                    app(\App\Services\Games\GameContentService::class)->normalizeGameKey($createGameKey),
                    false,
                );
            }
        @endphp

        @if (isset($createUrl) || $secondaryActions !== [])
            <div class="flex shrink-0 flex-col gap-2 sm:items-end">
                @if (isset($createUrl))
                    @include('pages.games.partials.hub-create-action', [
                        'createUrl' => $createUrl,
                        'createLabel' => $createLabel,
                        'createGate' => $createGate,
                        'createClass' => 'sm:mt-1',
                    ])
                @endif

                @if ($secondaryActions !== [])
                    <div class="grid gap-2 {{ count($secondaryActions) > 1 ? 'grid-cols-2' : 'grid-cols-1' }} sm:flex sm:flex-wrap sm:justify-end">
                        @foreach ($secondaryActions as $action)
                            <a
                                href="{{ $action['url'] }}"
                                class="inline-flex min-h-10 min-w-0 items-center justify-center gap-2 rounded-xl border border-transparent px-3 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 active:bg-gray-200 dark:text-gray-300 dark:hover:bg-white/5 dark:active:bg-white/10 sm:px-4"
                            >
                                <x-menu.icon :name="$action['icon']" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="text-center leading-tight">{{ $action['label'] }}</span>
                            </a>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif
    @endauth
</div>
