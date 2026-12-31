<?php

namespace Tests;

use App\Services\Auth\AdminSecondFactorSession;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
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

        // One shared Redis serves every run, so without a partition two of them read each
        // other's rows: `--parallel` workers through the token, and a serial run through
        // the keys an earlier serial run left behind under their common prefix.
        $token = ParallelTesting::token();
        $segment = $token !== false && $token !== null && (string) $token !== ''
            ? 't'.$token
            : 's'.getmypid();

        $app['config']->set(
            'database.redis.options.prefix',
            (string) $app['config']->get('database.redis.options.prefix').$segment.'-'
        );

        return $app;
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
