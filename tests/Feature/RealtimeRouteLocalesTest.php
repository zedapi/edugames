<?php

use Symfony\Component\Process\Process;

it('builds realtime image routes for exactly the enabled interface locales', function () {
    $process = new Process(
        ['node', '-e', 'const m = require(process.argv[1]); process.stdout.write(JSON.stringify({ locales: m.ROUTE_LOCALES, fallback: m.DEFAULT_ROUTE_LOCALE }));', base_path('realtime/lib/media-url.cjs')],
        base_path(),
    );
    $process->setTimeout(30);
    $process->mustRun();

    $realtime = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $enabled = array_keys((array) config('localization.enabled'));
    $realtimeLocales = $realtime['locales'];

    sort($enabled);
    sort($realtimeLocales);

    expect($realtimeLocales)->toBe($enabled)
        ->and($realtime['fallback'])->toBeIn($enabled);
});
