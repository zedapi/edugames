<?php

use Symfony\Component\Process\Process;

it('does not expose public library routes while frozen at boot', function (): void {
    $script = <<<'PHP'
require 'vendor/autoload.php';

$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$names = ['library.index', 'library.show', 'library.read', 'api.library.open', 'api.library.progress', 'api.library.save'];
$requests = [
    ['GET', '/library'],
    ['GET', '/uz/library'],
    ['GET', '/uz/library/example-book'],
    ['GET', '/uz/library/example-book/read'],
    ['POST', '/api/v1/library/example/open'],
];
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$result = [
    'routes' => array_map(fn (string $name): bool => Illuminate\Support\Facades\Route::has($name), $names),
    'statuses' => array_map(
        fn (array $request): int => $kernel->handle(Illuminate\Http\Request::create($request[1], $request[0]))->getStatusCode(),
        $requests,
    ),
];

echo json_encode($result, JSON_THROW_ON_ERROR);
PHP;

    $process = new Process(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'display_startup_errors=0', '-r', $script],
        base_path(),
        [
            'APP_ENV' => 'testing',
            'CACHE_STORE' => 'array',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'LIBRARY_FROZEN' => 'true',
            'SESSION_DRIVER' => 'array',
        ],
    );
    $process->run();

    expect($process->isSuccessful())->toBeTrue()
        ->and(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))
        ->toBe([
            'routes' => [false, false, false, false, false, false],
            'statuses' => [404, 404, 404, 404, 404],
        ]);
});
