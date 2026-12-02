<?php

use App\Support\CdnUploadPacer;

/**
 * CdnMediaClient retries 503 and network errors only and discards Retry-After, so a
 * 429 ends a bulk run. The pacer is the only thing keeping a migration under the CDN's
 * per-user ceiling; if it stops blocking, the media import fails at the 31st image.
 */
it('lets a burst through up to the per-user limit without waiting', function (): void {
    $slept = [];
    $pacer = new CdnUploadPacer(30, function (float $seconds) use (&$slept): void {
        $slept[] = $seconds;
    });

    for ($i = 0; $i < 30; $i++) {
        expect($pacer->await(5452))->toBe(0.0);
    }

    expect($slept)->toBe([]);
});

it('blocks the send that would cross the per-user limit', function (): void {
    $slept = [];
    $pacer = new CdnUploadPacer(30, function (float $seconds) use (&$slept): void {
        $slept[] = $seconds;
    });

    for ($i = 0; $i < 30; $i++) {
        $pacer->await(5452);
    }

    $waited = $pacer->await(5452);

    expect($slept)->toHaveCount(1);
    expect($waited)->toBeGreaterThan(0.0);
    expect($waited)->toBeLessThanOrEqual(60.0);
});

it('counts each owner separately', function (): void {
    $slept = [];
    $pacer = new CdnUploadPacer(30, function (float $seconds) use (&$slept): void {
        $slept[] = $seconds;
    });

    for ($i = 0; $i < 30; $i++) {
        $pacer->await(5452);
    }
    for ($i = 0; $i < 30; $i++) {
        expect($pacer->await(12297))->toBe(0.0);
    }

    expect($slept)->toBe([]);
});

it('never waits when pacing is switched off', function (): void {
    $slept = [];
    $pacer = new CdnUploadPacer(0, function (float $seconds) use (&$slept): void {
        $slept[] = $seconds;
    });

    for ($i = 0; $i < 100; $i++) {
        expect($pacer->await(5452))->toBe(0.0);
    }

    expect($pacer->disabled())->toBeTrue();
    expect($slept)->toBe([]);
});
