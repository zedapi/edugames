<header
    class="app-header sticky top-0 z-[100010] flex w-full border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900 xl:z-99999 xl:border-b"
    x-data="{
        isApplicationMenuOpen: false,
        init() {
            this.$watch('$store.sidebar.isDesktop', (isDesktop) => {
                if (isDesktop) {
                    this.closeApplicationMenu();
                }
            });
        },
        toggleApplicationMenu() {
            this.isApplicationMenuOpen = !this.isApplicationMenuOpen;

            if (this.isApplicationMenuOpen) {
                this.$store.sidebar.setMobileOpen(false);
            }
        },
        closeApplicationMenu() {
            this.isApplicationMenuOpen = false;
        }
    }"
    @keydown.escape.window="$store.sidebar.setMobileOpen(false); closeApplicationMenu()"
    @click.away="closeApplicationMenu()">
    <div class="app-header__inner flex min-w-0 grow flex-col items-center justify-between xl:flex-row xl:px-6">
        <div
            class="app-header__main relative grid min-h-[80px] w-full min-w-0 grid-cols-[2.5rem_minmax(0,1fr)] items-center gap-2 border-b border-gray-200 px-3 py-2 pr-14 dark:border-gray-800 sm:gap-4 xl:flex xl:min-h-0 xl:flex-1 xl:justify-normal xl:border-b-0 xl:px-0 lg:py-3">

            <!-- Desktop Sidebar Toggle Button (visible on xl and up) -->
            <button
                class="hidden xl:flex items-center justify-center h-10 w-10 text-gray-500 border border-gray-200 rounded-lg dark:border-gray-800 dark:text-gray-400"
                :class="{ 'bg-gray-100 dark:bg-white/[0.03]': !$store.sidebar.isExpanded }"
                :aria-expanded="$store.sidebar.isExpanded.toString()"
                aria-controls="sidebar"
                @click="$store.sidebar.toggleExpanded()" aria-label="{{ __('navigation.toggle_sidebar') }}">
                <x-menu.icon name="menu" class="h-5 w-5" x-show="!$store.sidebar.isMobileOpen" aria-hidden="true" />
                <x-menu.icon name="x" class="h-5 w-5" x-show="$store.sidebar.isMobileOpen" aria-hidden="true" />
            </button>

            <!-- Mobile Menu Toggle Button (visible below xl) -->
            <button
                data-mobile-sidebar-toggle
                class="relative z-10 flex xl:hidden items-center justify-center h-10 w-10 text-gray-500 rounded-lg dark:text-gray-400"
                :class="{ 'bg-gray-100 dark:bg-white/[0.03]': $store.sidebar.isMobileOpen }"
                :aria-expanded="$store.sidebar.isMobileOpen.toString()"
                aria-controls="sidebar"
                @click="$store.sidebar.toggleMobileOpen()" aria-label="{{ __('navigation.toggle_mobile_menu') }}">
                <x-menu.icon name="menu" class="h-5 w-5" x-show="!$store.sidebar.isMobileOpen" aria-hidden="true" />
                <x-menu.icon name="x" class="h-5 w-5" x-show="$store.sidebar.isMobileOpen" aria-hidden="true" />
            </button>

            <!-- Logo (mobile only) -->
            <a href="{{ \App\Support\Localization::path('/') }}"
                class="pointer-events-auto absolute left-1/2 top-1/2 z-0 inline-flex min-h-10 min-w-0 -translate-x-1/2 -translate-y-1/2 items-center justify-center xl:hidden">
                <img width="3840" height="769" class="h-auto w-[clamp(194px,56vw,264px)] max-w-[calc(100vw-8rem)] dark:hidden" src="/images/logo/logo-b.svg" alt="EduGames.uz" />
                <img width="3840" height="769" class="hidden h-auto w-[clamp(194px,56vw,264px)] max-w-[calc(100vw-8rem)] dark:block" src="/images/logo/logo-w.svg" alt="EduGames.uz" />
            </a>

            <div class="app-header__search-slot app-header__search-slot--desktop hidden xl:block xl:min-w-0 xl:flex-1">
                <x-header.global-search id="global-search-desktop" />
            </div>

            <!-- Application Menu Toggle (mobile only) -->
            <button @click="toggleApplicationMenu()"
                class="absolute right-3 top-1/2 z-10 flex h-10 w-10 -translate-y-1/2 items-center justify-center rounded-lg text-gray-700 transition hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800 xl:hidden"
                :class="{ 'bg-gray-100 text-brand-600 ring-1 ring-brand-100 dark:bg-white/[0.05] dark:text-brand-300 dark:ring-brand-500/20': isApplicationMenuOpen }"
                :aria-expanded="isApplicationMenuOpen.toString()"
                aria-controls="app-header-utility-menu"
                aria-label="{{ __('navigation.toggle_mobile_menu') }}">
                <x-menu.icon name="dots-horizontal" class="h-5 w-5" aria-hidden="true" />
            </button>

        </div>

        <!-- Application Menu (mobile) and Right Side Actions (desktop) -->
        <div
            id="app-header-utility-menu"
            :class="isApplicationMenuOpen ? 'flex' : 'hidden xl:flex'"
            class="app-header__utility-menu absolute left-0 right-0 top-full z-[100020] min-w-0 items-center gap-2 border-b border-gray-200 bg-white px-3 py-3 shadow-theme-md dark:border-gray-800 dark:bg-gray-900 xl:static xl:left-auto xl:right-auto xl:top-auto xl:ml-4 xl:w-auto xl:shrink-0 xl:border-b-0 xl:bg-transparent xl:px-0 xl:py-0 xl:shadow-none"
        >
            <div class="app-header__utility-search min-w-0 flex-1 xl:hidden">
                <x-header.global-search id="global-search-mobile" />
            </div>

            <div class="app-header__utility-actions flex shrink-0 items-center gap-1.5 whitespace-nowrap sm:gap-2">
                <x-header.theme-dropdown />

                <x-header.language-dropdown :interface-only="\App\Support\Localization::isContentSetRoute()" />

                @auth
                    <x-header.notification-dropdown />
                @endauth
                <x-header.user-dropdown />
            </div>
        </div>
    </div>
</header>
