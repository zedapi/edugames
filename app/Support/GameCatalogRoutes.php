<?php

namespace App\Support;

class GameCatalogRoutes
{
    /**
     * @param  array<string, mixed>  $game
     */
    public static function routeName(array $game, bool $signedIn): string
    {
        $routeName = (string) ($game['route_name'] ?? 'games.index');

        return $signedIn ? $routeName : (string) ($game['guest_route_name'] ?? $routeName);
    }

    public static function path(string $gameKey, string $locale, bool $signedIn): string
    {
        $game = (array) config('games.catalog.'.$gameKey, []);

        return route(self::routeName($game, $signedIn), ['locale' => $locale, ...((array) ($game['route_params'] ?? []))], false);
    }

    public static function publicPath(string $path, string $locale): string
    {
        foreach ((array) config('games.catalog', []) as $gameKey => $game) {
            if (isset($game['guest_route_name']) && $path === self::path((string) $gameKey, $locale, true)) {
                return self::path((string) $gameKey, $locale, false);
            }
        }

        return $path;
    }
}
