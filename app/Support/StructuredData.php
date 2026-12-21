<?php

namespace App\Support;

class StructuredData
{
    /**
     * @param  list<array{name: string, url: string}>  $trail
     * @return array<string, mixed>
     */
    public static function breadcrumbList(array $trail): array
    {
        $items = [];

        foreach ($trail as $index => $crumb) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $crumb['name'],
                'item' => Localization::configuredAbsoluteUrl($crumb['url']),
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function gamesHubBreadcrumbs(): array
    {
        return self::breadcrumbList(self::gamesTrail());
    }

    /**
     * @return array<string, mixed>
     */
    public static function gameBreadcrumbs(string $name, string $url): array
    {
        return self::breadcrumbList([
            ...self::gamesTrail(),
            ['name' => $name, 'url' => $url],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function gameSetBreadcrumbs(string $hubName, string $hubUrl, string $name, string $url): array
    {
        return self::breadcrumbList([
            ...self::gamesTrail(),
            ['name' => $hubName, 'url' => $hubUrl],
            ['name' => $name, 'url' => $url],
        ]);
    }

    /**
     * @return list<array{name: string, url: string}>
     */
    private static function gamesTrail(): array
    {
        $locale = app()->getLocale();

        return [
            ['name' => (string) __('navigation.home'), 'url' => route('home', ['locale' => $locale])],
            ['name' => (string) __('games.page_title'), 'url' => route('games.index', ['locale' => $locale])],
        ];
    }
}
