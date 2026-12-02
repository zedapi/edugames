<?php

it('ships a legacy service worker that retires itself without handling fetches', function (): void {
    $path = public_path('service-worker.js');

    expect(is_file($path))->toBeTrue();

    $source = (string) file_get_contents($path);

    expect($source)
        ->not->toMatch("/addEventListener\\(\\s*['\"]fetch['\"]/")
        ->not->toMatch('/\\bonfetch\\b/')
        ->toContain('skipWaiting()')
        ->toContain('registration.unregister()')
        ->toContain("'/service-worker.js'");
});

it('never deletes the cache the current service worker owns', function (): void {
    $legacy = (string) file_get_contents(public_path('service-worker.js'));
    $current = (string) file_get_contents(public_path('sw.js'));

    expect(preg_match("/const LEGACY_CACHE_PREFIX = '([^']+)'/", $legacy, $prefix))->toBe(1)
        ->and(preg_match("/const CACHE = '([^']+)'/", $current, $cache))->toBe(1)
        ->and(str_starts_with($cache[1], $prefix[1]))->toBeFalse();
});
