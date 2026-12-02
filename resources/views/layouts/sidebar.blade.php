
@php
    use App\Enums\SubscriptionStatus;
    use App\Helpers\MenuHelper;
    use App\Services\Billing\FreeSubscriptionService;
    $menuGroups = MenuHelper::getMenuGroups();
    $sidebarUser = auth()->user();
    $sidebarActiveSubscription = $sidebarUser?->loadMissing('activeSubscription.plan')->activeSubscription;
    $sidebarLatestSubscription = $sidebarActiveSubscription
        ?: $sidebarUser?->subscriptions()->with('plan')->latest('id')->first();
    $sidebarSubscription = $sidebarActiveSubscription ?: $sidebarLatestSubscription;
    $sidebarSubscriptionOpenEnded = $sidebarSubscription?->plan?->code === FreeSubscriptionService::PLAN_CODE
        && in_array($sidebarSubscription->statusValue(), SubscriptionStatus::accessGrantingValues(), true);
    $sidebarChainRows = $sidebarActiveSubscription && ! $sidebarSubscriptionOpenEnded
        ? \App\Services\Billing\SubscriptionQueue::displayRows((int) $sidebarUser->getKey())
        : collect();
    $sidebarRuns = $sidebarActiveSubscription && ! $sidebarSubscriptionOpenEnded
        ? \App\Services\Billing\SubscriptionQueue::planRuns($sidebarActiveSubscription, $sidebarChainRows)
        : [];
    $sidebarNextRun = $sidebarRuns[1] ?? null;
    $sidebarPlanChanges = $sidebarNextRun !== null;
    $sidebarCoverageEnd = $sidebarRuns === [] ? null : end($sidebarRuns)['ends_at'];
    $sidebarSubscriptionEnds = $sidebarSubscriptionOpenEnded
        ? null
        : ($sidebarRuns !== []
            ? $sidebarRuns[0]['ends_at']
            : ($sidebarSubscription?->current_period_ends_at ?? $sidebarSubscription?->ends_at));
    $sidebarSubscriptionSignedDays = $sidebarSubscriptionEnds
        ? (int) now()->startOfDay()->diffInDays($sidebarSubscriptionEnds->copy()->startOfDay(), false)
        : null;
    $sidebarSubscriptionDays = $sidebarSubscriptionSignedDays !== null
        ? max(0, $sidebarSubscriptionSignedDays)
        : null;
    $sidebarSubscriptionExpired = $sidebarSubscription
        && ! $sidebarActiveSubscription
        && (($sidebarSubscriptionEnds && $sidebarSubscriptionEnds->isPast())
            || $sidebarSubscription->hasStatus(SubscriptionStatus::Expired)
            || $sidebarSubscription->hasStatus(SubscriptionStatus::Cancelled));
    $sidebarReminders = app(\App\Services\Billing\SubscriptionReminderService::class);
    $sidebarRenewsLocally = $sidebarActiveSubscription && $sidebarReminders->renewsLocally($sidebarActiveSubscription);
    $sidebarSubscriptionEndingSoon = ! $sidebarSubscriptionExpired
        && $sidebarSubscriptionDays !== null
        && $sidebarSubscriptionDays <= 5
        && ! ($sidebarActiveSubscription && ($sidebarRenewsLocally
            || $sidebarReminders->coverageContinues($sidebarActiveSubscription, $sidebarChainRows, beyondReminderWindow: true)));
    // The dunning window: the plan is live, but the date below is the provider's next
    // retry rather than a period the subscriber has paid for, so the day count would
    // read as remaining access and the card must name the failure instead.
    $sidebarSubscriptionLapsed = $sidebarActiveSubscription && $sidebarSubscriptionEnds && $sidebarSubscriptionEnds->isPast();
    $sidebarRenewalHeld = $sidebarActiveSubscription
        && ($sidebarSubscriptionLapsed || $sidebarActiveSubscription->hasStatus(SubscriptionStatus::PastDue))
        && $sidebarReminders->currentRenewalIntent($sidebarActiveSubscription) !== null;
    $sidebarSubscriptionPastDue = $sidebarActiveSubscription
        && ($sidebarActiveSubscription->hasStatus(SubscriptionStatus::PastDue)
            || ($sidebarSubscriptionLapsed && ($sidebarRenewalHeld || $sidebarRenewsLocally)));
    $sidebarSubscriptionDateHidden = $sidebarSubscriptionLapsed;
    $sidebarSubscriptionWarning = ! $sidebarSubscriptionExpired
        && ($sidebarSubscriptionPastDue || $sidebarSubscriptionEndingSoon);
    $sidebarShouldRenew = $sidebarSubscriptionExpired || $sidebarSubscriptionWarning;
    $sidebarSubscriptionDateKey = match (true) {
        $sidebarSubscriptionExpired => 'billing.expired_on',
        $sidebarSubscriptionPastDue => 'billing.subscription.renews_on',
        default => 'billing.active_until',
    };
    $sidebarSubscriptionCtaKey = match (true) {
        $sidebarSubscriptionExpired => 'billing.purchase_title',
        $sidebarRenewalHeld => 'billing.view_payments',
        $sidebarSubscriptionPastDue => 'billing.fix_payment',
        default => 'billing.renew_subscription',
    };
    $sidebarSubscriptionCtaUrl = match (true) {
        $sidebarRenewalHeld => \App\Support\Localization::path('/payments'),
        $sidebarSubscriptionPastDue => \App\Support\Localization::path('/payments').'#auto',
        default => \App\Support\Localization::path('/pricing'),
    };

    // Get current path
    $currentPath = request()->path();
    $normalizedCurrentPath = '/' . trim($currentPath, '/');
    $normalizedCurrentPath = $normalizedCurrentPath === '/' ? '/' : rtrim($normalizedCurrentPath, '/');
    $normalizeMenuPath = static function (string $path): string {
        $normalized = '/' . trim($path, '/');

        return $normalized === '/' ? '/' : rtrim($normalized, '/');
    };
    $isCurrentPath = static fn (string $path): bool => $normalizeMenuPath($path) === $normalizedCurrentPath;
    $isActivePath = static function (string $path, array $activePaths = [], array $excludePaths = []) use ($normalizeMenuPath, $normalizedCurrentPath): bool {
        if ($normalizeMenuPath($path) === $normalizedCurrentPath) {
            return true;
        }

        foreach ($excludePaths as $excluded) {
            $normalized = $normalizeMenuPath((string) $excluded);

            if ($normalizedCurrentPath === $normalized || str_starts_with($normalizedCurrentPath, $normalized . '/')) {
                return false;
            }
        }

        foreach ($activePaths as $candidate) {
            $normalized = $normalizeMenuPath((string) $candidate);

            if ($normalized === '/') {
                if ($normalizedCurrentPath === '/') {
                    return true;
                }

                continue;
            }

            if ($normalizedCurrentPath === $normalized || str_starts_with($normalizedCurrentPath, $normalized . '/')) {
                return true;
            }
        }

        return false;
    };
    $activeSubmenuState = [];

    foreach ($menuGroups as $groupIndex => $menuGroup) {
        foreach ($menuGroup['items'] as $itemIndex => $item) {
            if (! isset($item['subItems'])) {
                continue;
            }

            foreach ($item['subItems'] as $subItem) {
                if ($isActivePath($subItem['path'], $subItem['active_paths'] ?? [])) {
                    $activeSubmenuState["{$groupIndex}-{$itemIndex}"] = true;
                    break;
                }
            }
        }
    }
@endphp

<aside id="sidebar"
    class="app-sidebar fixed left-0 top-0 z-[100030] mt-0 flex h-dvh w-[min(var(--sidebar-width-expanded),calc(100vw-2rem))] -translate-x-full flex-col border-r border-gray-200 bg-white px-5 text-gray-900 shadow-theme-xl transition-all duration-300 ease-in-out dark:border-gray-800 dark:bg-gray-900 xl:z-99999 xl:h-screen xl:translate-x-0 xl:shadow-none"
    x-data="{
        openSubmenus: @js($activeSubmenuState),
        init() {
            this.$nextTick(() => this.queueActiveScroll());
            this.$watch('$store.sidebar.isMobileOpen', (value) => {
                if (value) {
                    this.queueActiveScroll();
                    this.$nextTick(() => {
                        requestAnimationFrame(() => this.$refs.mobileClose?.focus({ preventScroll: true }));
                    });
                }
            });
        },
        queueActiveScroll() {
            if (!this.shouldScrollActiveItem()) {
                return;
            }

            this.$nextTick(() => {
                requestAnimationFrame(() => this.scrollActiveIntoView());
            });
        },
        shouldScrollActiveItem() {
            return Boolean(
                this.$store.sidebar.isMobileOpen
                || (this.$store.sidebar.isDesktop && this.$store.sidebar.isExpanded)
            );
        },
        visibleActiveMenuItem(nav) {
            const currentItem = nav.querySelector('[data-sidebar-current=\'true\']');
            if (currentItem && currentItem.getClientRects().length > 0) {
                return currentItem;
            }

            const activeItems = Array.from(nav.querySelectorAll('[data-sidebar-active=\'true\']'))
                .filter((item) => item.getClientRects().length > 0);

            return activeItems.length > 0 ? activeItems[activeItems.length - 1] : null;
        },
        scrollActiveIntoView() {
            const nav = this.$refs.nav;
            if (!nav || !this.shouldScrollActiveItem() || nav.scrollHeight <= nav.clientHeight) {
                return;
            }

            const activeItem = this.visibleActiveMenuItem(nav);
            if (!activeItem) {
                return;
            }

            const navRect = nav.getBoundingClientRect();
            const itemRect = activeItem.getBoundingClientRect();
            const viewportPadding = Math.min(32, Math.max(12, nav.clientHeight * 0.08));
            const visibleTop = navRect.top + viewportPadding;
            const visibleBottom = navRect.bottom - viewportPadding;

            if (itemRect.top >= visibleTop && itemRect.bottom <= visibleBottom) {
                return;
            }

            const targetTop = itemRect.bottom > visibleBottom
                ? nav.scrollTop + (itemRect.top - navRect.top) - Math.max(0, (nav.clientHeight - itemRect.height) / 2)
                : nav.scrollTop + (itemRect.top - navRect.top) - viewportPadding;
            const maxTop = Math.max(0, nav.scrollHeight - nav.clientHeight);
            const nextTop = Math.max(0, Math.min(Math.round(targetTop), maxTop));

            if (Math.abs(nav.scrollTop - nextTop) < 4) {
                return;
            }

            nav.scrollTop = nextTop;
        },
        toggleSubmenu(groupIndex, itemIndex) {
            const key = groupIndex + '-' + itemIndex;
            const newState = !this.openSubmenus[key];

            // Close all other submenus when opening a new one
            if (newState) {
                this.openSubmenus = {};
            }

            this.openSubmenus[key] = newState;
            if (newState) {
                this.queueActiveScroll();
            }
        },
        isSubmenuOpen(groupIndex, itemIndex) {
            const key = groupIndex + '-' + itemIndex;
            return this.openSubmenus[key] || false;
        },
        normalizePath(path) {
            const normalized = '/' + String(path || '').replace(/^\/+|\/+$/g, '');
            return normalized === '/' ? '/' : normalized.replace(/\/+$/g, '');
        },
        isActive(path, activePaths = [], excludePaths = []) {
            const current = this.normalizePath(window.location.pathname);
            if (current === this.normalizePath(path)) {
                return true;
            }

            const excluded = excludePaths.some((candidate) => {
                const normalized = this.normalizePath(candidate);

                return current === normalized || current.startsWith(normalized + '/');
            });

            if (excluded) {
                return false;
            }

            return activePaths.some((candidate) => {
                const normalized = this.normalizePath(candidate);

                if (normalized === '/') {
                    return current === '/';
                }

                return current === normalized || current.startsWith(normalized + '/');
            });
        }
    }"
    :aria-hidden="(!$store.sidebar.isDesktop && !$store.sidebar.isMobileOpen).toString()"
    :inert="!$store.sidebar.isDesktop && !$store.sidebar.isMobileOpen"
    :class="{
        'w-[min(var(--sidebar-width-expanded),calc(100vw-2rem))]': !$store.sidebar.isDesktop || $store.sidebar.isExpanded,
        'w-[var(--sidebar-width-collapsed)]': $store.sidebar.isDesktop && !$store.sidebar.isExpanded,
        'translate-x-0': $store.sidebar.isMobileOpen,
        '-translate-x-full xl:translate-x-0': !$store.sidebar.isMobileOpen
    }"
    @click="if (!$store.sidebar.isDesktop && $event.target.closest('a')) $store.sidebar.setMobileOpen(false)">
    <!-- Logo Section -->
    <div class="flex min-h-20 items-center justify-between gap-3 pb-4 pt-[max(1rem,env(safe-area-inset-top))] xl:justify-center xl:pb-6 xl:pt-5">
        <a href="{{ \App\Support\Localization::path('/') }}" class="inline-flex min-h-10 min-w-0 flex-1 items-center justify-center xl:w-full">
            <img x-show="$store.sidebar.isExpanded || $store.sidebar.isMobileOpen"
                width="3840" height="769" class="h-auto w-[clamp(202px,68vw,238px)] dark:hidden" src="/images/logo/logo-b.svg" alt="EduGames.uz" />
            <img x-show="$store.sidebar.isExpanded || $store.sidebar.isMobileOpen"
                width="3840" height="769" class="hidden h-auto w-[clamp(202px,68vw,238px)] dark:block" src="/images/logo/logo-w.svg" alt="EduGames.uz" />
            <img x-show="!$store.sidebar.isExpanded && !$store.sidebar.isMobileOpen"
                class="h-auto w-[clamp(38px,3.4vw,48px)] dark:hidden" src="/images/logo/icon-b.svg" alt="EduGames.uz" width="48" height="48" />
            <img x-show="!$store.sidebar.isExpanded && !$store.sidebar.isMobileOpen"
                class="hidden h-auto w-[clamp(38px,3.4vw,48px)] dark:block" src="/images/logo/icon-w.svg" alt="EduGames.uz" width="48" height="48" />

        </a>
        <button
            x-ref="mobileClose"
            type="button"
            @click.stop="$store.sidebar.setMobileOpen(false)"
            class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-500 transition hover:bg-gray-50 hover:text-gray-700 focus:outline-none focus:ring-4 focus:ring-brand-500/10 dark:border-gray-700 dark:text-gray-400 dark:hover:bg-white/[0.05] dark:hover:text-white xl:hidden"
            aria-label="{{ __('navigation.close') }}"
        >
            <x-menu.icon name="x" class="h-5 w-5" />
        </button>
    </div>

    <!-- Navigation Menu -->
    <div class="flex min-h-0 flex-1 flex-col overflow-hidden duration-300 ease-linear">
        <nav x-ref="nav" class="app-sidebar-nav custom-scrollbar min-h-0 flex-1 overflow-y-auto pt-5 pr-1 xl:pt-0">
            <div class="flex flex-col gap-5">
                @foreach ($menuGroups as $groupIndex => $menuGroup)
                    <div class="sidebar-menu-group" role="group" aria-label="{{ $menuGroup['title'] }}">
                        <!-- Menu Group Title -->
                        <div class="sidebar-menu-group-title" aria-hidden="true"
                            :class="(!$store.sidebar.isExpanded && !$store.sidebar.isMobileOpen) ?
                            'lg:justify-center' : 'justify-start'">
                            <template
                                x-if="$store.sidebar.isExpanded || $store.sidebar.isMobileOpen">
                                <span>{{ $menuGroup['title'] }}</span>
                            </template>
                            <template x-if="!$store.sidebar.isExpanded && !$store.sidebar.isMobileOpen">
                                <x-menu.icon name="dots-horizontal" aria-hidden="true" />
                            </template>
                        </div>

                        <!-- Menu Items -->
                        <ul class="sidebar-menu-list">
                            @foreach ($menuGroup['items'] as $itemIndex => $item)
                                <li>
                                    @if (isset($item['subItems']))
                                        @php
                                            $submenuActive = collect($item['subItems'])->contains(
                                                fn (array $subItem): bool => $isActivePath($subItem['path'], $subItem['active_paths'] ?? []),
                                            );
                                        @endphp
                                        <!-- Menu Item with Submenu -->
                                        <button @click="toggleSubmenu({{ $groupIndex }}, {{ $itemIndex }})"
                                            class="menu-item group w-full"
                                            data-sidebar-active="{{ $submenuActive ? 'true' : 'false' }}"
                                            :class="[
                                                isSubmenuOpen({{ $groupIndex }}, {{ $itemIndex }}) ?
                                                'menu-item-active' : 'menu-item-inactive',
                                                !$store.sidebar.isExpanded ?
                                                'xl:justify-center' : 'xl:justify-start'
                                            ]">

                                            <!-- Icon -->
                                            <span :class="isSubmenuOpen({{ $groupIndex }}, {{ $itemIndex }}) ?
                                                    'menu-item-icon-active' : 'menu-item-icon-inactive'">
                                                <x-menu.icon :name="$item['icon']" />
                                            </span>

                                            <!-- Text -->
                                            <span
                                                x-show="$store.sidebar.isExpanded || $store.sidebar.isMobileOpen"
                                                class="menu-item-text flex min-w-0 items-center gap-2">
                                                {{ $item['name'] }}
                                                @if (!empty($item['new']))
                                                    <span class="absolute right-10"
                                                        :class="isActive(@js($item['path'] ?? ''), @js($item['active_paths'] ?? [])) ?
                                                            'menu-dropdown-badge menu-dropdown-badge-active' :
                                                            'menu-dropdown-badge menu-dropdown-badge-inactive'">
                                                        new
                                                    </span>
                                                @endif
                                            </span>

                                            <!-- Chevron Down Icon -->
                                            <x-menu.icon name="chevron-down"
                                                class="ml-auto h-5 w-5 transition-transform duration-200"
                                                x-show="$store.sidebar.isExpanded || $store.sidebar.isMobileOpen"
                                                ::class="{ 'rotate-180 text-brand-500': isSubmenuOpen({{ $groupIndex }}, {{ $itemIndex }}) }"
                                                aria-hidden="true" />
                                        </button>

                                        <!-- Submenu -->
                                        <div x-show="isSubmenuOpen({{ $groupIndex }}, {{ $itemIndex }}) && ($store.sidebar.isExpanded || $store.sidebar.isMobileOpen)">
                                            <ul class="sidebar-submenu-list">
                                                @foreach ($item['subItems'] as $subItem)
                                                    @php
                                                        $subItemExact = $isCurrentPath($subItem['path']);
                                                        $subItemActive = $isActivePath($subItem['path'], $subItem['active_paths'] ?? []);
                                                    @endphp
                                                    <li>
                                                        <a
                                                            @if (! $subItemExact)
                                                        href="{{ $subItem['path'] }}"
                                                            @endif
                                                            @if ($subItemActive)
                                                                aria-current="page"
                                                            @endif
                                                            data-sidebar-active="{{ $subItemActive ? 'true' : 'false' }}"
                                                            data-sidebar-current="{{ $subItemExact ? 'true' : 'false' }}"
                                                            @if ($subItemExact)
                                                                tabindex="-1"
                                                            @endif
                                                            class="menu-dropdown-item {{ $subItemExact ? 'pointer-events-none cursor-default' : '' }}"
                                                            :class="isActive(@js($subItem['path']), @js($subItem['active_paths'] ?? [])) ?
                                                                'menu-dropdown-item-active' :
                                                                'menu-dropdown-item-inactive'">
                                                            <span class="min-w-0 flex-1 truncate">{{ $subItem['name'] }}</span>
                                                            <span class="flex items-center gap-1 ml-auto">
                                                                @if (!empty($subItem['new']))
                                                                    <span
                                                                        :class="isActive(@js($subItem['path']), @js($subItem['active_paths'] ?? [])) ?
                                                                            'menu-dropdown-badge menu-dropdown-badge-active' :
                                                                            'menu-dropdown-badge menu-dropdown-badge-inactive'">
                                                                        new
                                                                    </span>
                                                                @endif
                                                                @if (!empty($subItem['pro']))
                                                                    <span
                                                                        :class="isActive(@js($subItem['path']), @js($subItem['active_paths'] ?? [])) ?
                                                                            'menu-dropdown-badge-pro menu-dropdown-badge-pro-active' :
                                                                            'menu-dropdown-badge-pro menu-dropdown-badge-pro-inactive'">
                                                                        pro
                                                                    </span>
                                                                @endif
                                                            </span>
                                                        </a>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @else
                                        <!-- Simple Menu Item -->
                                        @php
                                            $itemExact = $isCurrentPath($item['path']);
                                            $itemActive = $isActivePath($item['path'], $item['active_paths'] ?? [], $item['exclude_paths'] ?? []);
                                        @endphp
                                        <a
                                            @if (! $itemExact)
                                                href="{{ $item['path'] }}"
                                            @endif
                                            @if ($itemActive)
                                                aria-current="page"
                                            @endif
                                            data-sidebar-active="{{ $itemActive ? 'true' : 'false' }}"
                                            data-sidebar-current="{{ $itemExact ? 'true' : 'false' }}"
                                            @if ($itemExact)
                                                tabindex="-1"
                                            @endif
                                            class="menu-item group {{ $itemExact ? 'pointer-events-none cursor-default' : '' }}"
                                            :class="[
                                                isActive(@js($item['path']), @js($item['active_paths'] ?? []), @js($item['exclude_paths'] ?? [])) ? 'menu-item-active' :
                                                'menu-item-inactive',
                                                (!$store.sidebar.isExpanded && !$store.sidebar.isMobileOpen) ?
                                                'xl:justify-center' :
                                                'justify-start'
                                            ]">

                                            <!-- Icon -->
                                            <span
                                                :class="isActive(@js($item['path']), @js($item['active_paths'] ?? []), @js($item['exclude_paths'] ?? [])) ? 'menu-item-icon-active' :
                                                    'menu-item-icon-inactive'">
                                                <x-menu.icon :name="$item['icon']" />
                                            </span>

                                            <!-- Text -->
                                            <span
                                                x-show="$store.sidebar.isExpanded || $store.sidebar.isMobileOpen"
                                                class="menu-item-text flex min-w-0 items-center gap-2">
                                                {{ $item['name'] }}
                                                @if (!empty($item['new']))
                                                    <span
                                                        class="ml-2 inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-brand-500 text-white">
                                                        new
                                                    </span>
                                                @endif
                                            </span>
                                        </a>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </nav>

        @if ($sidebarSubscription)
            <div
                data-sidebar-subscription
                x-cloak
                class="mt-auto shrink-0 border-t border-gray-100 pb-[max(1.25rem,env(safe-area-inset-bottom))] pt-4 dark:border-gray-800"
                x-show="$store.sidebar.isMobileOpen || ($store.sidebar.isDesktop && $store.sidebar.isExpanded)"
            >
                <div @class([
                    'rounded-2xl p-3 shadow-theme-xs',
                    'border border-error-200 bg-gradient-to-b from-error-50 to-error-100/70 text-error-900 dark:border-error-500/30 dark:from-error-500/12 dark:to-error-500/8 dark:text-error-50' => $sidebarSubscriptionExpired,
                    'border border-warning-200 bg-gradient-to-b from-warning-50 to-warning-100/70 text-warning-950 dark:border-warning-500/30 dark:from-warning-500/12 dark:to-warning-500/8 dark:text-warning-50' => $sidebarSubscriptionWarning,
                    'border border-success-200 bg-gradient-to-b from-success-50 to-success-100/70 text-success-950 dark:border-success-500/30 dark:from-success-500/12 dark:to-success-500/8 dark:text-success-50' => ! $sidebarSubscriptionExpired && ! $sidebarSubscriptionWarning,
                ])>
                    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5">
                        <span class="inline-flex min-w-0 items-center gap-2 text-sm font-semibold">
                            <x-menu.icon name="shield-check" class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span class="truncate">{{ $sidebarSubscription->plan?->name ?: __('pricing.title') }}</span>
                        </span>
                        @if ($sidebarSubscriptionExpired)
                            <span @class([
                                'shrink-0 rounded-lg bg-white/85 px-2.5 py-1 text-xs font-bold ring-1 dark:bg-white/10',
                                'text-error-700 ring-error-200 dark:text-error-100 dark:ring-error-500/30',
                            ])>
                                {{ __('billing.statuses.expired') }}
                            </span>
                        @elseif ($sidebarSubscriptionPastDue)
                            <span @class([
                                'inline-flex shrink-0 items-center gap-1 rounded-lg bg-white/85 px-2.5 py-1 text-xs font-bold ring-1 dark:bg-white/10',
                                'text-warning-700 ring-warning-200 dark:text-warning-100 dark:ring-warning-500/30',
                            ])>
                                <x-menu.icon name="warning" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                {{ __($sidebarRenewalHeld ? 'billing.statuses.payment_unconfirmed' : 'billing.statuses.past_due') }}
                            </span>
                        @elseif ($sidebarSubscriptionDays !== null)
                            <span @class([
                                'shrink-0 rounded-lg bg-white/85 px-2.5 py-1 text-xs font-bold ring-1 dark:bg-white/10',
                                'text-warning-700 ring-warning-200 dark:text-warning-100 dark:ring-warning-500/30' => $sidebarSubscriptionEndingSoon,
                                'text-success-700 ring-success-200 dark:text-success-100 dark:ring-success-500/30' => ! $sidebarSubscriptionEndingSoon,
                            ])>
                                {{ $sidebarSubscriptionDays }} {{ __('billing.days_short') }}
                            </span>
                        @endif
                    </div>
                    @if ($sidebarSubscriptionOpenEnded)
                        <div class="mt-2 flex items-center gap-1.5 text-xs text-success-800/75 dark:text-success-100/75">
                            <x-menu.icon name="calendar" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            <span class="min-w-0">{{ __('dashboard.no_expiry') }}</span>
                        </div>
                    @elseif ($sidebarSubscriptionEnds && ! $sidebarSubscriptionDateHidden)
                        <div @class([
                            'mt-2 flex items-center gap-1.5 text-xs',
                            'text-error-800/80 dark:text-error-100/80' => $sidebarSubscriptionExpired,
                            'text-warning-800/80 dark:text-warning-100/80' => $sidebarSubscriptionWarning,
                            'text-success-800/75 dark:text-success-100/75' => ! $sidebarSubscriptionExpired && ! $sidebarSubscriptionWarning,
                        ])>
                            <x-menu.icon name="calendar" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            <span class="min-w-0">{{ __($sidebarSubscriptionDateKey, ['date' => $sidebarSubscriptionEnds->format('d.m.Y')]) }}</span>
                        </div>
                    @endif
                    @if ($sidebarPlanChanges)
                        <div class="mt-1 flex items-center gap-1.5 text-xs text-gray-600 dark:text-gray-300">
                            <x-menu.icon name="calendar" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            <span class="min-w-0">{{ __(count($sidebarRuns) > 2 ? 'billing.then_until_access' : 'billing.then_until', ['plan' => $sidebarNextRun['plan_name'], 'date' => $sidebarNextRun['ends_at']?->format('d.m.Y'), 'until' => $sidebarCoverageEnd?->format('d.m.Y')]) }}</span>
                        </div>
                    @endif
                    @if ($sidebarSubscriptionPastDue)
                        <p class="mt-1.5 text-xs leading-5 text-warning-800/80 dark:text-warning-100/80">
                            {{ __($sidebarRenewalHeld ? 'billing.subscription.payment_unconfirmed' : 'billing.subscription.past_due') }}
                        </p>
                    @endif
                    @if ($sidebarShouldRenew)
                        <a
                            href="{{ $sidebarSubscriptionCtaUrl }}"
                            @class([
                                'mt-3 inline-flex w-full items-center justify-center gap-2 rounded-xl px-3 py-2 text-xs font-semibold text-white shadow-theme-xs transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900',
                                'bg-error-600 hover:bg-error-700 focus-visible:ring-error-600' => $sidebarSubscriptionExpired,
                                'bg-warning-700 hover:bg-warning-800 focus-visible:ring-warning-700' => $sidebarSubscriptionWarning,
                            ])
                        >
                            <x-menu.icon name="credit-card" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            {{ __($sidebarSubscriptionCtaKey) }}
                        </a>
                    @endif
                </div>
            </div>
        @endif

    </div>
</aside>
