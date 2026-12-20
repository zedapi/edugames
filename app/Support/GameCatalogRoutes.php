<?php

namespace App\Support;

/**
 * Resolves the catalogue URL a given viewer can actually open.
 *
 * A catalogue entry whose own page refuses a guest declares `guest_route_name`
 * in `config/games.php`. Every surface that links a catalogue game resolves it
 * here: a surface that reads `route_name` alone sends an anonymous visitor to
 * the login page.
 */
class GameCatalogRoutes
{
    /**
     * @param  array<string, mixed>  $game
     */
    public static function routeName(array $game, bool $authenticated): string
    {
        $routeName = (string) ($game['route_name'] ?? 'games.index');

        if ($authenticated) {
            return $routeName;
        }

        return (string) ($game['guest_route_name'] ?? $routeName);
    }

    /**
     * @param  array<string, mixed>  $game
     */
    public static function url(array $game, bool $authenticated, ?string $locale = null): string
    {
        return route(self::routeName($game, $authenticated), [
            'locale' => $locale ?? app()->getLocale(),
            ...((array) ($game['route_params'] ?? [])),
        ]);
    }

    /**
     * @param  array<string, mixed>  $game
     */
    public static function path(array $game, bool $authenticated, ?string $locale = null): string
    {
        return (string) parse_url(self::url($game, $authenticated, $locale), PHP_URL_PATH);
    }

    /**
     * A public surface cannot branch on the viewer, so it publishes the guest
     * route: the sitemap and the search documents already hold that rule.
     */
    public static function guestPath(string $key, ?string $locale = null): string
    {
        return self::path(self::entry($key), false, $locale);
    }

    /**
     * @return array<string, mixed>
     */
    public static function entry(string $key): array
    {
        return (array) config('games.catalog.'.$key, []);
    }
}
