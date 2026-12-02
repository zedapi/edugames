<?php

it('caches only the public home shell in the service worker', function (): void {
    $source = file_get_contents(public_path('sw.js'));

    expect($source)
        ->toContain('edugames-shell-v2')
        ->toContain('PUBLIC_SHELL_PATH')
        ->toContain("cacheControl.includes('no-store')")
        ->toContain("cacheControl.includes('private')")
        ->not->toContain("cached || caches.match('/')");
});

it('gives every audited inline script the response CSP nonce', function (): void {
    foreach ([
        resource_path('views/partials/auth/google-one-tap.blade.php'),
        resource_path('views/layouts/fullscreen-layout.blade.php'),
        resource_path('views/pages/games/baraban-hub.blade.php'),
    ] as $path) {
        $source = file_get_contents($path);

        expect($source)->not->toMatch('/<script(?![^>]*\bnonce=)(?![^>]*\bsrc=)[^>]*>/i');
    }
});
