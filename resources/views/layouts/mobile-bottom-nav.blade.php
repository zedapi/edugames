@php
    use App\Support\Localization;

    // ── Active-path detection (mirrors sidebar logic) ──────────────────────
    $bottomNavCurrentPath = '/' . trim(request()->path(), '/');
    $bottomNavCurrentPath = $bottomNavCurrentPath === '/' ? '/' : rtrim($bottomNavCurrentPath, '/');
    $bottomNavNormalize = static function (string $path): string {
        $normalized = '/' . trim($path, '/');

        return $normalized === '/' ? '/' : rtrim($normalized, '/');
    };
    $bottomNavIsActive = static function (string $path, array $activePaths = [], array $excludePaths = []) use ($bottomNavNormalize, $bottomNavCurrentPath): bool {
        if ($bottomNavNormalize($path) === $bottomNavCurrentPath) {
            return true;
        }

        foreach ($excludePaths as $excluded) {
            $normalized = $bottomNavNormalize((string) $excluded);

            if ($bottomNavCurrentPath === $normalized || str_starts_with($bottomNavCurrentPath, $normalized . '/')) {
                return false;
            }
        }

        foreach ($activePaths as $candidate) {
            $normalized = $bottomNavNormalize((string) $candidate);

            if ($normalized === '/') {
                if ($bottomNavCurrentPath === '/') {
                    return true;
                }

                continue;
            }

            if ($bottomNavCurrentPath === $normalized || str_starts_with($bottomNavCurrentPath, $normalized . '/')) {
                return true;
            }
        }

        return false;
    };

    // ── Four primary destinations (auth-aware) ─────────────────────────────
    $bottomNavAuthed = auth()->check();
    $bottomNavItems = [
        [
            'icon' => 'home',
            'label' => __('navigation.home'),
            'path' => Localization::path('/'),
            'active_paths' => [],
        ],
        $bottomNavAuthed
            ? [
                'icon' => 'dashboard',
                'label' => __('navigation.dashboard'),
                'path' => Localization::path('/dashboard'),
                'active_paths' => [Localization::path('/dashboard')],
                // The organization console sits under /dashboard but is not this
                // destination, so the prefix match must not claim it.
                'exclude_paths' => [Localization::path('/dashboard/organization')],
            ]
            : [
                'icon' => 'credit-card',
                'label' => __('navigation.pricing'),
                'path' => Localization::path('/pricing'),
                'active_paths' => [Localization::path('/pricing'), Localization::path('/checkout')],
            ],
        [
            'icon' => 'game',
            'label' => __('navigation.games'),
            'path' => Localization::path('/games'),
            'active_paths' => [Localization::path('/games')],
        ],
        $bottomNavAuthed
            ? [
                'icon' => 'user-profile',
                'label' => __('navigation.profile'),
                'path' => Localization::path('/profile'),
                'active_paths' => [Localization::path('/profile')],
            ]
            : [
                'icon' => 'lock',
                'label' => __('navigation.sign_in'),
                'path' => Localization::path('/login'),
                'active_paths' => [Localization::path('/login')],
            ],
    ];
@endphp

<nav
    class="mobile-bottom-nav"
    aria-label="{{ __('navigation.group_main') }}"
    x-cloak
    x-show="!$store.sidebar.isMobileOpen"
    x-transition:enter="transition ease-out duration-200"
    x-transition:enter-start="opacity-0 translate-y-2"
    x-transition:enter-end="opacity-100 translate-y-0"
>
    <ul class="mobile-bottom-nav__inner">
        @foreach ($bottomNavItems as $bottomNavItem)
            @php
                $bottomNavActive = $bottomNavIsActive($bottomNavItem['path'], $bottomNavItem['active_paths'], $bottomNavItem['exclude_paths'] ?? []);
            @endphp
            <li class="mobile-bottom-nav__cell">
                <a
                    href="{{ $bottomNavItem['path'] }}"
                    @class([
                        'mobile-bottom-nav__item',
                        'mobile-bottom-nav__item--active' => $bottomNavActive,
                    ])
                    @if ($bottomNavActive) aria-current="page" @endif
                >
                    <span class="mobile-bottom-nav__icon">
                        <x-menu.icon :name="$bottomNavItem['icon']" />
                    </span>
                    <span class="mobile-bottom-nav__label">{{ $bottomNavItem['label'] }}</span>
                </a>
            </li>
        @endforeach
    </ul>
</nav>
