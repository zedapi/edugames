<?php

use App\Support\BrandAssets;

/**
 * Regression: `/notification-assets/new-message-audio` and `/mail-assets/{asset}` handed
 * static files back through the `web` group, so `SetLocale` and `StartSession` attached
 * `Set-Cookie` to every hit. Cloudflare never caches a response carrying one, so their
 * `public, max-age=86400` was dead at the edge and each request also booted PHP.
 *
 * The paths below belong to nginx (`deploy/nginx/cache.conf`). A route that claims one
 * again puts the session cookie straight back on a cacheable asset.
 */
$staticPaths = [
    '/build/assets/app.js',
    '/assets/notification/new-notification.mp3',
    '/images/logo/logo-w.png',
    '/css/app.css',
    '/js/app.js',
    '/fonts/inter.woff2',
    '/bimi/logo.svg',
    '/.well-known/security.txt',
    '/service-worker.js',
];

it('routes no static asset path through php', function (string $path) {
    $response = $this->get($path);

    $response->assertNotFound();

    expect($response->headers->getCookies())->toBeEmpty()
        ->and($response->headers->get('Set-Cookie'))->toBeNull();
})->with($staticPaths);

it('generates asset urls that nginx owns, not route urls', function () {
    config([
        'edugames.branding.logo_white_url' => '',
        'edugames.branding.logo_black_url' => null,
    ]);

    expect(BrandAssets::logoWhiteUrl())->toContain('/images/logo/logo-w.png')
        ->and(asset('assets/notification/new-notification.mp3'))
        ->toEndWith('/assets/notification/new-notification.mp3');
});

it('keeps the retired asset routes unregistered', function (string $path) {
    $this->get($path)->assertNotFound();
})->with([
    '/notification-assets/new-message-audio',
    '/mail-assets/logo-w.png',
]);
