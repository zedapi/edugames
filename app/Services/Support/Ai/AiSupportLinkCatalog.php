<?php

namespace App\Services\Support\Ai;

use App\Support\Localization;

final class AiSupportLinkCatalog
{
    /**
     * @var array<string, string>
     */
    private const PATHS = [
        'pricing' => '/pricing',
        'offer' => '/public-offer',
        'refund' => '/refund',
        'privacy' => '/privacy',
        'terms' => '/terms',
        'support_new' => '/support/new',
        'support' => '/support',
        'games' => '/games',
        'my_games' => '/my-games',
        'materials' => '/materials',
        'library' => '/library',
        'videos' => '/videos',
        'profile' => '/profile',
        'profile_security' => '/profile#security',
        'forgot_password' => '/forgot-password',
        'payments' => '/payments',
        'dashboard' => '/dashboard',
        'notifications' => '/notifications',
        'games_create' => '/games/create',
        'online_quiz' => '/games/online-quiz',
        'materials_saved' => '/materials/saved',
        'organization' => '/dashboard/organization',
        'organizations_enquiry' => '/organizations/enquiry',
        'contact' => '/contact',
        'faq' => '/faq',
    ];

    /**
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_keys(self::PATHS);
    }

    public static function has(string $id): bool
    {
        return array_key_exists($id, self::PATHS);
    }

    public static function url(string $id, string $locale): string
    {
        return url(Localization::path(self::PATHS[$id], $locale));
    }

    public static function path(string $id): string
    {
        return self::PATHS[$id];
    }
}
