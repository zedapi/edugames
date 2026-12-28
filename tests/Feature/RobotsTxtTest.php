<?php

use Illuminate\Routing\Route;

function robotsRules(string $agent = '*'): array
{
    $rules = [];
    $group = null;

    foreach (file(public_path('robots.txt'), FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^User-agent:\s*(\S+)/i', $line, $match) === 1) {
            $group = strtolower($match[1]);

            continue;
        }

        if ($group !== strtolower($agent)) {
            continue;
        }

        if (preg_match('/^(Allow|Disallow):\s*(\S+)/i', $line, $match) === 1) {
            $rules[] = [strtolower($match[1]) === 'allow', $match[2]];
        }
    }

    return $rules;
}

function robotsCrawlDelay(string $agent): ?string
{
    $group = null;

    foreach (file(public_path('robots.txt'), FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^User-agent:\s*(\S+)/i', $line, $match) === 1) {
            $group = strtolower($match[1]);

            continue;
        }

        if ($group === strtolower($agent) && preg_match('/^Crawl-delay:\s*(\S+)/i', $line, $match) === 1) {
            return $match[1];
        }
    }

    return null;
}

function robotsAllows(string $path, string $agent = '*'): bool
{
    $best = null;

    foreach (robotsRules($agent) as [$allow, $pattern]) {
        $anchored = str_ends_with($pattern, '$');
        $body = $anchored ? substr($pattern, 0, -1) : $pattern;
        $regex = '#^'.str_replace('\*', '.*', preg_quote($body, '#')).($anchored ? '$' : '').'#';

        if (preg_match($regex, $path) !== 1) {
            continue;
        }

        $length = strlen($pattern);

        if ($best === null || $length > $best[1] || ($length === $best[1] && $allow)) {
            $best = [$allow, $length];
        }
    }

    return $best === null || $best[0];
}

function robotsSamplePath(string $uri): string
{
    return '/'.preg_replace('/\{[^}]+\}/', 'x', ltrim($uri, '/'));
}

it('blocks every registered game endpoint that ends in a JS-only suffix', function (): void {
    $endpoints = collect(app('router')->getRoutes()->getRoutes())
        ->map(fn (Route $route): string => robotsSamplePath($route->uri()))
        ->filter(fn (string $path): bool => preg_match('#/(play-token|results|rounds|restart|check)$|^/x/lessons/x/(event|rating)$#', $path) === 1)
        ->values();

    expect($endpoints)->not->toBeEmpty();

    foreach ($endpoints as $path) {
        expect(robotsAllows($path))->toBeFalse("{$path} must be disallowed");
    }
});

it('blocks the realtime socket and keeps the api rules', function (string $path): void {
    expect(robotsAllows($path))->toBeFalse();
})->with([
    '/socket.io/?EIO=4&transport=polling',
    '/api/v1/games/x/play-token',
    '/uz/api/free-games/flags/rounds',
]);

it('keeps question feeds, pages and look-alike slugs crawlable', function (string $path): void {
    expect(robotsAllows($path))->toBeTrue();
})->with([
    '/uz/games/tug-of-war/x/questions',
    '/uz/games/baraban/x/questions',
    '/uz/games/jeopardy/x/board',
    '/uz/games/x',
    '/uz/games/tug-of-war',
    '/uz/blog/check-your-english',
    '/en/videos/results-of-the-quiz',
    '/uz/lessons/qoldiqli-bolish',
    '/uz/lessons/event',
    '/uz/lessons/rating',
    '/uz/blog/event',
    '/uz/library/rounds-and-squares',
    '/uz',
]);

it('rate-limits bingbot and closes the paths only it wastes fetches on', function (): void {
    expect(robotsCrawlDelay('bingbot'))->toBe('10');
    expect(robotsAllows('/uz/games/tug-of-war/x/questions', 'bingbot'))->toBeFalse();
    expect(robotsAllows('/uz/games/tug-of-war/x/questions'))->toBeTrue();
    expect(robotsAllows('/uz/games/tug-of-war', 'bingbot'))->toBeTrue();

    foreach (robotsRules() as [$allow, $pattern]) {
        expect(robotsRules('bingbot'))->toContain([$allow, $pattern]);
    }
});

it('closes the two SEO crawlers without touching a search engine', function (): void {
    foreach (['SemrushBot', 'AhrefsBot'] as $agent) {
        expect(robotsAllows('/uz/games/tug-of-war', $agent))->toBeFalse();
        expect(robotsCrawlDelay($agent))->toBeNull();
    }

    expect(robotsAllows('/uz/games/tug-of-war', 'Googlebot'))->toBeTrue();
    expect(robotsAllows('/uz/games/tug-of-war'))->toBeTrue();
});
