<?php

use App\Models\User;
use App\Services\Live\LiveBroadcastService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Console\Kernel;

[, $database, $login, $password, $streamKey] = $argv;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = config('database.connections.'.config('database.default'));

if (config('database.default') !== 'sqlite' || $connection['database'] !== $database || filled($connection['url'] ?? null) || filesize($database) !== 0) {
    fwrite(STDERR, 'The application is not on the empty sqlite file of this spec.'.PHP_EOL);
    exit(1);
}

if ($app->make(Kernel::class)->call('migrate', ['--database' => 'sqlite', '--force' => true]) !== 0) {
    exit(1);
}

$app->make(RolesAndPermissionsSeeder::class)->run();

$admin = User::factory()->create(['username' => $login, 'password' => $password]);
$admin->assignRole(config('admin.roles.superadmin'));

$broadcast = $app->make(LiveBroadcastService::class);
$broadcast->saveChannel($admin, ['label' => 'Browser spec', 'ingest_url' => config('live.ingest_urls.0'), 'watch_url' => null], $streamKey);
$broadcast->start($admin, 'uz', 30);
