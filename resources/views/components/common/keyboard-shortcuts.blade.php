@php
    use App\Support\BlogSupport;
    use App\Support\Localization;
    use App\Support\AdminSupport;
    use App\Support\VideoLessonSupport;

    $items = [
        ['keys' => ['g', 'h'], 'label' => __('navigation.home'), 'href' => Localization::path('/'), 'icon' => 'home'],
    ];

    if (BlogSupport::isReady()) {
        $items[] = ['keys' => ['g', 'b'], 'label' => __('navigation.blog'), 'href' => Localization::path('/blog'), 'icon' => 'article'];
    }

    if (VideoLessonSupport::hasPublished()) {
        $items[] = ['keys' => ['g', 'v'], 'label' => __('navigation.videos'), 'href' => Localization::path('/videos'), 'icon' => 'play-circle'];
    }

    $items[] = ['keys' => ['g', 'p'], 'label' => __('navigation.pricing'), 'href' => Localization::path('/pricing'), 'icon' => 'credit-card'];

    if (auth()->check()) {
        $items[] = ['keys' => ['g', 'd'], 'label' => __('navigation.dashboard'), 'href' => Localization::path('/dashboard'), 'icon' => 'dashboard'];
        $items[] = ['keys' => ['g', 'u'], 'label' => __('navigation.profile'), 'href' => Localization::path('/profile'), 'icon' => 'user-profile'];
        $items[] = ['keys' => ['g', 'n'], 'label' => __('navigation.notifications'), 'href' => Localization::path('/notifications'), 'icon' => 'notification'];
        $items[] = ['keys' => ['g', 's'], 'label' => __('navigation.support'), 'href' => Localization::path('/support'), 'icon' => 'support'];

        if (auth()->user()?->hasAdminAccess()) {
            $items[] = [
                'keys' => ['g', 'a'],
                'label' => __('common.admin_panel'),
                'href' => AdminSupport::panelUrl(),
                'icon' => 'admin-panel',
            ];
        }
    }

    $config = [
        'items' => $items,
        'labels' => [
            'title' => __('shortcuts.title'),
            'subtitle' => __('shortcuts.subtitle'),
            'navigation' => __('shortcuts.navigation'),
            'help' => __('shortcuts.help'),
            'escape' => __('shortcuts.escape'),
            'close' => __('shortcuts.close'),
        ],
    ];
@endphp

<div
    x-data="keyboardShortcuts({{ \Illuminate\Support\Js::from($config) }})"
    x-on:keydown.window="handleKeydown($event)"
    x-on:app:close-modal.window="close()"
>
    <div
        x-show="open"
        class="fixed inset-0 z-[100120] flex items-center justify-center overflow-y-auto px-4 py-6 print:hidden"
        style="display: none;"
    >
        {{-- The dim sits on its own layer: fading the wrapper would fade the dialog with it,
             and the page behind showed through the panel for the length of the transition. --}}
        <div
            class="fixed inset-0 bg-gray-950/55 backdrop-blur-sm"
            aria-hidden="true"
            x-show="open"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
        ></div>

        <div
            x-ref="dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="keyboard-shortcuts-title"
            aria-describedby="keyboard-shortcuts-description"
            tabindex="-1"
            x-on:keydown.tab="trapFocus($event)"
            class="relative w-full max-w-xl rounded-2xl border border-gray-200 bg-white p-6 shadow-theme-xl outline-none dark:border-gray-800 dark:bg-gray-900 sm:p-7"
            {{-- Alpine hands x-transition to the x-show on the same element, so without
                 this the pair below never runs. The panel scales but never fades: the dim
                 carries the fade, and a panel at partial opacity shows the page through it. --}}
            x-show="open"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="scale-95"
            x-transition:enter-end="scale-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="scale-100"
            x-transition:leave-end="scale-95"
        >
            <div class="flex items-start justify-between gap-4">
                <div class="flex items-start gap-3">
                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-brand-50 text-brand-600 dark:bg-brand-500/10 dark:text-brand-300">
                        <x-menu.icon name="keyboard" class="h-5 w-5" />
                    </span>
                    <div>
                        <h2 id="keyboard-shortcuts-title" class="text-xl font-semibold text-gray-900 dark:text-white" x-text="labels.title"></h2>
                        <p id="keyboard-shortcuts-description" class="mt-1 text-sm leading-6 text-gray-500 dark:text-gray-400" x-text="labels.subtitle"></p>
                    </div>
                </div>

                <button
                    x-ref="closeButton"
                    type="button"
                    x-on:click="close()"
                    class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-gray-200 text-gray-500 transition hover:bg-gray-50 hover:text-gray-700 dark:border-gray-700 dark:text-gray-400 dark:hover:bg-white/[0.04]"
                    :aria-label="labels.close"
                >
                    <x-menu.icon name="x" class="h-5 w-5" />
                </button>
            </div>

            <div class="mt-6">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400" x-text="labels.navigation"></h3>
                <div class="mt-3 divide-y divide-gray-100 rounded-2xl border border-gray-200 dark:divide-gray-800 dark:border-gray-800">
                    <template x-for="item in items" :key="item.href + item.keys.join('')">
                        <button
                            type="button"
                            x-on:click="go(item)"
                            class="flex w-full items-center justify-between gap-4 px-4 py-3 text-left transition hover:bg-gray-50 dark:hover:bg-white/[0.03]"
                        >
                            <span class="flex min-w-0 items-center gap-3">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-50 text-gray-600 dark:bg-white/[0.04] dark:text-gray-300">
                                    <template x-if="item.icon === 'home'"><x-menu.icon name="home" class="h-4 w-4" /></template>
                                    <template x-if="item.icon === 'article'"><x-menu.icon name="article" class="h-4 w-4" /></template>
                                    <template x-if="item.icon === 'play-circle'"><x-menu.icon name="play-circle" class="h-4 w-4" /></template>
                                    <template x-if="item.icon === 'credit-card'"><x-menu.icon name="credit-card" class="h-4 w-4" /></template>
                                    <template x-if="item.icon === 'dashboard'"><x-menu.icon name="dashboard" class="h-4 w-4" /></template>
                                    <template x-if="item.icon === 'user-profile'"><x-menu.icon name="user-profile" class="h-4 w-4" /></template>
                                    <template x-if="item.icon === 'notification'"><x-menu.icon name="notification" class="h-4 w-4" /></template>
                                    <template x-if="item.icon === 'support'"><x-menu.icon name="support" class="h-4 w-4" /></template>
                                    <template x-if="item.icon === 'admin-panel'"><x-menu.icon name="admin-panel" class="h-4 w-4" /></template>
                                </span>
                                <span class="truncate text-sm font-medium text-gray-800 dark:text-white/90" x-text="item.label"></span>
                            </span>
                            <span class="flex shrink-0 items-center gap-1">
                                <template x-for="key in item.keys" :key="item.href + key">
                                    <kbd class="rounded-lg border border-gray-200 bg-gray-50 px-2 py-1 text-xs font-semibold uppercase text-gray-600 shadow-theme-xs dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-300" x-text="key"></kbd>
                                </template>
                            </span>
                        </button>
                    </template>
                </div>
            </div>

            <div class="mt-4 grid gap-2 sm:grid-cols-2">
                <div class="flex items-center justify-between rounded-2xl border border-gray-200 px-4 py-3 dark:border-gray-800">
                    <span class="text-sm text-gray-600 dark:text-gray-300" x-text="labels.help"></span>
                    <kbd class="rounded-lg border border-gray-200 bg-gray-50 px-2 py-1 text-xs font-semibold text-gray-600 shadow-theme-xs dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-300">?</kbd>
                </div>
                <div class="flex items-center justify-between rounded-2xl border border-gray-200 px-4 py-3 dark:border-gray-800">
                    <span class="text-sm text-gray-600 dark:text-gray-300" x-text="labels.escape"></span>
                    <kbd class="rounded-lg border border-gray-200 bg-gray-50 px-2 py-1 text-xs font-semibold text-gray-600 shadow-theme-xs dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-300">Esc</kbd>
                </div>
            </div>
        </div>
    </div>
</div>
