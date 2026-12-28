<?php

namespace App\Helpers;

use App\Services\Auth\RegistrationAvailability;
use App\Services\Lessons\LessonCatalog;
use App\Support\AdminSupport;
use App\Support\BlogSupport;
use App\Support\LibrarySupport;
use App\Support\Localization;
use App\Support\OrganizationSupport;
use App\Support\VideoLessonSupport;

class MenuHelper
{
    private static function holdsOrganizationSeat(): bool
    {
        return auth()->user()?->holdsOrganizationConsoleSeat() === true;
    }

    public static function getMainNavItems(): array
    {
        $items = [
            [
                'icon' => 'home',
                'name' => __('navigation.home'),
                'path' => Localization::path('/'),
            ],
        ];

        if (auth()->check()) {
            $items[] = [
                'icon' => 'dashboard',
                'name' => __('navigation.dashboard'),
                'path' => Localization::path('/dashboard'),
                'active_paths' => [Localization::path('/dashboard')],
                // The organization console lives under /dashboard but owns its own
                // nav item, so the prefix match here must not claim it too.
                'exclude_paths' => [
                    Localization::path('/dashboard/organization'),
                    Localization::path('/dashboard/invite'),
                ],
            ];
        }

        if (VideoLessonSupport::hasPublished()) {
            $items[] = [
                'icon' => 'play-circle',
                'name' => __('navigation.videos'),
                'path' => Localization::path('/videos'),
                'active_paths' => [Localization::path('/videos')],
            ];
        }

        $items[] = [
            'icon' => 'credit-card',
            'name' => __('navigation.pricing'),
            'path' => Localization::path('/pricing'),
            'active_paths' => [Localization::path('/pricing')],
        ];

        return $items;
    }

    public static function getContentItems(): array
    {
        $items = [
            [
                'icon' => 'game',
                'name' => __('navigation.games'),
                'path' => Localization::path('/games'),
                'active_paths' => [Localization::path('/games')],
            ],
        ];

        if (auth()->check()) {
            $items[] = [
                'icon' => 'folder',
                'name' => __('navigation.my_games'),
                'path' => Localization::path('/my-games'),
                'active_paths' => [Localization::path('/my-games')],
            ];
        }

        if (app()->getLocale() === LessonCatalog::LANGUAGE && app(LessonCatalog::class)->opensSection()) {
            $items[] = [
                'icon' => 'presentation',
                'name' => __('navigation.lessons'),
                'path' => Localization::path('/lessons'),
                'active_paths' => [Localization::path('/lessons')],
            ];
        }

        $items[] = [
            'icon' => 'book-open',
            'name' => __('navigation.materials'),
            'path' => auth()->check()
                ? Localization::path('/materials')
                : Localization::path('/materials/public'),
            'active_paths' => [
                Localization::path('/materials'),
                Localization::path('/materials/public'),
                Localization::path('/materials/crossword'),
                Localization::path('/materials/saved'),
            ],
        ];

        if (LibrarySupport::isEnabled()) {
            $items[] = [
                'icon' => 'library',
                'name' => __('navigation.library'),
                'path' => Localization::path('/library'),
                'active_paths' => [Localization::path('/library')],
            ];
        }

        if (BlogSupport::isReady()) {
            $items[] = [
                'icon' => 'article',
                'name' => __('navigation.blog'),
                'path' => Localization::path('/blog'),
                'active_paths' => [Localization::path('/blog')],
            ];
        }

        return $items;
    }

    public static function getBlogItems(): array
    {
        return [
            [
                'icon' => 'article',
                'name' => __('navigation.blog'),
                'path' => Localization::path('/blog'),
                'active_paths' => [Localization::path('/blog')],
            ],
        ];
    }

    public static function getAccountItems(): array
    {
        if (auth()->check()) {
            $items = [
                [
                    'icon' => 'notification',
                    'name' => __('navigation.notifications'),
                    'path' => Localization::path('/notifications'),
                    'active_paths' => [Localization::path('/notifications')],
                ],
                [
                    'icon' => 'credit-card',
                    'name' => __('navigation.payments'),
                    'path' => Localization::path('/payments'),
                    'active_paths' => [Localization::path('/payments')],
                ],
                [
                    'icon' => 'support',
                    'name' => __('navigation.support'),
                    'path' => Localization::path('/support'),
                    'active_paths' => [Localization::path('/support')],
                ],
                [
                    'icon' => 'user-profile',
                    'name' => __('navigation.profile'),
                    'path' => Localization::path('/profile'),
                ],
            ];

            if ((bool) config('edugames.referral.enabled', false)) {
                $items[] = [
                    'icon' => 'gift',
                    'name' => __('navigation.invite'),
                    'path' => Localization::path('/dashboard/invite'),
                    'active_paths' => [Localization::path('/dashboard/invite')],
                ];
            }

            if (OrganizationSupport::isEnabled() && self::holdsOrganizationSeat()) {
                array_splice($items, 1, 0, [[
                    'icon' => 'users',
                    'name' => __('organization.console.nav'),
                    'path' => Localization::path('/dashboard/organization'),
                    'active_paths' => [Localization::path('/dashboard/organization')],
                ]]);
            }

            return $items;
        }

        return self::getOthersItems();
    }

    public static function getManagementItems(): array
    {
        if (! auth()->user()?->hasAdminAccess()) {
            return [];
        }

        return [
            [
                'icon' => 'admin-panel',
                'name' => __('common.admin_panel'),
                'path' => AdminSupport::panelUrl(),
            ],
        ];
    }

    public static function getOthersItems(): array
    {
        if (auth()->check()) {
            return [];
        }

        $items = [
            [
                'icon' => 'lock',
                'name' => __('navigation.sign_in'),
                'path' => Localization::path('/login'),
                'active_paths' => [Localization::path('/login')],
            ],
        ];

        if (app(RegistrationAvailability::class)->enabled()) {
            $items[] = [
                'icon' => 'user-profile',
                'name' => __('navigation.sign_up'),
                'path' => Localization::path('/register'),
                'active_paths' => [Localization::path('/register')],
            ];
        }

        return $items;
    }

    public static function getMenuGroups(): array
    {
        return array_values(array_filter([
            [
                'title' => __('navigation.group_main'),
                'items' => self::getMainNavItems(),
            ],
            [
                'title' => __('navigation.group_content'),
                'items' => self::getContentItems(),
            ],
            [
                'title' => __('navigation.group_account'),
                'items' => self::getAccountItems(),
            ],
            [
                'title' => __('navigation.group_management'),
                'items' => self::getManagementItems(),
            ],
        ], static fn (array $group): bool => $group['items'] !== []));
    }
}
