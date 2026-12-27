<header
    class="app-header sticky top-0 z-[100010] flex w-full border-b border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900 xl:z-99999"
    x-data="headerSearchLayer()"
    :class="{ 'max-md:z-[100115]': searchOpen }"
    @keydown.escape.window="$store.sidebar.setMobileOpen(false); closeSearch(true)"
    @pointerdown.window.capture="pressBeganInside = $root.contains($event.target)"
    @pointerup.outside="closeFromOutsidePress()"
    @resize.window="releaseSearchWhenWide()"
    @pageshow.window="$event.persisted && closeSearch()">
    <div class="app-header__inner relative flex min-w-0 grow items-center gap-1 px-2 py-2 2xsm:gap-2 2xsm:px-3 sm:gap-3 xl:gap-4 xl:px-6">
        <div class="app-header__main flex min-h-16 min-w-0 flex-1 items-center gap-1 2xsm:gap-2 sm:gap-3 xl:min-h-0 xl:gap-4">

            <button
                class="hidden xl:flex items-center justify-center h-10 w-10 shrink-0 text-gray-500 border border-gray-200 rounded-lg dark:border-gray-800 dark:text-gray-400"
                :class="{ 'bg-gray-100 dark:bg-white/[0.03]': !$store.sidebar.isExpanded }"
                :aria-expanded="$store.sidebar.isExpanded.toString()"
                aria-controls="sidebar"
                @click="$store.sidebar.toggleExpanded()" aria-label="{{ __('navigation.toggle_sidebar') }}">
                <x-menu.icon name="menu" class="h-5 w-5" x-show="!$store.sidebar.isMobileOpen" aria-hidden="true" />
                <x-menu.icon name="x" class="h-5 w-5" x-show="$store.sidebar.isMobileOpen" aria-hidden="true" />
            </button>

            <button
                data-mobile-sidebar-toggle
                class="relative z-10 flex xl:hidden items-center justify-center h-10 w-10 shrink-0 text-gray-500 rounded-lg dark:text-gray-400"
                :class="{ 'bg-gray-100 dark:bg-white/[0.03]': $store.sidebar.isMobileOpen }"
                :aria-expanded="$store.sidebar.isMobileOpen.toString()"
                :inert="searchOpen"
                aria-controls="sidebar"
                @click="$store.sidebar.toggleMobileOpen()" aria-label="{{ __('navigation.toggle_mobile_menu') }}">
                <x-menu.icon name="menu" class="h-5 w-5" x-show="!$store.sidebar.isMobileOpen" aria-hidden="true" />
                <x-menu.icon name="x" class="h-5 w-5" x-show="$store.sidebar.isMobileOpen" aria-hidden="true" />
            </button>

            <a href="{{ \App\Support\Localization::path('/') }}"
                :inert="searchOpen"
                class="app-header__logo inline-flex min-h-10 shrink-0 items-center xl:hidden">
                <span class="inline-flex md:hidden">
                    <img width="1024" height="1024" class="h-9 w-9 dark:hidden" src="/images/logo/icon-b.svg" alt="EduGames.uz" />
                    <img width="1024" height="1024" class="hidden h-9 w-9 dark:block" src="/images/logo/icon-w.svg" alt="EduGames.uz" />
                </span>
                <span class="hidden md:inline-flex xl:hidden">
                    <img width="3840" height="769" class="h-auto w-[clamp(180px,30vw,240px)] dark:hidden" src="/images/logo/logo-b.svg" alt="EduGames.uz" />
                    <img width="3840" height="769" class="hidden h-auto w-[clamp(180px,30vw,240px)] dark:block" src="/images/logo/logo-w.svg" alt="EduGames.uz" />
                </span>
            </a>

            <div
                id="app-header-search"
                x-ref="searchSlot"
                @click="closeAfterSearchLink($event)"
                @focusout="closeWhenFocusLeavesSearch($event)"
                class="app-header__search-slot app-header__search-slot--desktop hidden min-w-0 flex-1 items-center px-2 max-md:absolute max-md:inset-0 max-md:z-20 max-md:bg-white max-md:data-open:flex max-md:dark:bg-gray-900 2xsm:px-3 md:block md:px-0">
                <div class="relative flex min-w-0 flex-1 items-center gap-2">
                    <x-header.global-search id="global-search-desktop" />

                    <button
                        type="button"
                        @click="closeSearch(true)"
                        class="app-header__search-close inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-700 transition hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800 md:hidden"
                        aria-label="{{ __('navigation.close') }}">
                        <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <a href="{{ route('search.index', ['locale' => app()->getLocale()]) }}"
                x-ref="searchLink"
                @click="openSearch($event)"
                :aria-expanded="searchOpen.toString()"
                aria-controls="app-header-search"
                class="app-header__search-link relative ml-auto inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-gray-700 transition hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800 after:absolute after:-inset-y-0.5 after:-left-1 after:right-0 md:hidden"
                aria-label="{{ __('search.label') }}">
                <x-menu.icon name="search" class="h-5 w-5" aria-hidden="true" />
            </a>
        </div>

        <div :inert="searchOpen" class="app-header__utility-actions flex shrink-0 items-center gap-1.5 whitespace-nowrap sm:gap-2">
            <x-header.theme-dropdown />

            <x-header.language-dropdown :interface-only="\App\Support\Localization::isContentSetRoute()" />

            @auth
                <x-header.notification-dropdown />
            @endauth
            <x-header.user-dropdown />
        </div>
    </div>
</header>
