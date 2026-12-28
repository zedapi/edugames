<?php

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

function legacyRetirementPathPattern(string $file): string
{
    $source = (string) file_get_contents(public_path($file));

    expect(preg_match('#/(\^\\\\/\(\?:[^\n]*?\)\(\?:\\\\/\|\$\))/#', $source, $match))->toBe(1);

    return '#'.$match[1].'#';
}

it('keeps the kill switch and the legacy reload script on one current-site pattern', function (): void {
    expect(legacyRetirementPathPattern('legacy-reload.js'))
        ->toBe(legacyRetirementPathPattern('service-worker.js'));
});

it('classifies every non-locale GET route as a current-site page or a locale redirect', function (): void {
    $pattern = legacyRetirementPathPattern('service-worker.js');
    $localeRedirects = [
        '', '{path}', 'reset-password', 'notifications', 'blog', 'library', 'videos', 'games', 'room',
        'pricing', 'search', 'checkout', 'payments', 'public-offer', 'refund', 'privacy', 'terms',
        'cookies', 'support', 'login', 'register',
        // The referral short link: it captures the touch and redirects to the visitor's own
        // locale home, so it belongs with the redirects and not with the current-site pages.
        'r',
        'matematika',
        'lessons',
    ];
    $unclassified = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => in_array('GET', $route->methods(), true)
            && $route->getDomain() === null
            && ! str_starts_with($route->uri(), '{locale}'))
        ->map(fn (RoutingRoute $route): string => trim($route->uri(), '/'))
        ->reject(fn (string $uri): bool => in_array(explode('/', $uri)[0], $localeRedirects, true))
        ->reject(fn (string $uri): bool => preg_match($pattern, '/'.preg_replace('/\{[^}]+\}/', 'x', $uri)) === 1)
        ->values()
        ->all();

    expect($unclassified)->toBe([]);
});
