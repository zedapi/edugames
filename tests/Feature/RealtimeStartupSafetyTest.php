<?php

use Symfony\Component\Process\Process;

it('fails online game startup when Redis is unavailable', function () {
    $process = realtimeProcess('realtime/online-game-server.cjs', [
        'GAME_ONLINE_TOKEN_SECRET' => 'test-online-game-token-secret',
        'GAME_ONLINE_INTERNAL_SECRET' => 'test-online-game-internal-secret',
        'GAME_ONLINE_APP_URL' => 'http://127.0.0.1:8000',
        'GAME_ONLINE_HOST' => '127.0.0.1',
        'GAME_ONLINE_PORT' => '39211',
        'REDIS_TIMEOUT' => '0.2',
    ]);

    expect($process->run())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('[online-ws:start]');
});

it('fails online quiz startup when Redis is unavailable', function () {
    $process = realtimeProcess('realtime/online-quiz-server.cjs', [
        'ONLINE_QUIZ_TOKEN_SECRET' => 'test-online-quiz-token-secret',
        'ONLINE_QUIZ_HOST' => '127.0.0.1',
        'ONLINE_QUIZ_PORT' => '39212',
        'REDIS_TIMEOUT_MS' => '200',
    ]);

    expect($process->run())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('[online-quiz:start]');
});

it('fails online game startup when MySQL is unavailable', function () {
    $process = realtimeProcess('realtime/online-game-server.cjs', [
        'GAME_ONLINE_TOKEN_SECRET' => 'test-online-game-token-secret',
        'GAME_ONLINE_INTERNAL_SECRET' => 'test-online-game-internal-secret',
        'GAME_ONLINE_APP_URL' => 'http://127.0.0.1:8000',
        'GAME_ONLINE_HOST' => '127.0.0.1',
        'GAME_ONLINE_PORT' => '39214',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '1',
    ], [
        '--require',
        base_path('tests/Fixtures/fake-ready-redis.cjs'),
    ]);

    expect($process->run())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('[online-ws:start]')
        ->and($process->getErrorOutput())->toContain('Required table');
});

it('fails online quiz startup when MySQL is unavailable', function () {
    $process = realtimeProcess('realtime/online-quiz-server.cjs', [
        'ONLINE_QUIZ_TOKEN_SECRET' => 'test-online-quiz-token-secret',
        'ONLINE_QUIZ_HOST' => '127.0.0.1',
        'ONLINE_QUIZ_PORT' => '39213',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '1',
    ], [
        '--require',
        base_path('tests/Fixtures/fake-ready-redis.cjs'),
    ]);

    expect($process->run())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('[online-quiz:start]')
        ->and($process->getErrorOutput())->toContain('Required MySQL table');
});

function realtimeProcess(string $script, array $environment, array $nodeOptions = []): Process
{
    $process = new Process(
        ['node', ...$nodeOptions, base_path($script)],
        base_path(),
        [
            ...$environment,
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => '1',
        ],
    );
    // The timeout only guards against a server that hangs instead of refusing; a Node
    // cold start under `--parallel` exceeds ten seconds on a loaded machine, which
    // turned that guard into a flake rather than a failed assertion.
    $process->setTimeout(30);

    return $process;
}
