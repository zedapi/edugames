<?php

namespace Tests;

use App\Services\Auth\AdminSecondFactorSession;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    private static int $keySpace = 0;

    private static string $process = '';

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $connection = (string) $app['config']->get('database.default');
        $database = (string) $app['config']->get("database.connections.{$connection}.database");

        if ($connection !== 'sqlite' || $database !== ':memory:') {
            throw new RuntimeException(
                'Tests must use the in-memory SQLite database. Clear Laravel config cache before running tests.'
            );
        }

        // One shared Redis serves every test of every run and nothing clears it between
        // them: RefreshDatabase resets the rows, so a counter an earlier test left behind
        // is read against a set carrying the same id again. The prefix partitions the key
        // space per process and per test, the way the database is already partitioned. A
        // parallel worker's ordinal repeats in the next run, so the nonce never uses it.
        if (self::$process === '') {
            self::$process = self::drawProcess();
        }

        $app['config']->set(
            'database.redis.options.prefix',
            (string) $app['config']->get('database.redis.options.prefix').self::$process.'-'.(++self::$keySpace).'-'
        );

        return $app;
    }

    private static function drawProcess(): string
    {
        return getmypid().'-'.bin2hex(random_bytes(4));
    }

    public function be(UserContract $user, $guard = null)
    {
        parent::be($user, $guard);

        if ($guard === 'admin') {
            $this->app->make(AdminSecondFactorSession::class)->markPassed($this->app['session']->driver(), $user);
        }

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Every confirmed payment dispatches the receipt job, and QUEUE_CONNECTION is sync,
        // so without this the suite writes buyer-bearing PDFs to the real local disk.
        Storage::fake('local');

        config()->set('app.locale', 'uz');
        app()->setLocale('uz');
        Cache::store((string) config('cache.limiter', config('cache.default', 'array')))->flush();
    }
}
