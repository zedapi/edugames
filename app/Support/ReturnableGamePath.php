<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Throwable;

class ReturnableGamePath
{
    /**
     * Where a guest may be sent back to. A path that does not resolve to one of these
     * routes is dropped rather than followed: the parameter reaches the session as the
     * post-authentication destination.
     */
    private const MAX_CANDIDATE_BYTES = 512;

    private const RETURNABLE_ROUTES = [
        'games.tug-of-war.play',
        'games.tug-of-war.demo.play',
        'games.free.show',
        'games.baraban.play',
        'games.match-pairs.play',
        'games.grouping.play',
        'games.jeopardy.play',
        'games.tickets.play',
        'games.true-false.play',
        'games.odd-one-out.play',
        // The library reader's preview boundary shows the same gate, so a guest who
        // signs in from it must land back on the page they were reading. A path not in
        // this list is dropped silently.
        'library.read',
        'library.show',
    ];

    public const LIBRARY_ROUTES = ['library.read', 'library.show'];

    public const PAGE_ROUTES = [
        'materials.index',
        'materials.crossword.create',
        'materials.worksheet.create',
        'materials.math-crossword.create',
        'materials.topic.create',
        'materials.presentation.create',
        'games.online',
        'games.online.create',
        'games.online.room',
        'games.online-quiz.live',
        'games.speed-reading.hub',
        'games.speed-reading.play',
        'blog.show',
    ];

    /**
     * @param  list<string>  $alsoReturnable
     * @return array{path: string, route: string, parameters: array<string, mixed>}|null
     */
    public static function match(string $candidate, array $alsoReturnable = []): ?array
    {
        $path = trim($candidate);

        if ($path === '' || strlen($path) > self::MAX_CANDIDATE_BYTES || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        if (preg_match('/[\\\\\x00-\x1f\x7f]/', $path) === 1 || str_contains($path, '://')) {
            return null;
        }

        // Only the matched path is remembered: a query string reaches the session otherwise.
        $path = (string) parse_url($path, PHP_URL_PATH);

        if ($path === '' || ! str_starts_with($path, '/')) {
            return null;
        }

        try {
            $route = self::boundCopy(Request::create($path, 'GET'));
        } catch (Throwable) {
            return null;
        }

        $name = (string) $route?->getName();

        if ($route === null || ! in_array($name, [...self::RETURNABLE_ROUTES, ...$alsoReturnable], true)) {
            return null;
        }

        return ['path' => $path, 'route' => $name, 'parameters' => $route->parameters()];
    }

    private static function boundCopy(Request $probe): ?Route
    {
        foreach (RouteFacade::getRoutes()->get('GET') as $route) {
            // Binding the shared instance would rewrite the running request's own parameters.
            if (! $route->isFallback && $route->matches($probe)) {
                return (clone $route)->bind($probe);
            }
        }

        return null;
    }
}
