@php
    use App\Support\Localization;

    $createGameKey = $createGameKey ?? null;
    $secondaryActions = $secondaryActions ?? [];

    if (auth()->check() && ! isset($createUrl) && $createGameKey) {
        $createUrl = Localization::path('/games/create?game='.$createGameKey);
        $createGate = app(\App\Services\Games\GameSetQuota::class)->creationGate(
            auth()->user(),
            app(\App\Services\Games\GameContentService::class)->normalizeGameKey($createGameKey),
            false,
        );
    }

    $tabParam = $tabParam ?? 'tab';
    $publicTab = $publicTab ?? 'public';
    $mineTab = $mineTab ?? 'me';
    $panelPrefix = $panelPrefix ?? 'hub-panel-';

    $tabs = [
        ['key' => $publicTab, 'label' => __('games.public_label'), 'icon' => 'shield-check'],
    ];

    if ($canViewPrivateTab) {
        $tabs[] = ['key' => $mineTab, 'label' => __('games.my_sets'), 'icon' => 'user-profile'];
    }

@endphp

<div class="dashboard-header-bar">
    @include('pages.games.partials.hub-header', [
        'title' => $title,
        'description' => $description,
    ])

    <x-ui.tabs
        :items="$tabs"
        :aria-label="__('games.collection_tabs_label')"
        :panel-prefix="$panelPrefix"
        :initial="$currentTab ?? $publicTab"
    />

    @auth
        @if (isset($createUrl, $createGate))
            <div class="dashboard-page-actions">
                @include('pages.games.partials.hub-create-action', [
                    'createUrl' => $createUrl,
                    'createLabel' => __('games.create_set_action'),
                    'createGate' => $createGate,
                    'createClass' => '',
                ])
            </div>
        @endif
    @endauth
</div>

@auth
    @if ($secondaryActions !== [])
        {{-- Secondary routes sit after the primary create control, never above it. --}}
        <div class="mt-2 grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:justify-end">
            @foreach ($secondaryActions as $action)
                <a
                    href="{{ $action['url'] }}"
                    class="inline-flex min-h-10 min-w-0 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 active:bg-gray-100 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5 dark:active:bg-white/10 sm:px-4"
                >
                    <x-menu.icon :name="$action['icon']" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    <span class="text-center leading-tight">{{ $action['label'] }}</span>
                </a>
            @endforeach
        </div>
    @endif
@endauth

{{-- Three controls, the actions row and the applied chips filled a phone screen and
     pushed the first set card below the fold. The block collapses under its own button
     there and stays open from 640px up, the way the library filters do. --}}
@include('pages.games.partials.hub-filters')
