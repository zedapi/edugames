<?php

use App\Services\Geoip\GeoipDatabaseUpdater;
use GeoIp2\Database\Reader;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\Support\MmdbFixture;

function geoipTestFake(string $archive, string $lastModified = 'Tue, 21 Jul 2026 03:00:00 GMT'): void
{
    Http::fake([
        '*suffix=tar.gz.sha256' => Http::response(hash('sha256', $archive).'  GeoLite2-City_20260721.tar.gz'),
        '*' => Http::response($archive, 200, ['Last-Modified' => $lastModified]),
    ]);
}

beforeEach(function (): void {
    $this->geoipDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'geoip-updater-'.bin2hex(random_bytes(4));
    mkdir($this->geoipDirectory);
    $this->targetPath = $this->geoipDirectory.DIRECTORY_SEPARATOR.'GeoLite2-City.mmdb';

    config()->set('geoip.update.account_id', '123456');
    config()->set('geoip.update.license_key', 'test-license-key');
    config()->set('geoip.update.base_url', 'https://download.maxmind.test/geoip/databases');
    config()->set('geoip.update.editions', ['GeoLite2-City' => $this->targetPath]);
});

afterEach(function (): void {
    foreach ((array) glob($this->geoipDirectory.DIRECTORY_SEPARATOR.'*') as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }

    if (is_dir($this->geoipDirectory)) {
        rmdir($this->geoipDirectory);
    }
});

it('installs the downloaded database at the configured path', function (): void {
    geoipTestFake(MmdbFixture::archive($this->geoipDirectory));

    $result = app(GeoipDatabaseUpdater::class)->update('GeoLite2-City');

    expect($result['status'])->toBe('updated')
        ->and($result['build_epoch'])->toBe(1753000000)
        ->and(is_file($this->targetPath))->toBeTrue()
        ->and(filemtime($this->targetPath))->toBe(strtotime('Tue, 21 Jul 2026 03:00:00 GMT'));

    $reader = new Reader($this->targetPath);
    expect($reader->metadata()->databaseType)->toBe('GeoLite2-City');
    $reader->close();
});

it('keeps the installed database when MaxMind reports no change', function (): void {
    file_put_contents($this->targetPath, 'current-database');
    touch($this->targetPath, strtotime('2026-07-01 00:00:00 UTC'));

    Http::fake(['*' => Http::response('', 304)]);

    $result = app(GeoipDatabaseUpdater::class)->update('GeoLite2-City');

    expect($result['status'])->toBe('unchanged')
        ->and(file_get_contents($this->targetPath))->toBe('current-database');

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('If-Modified-Since'));
});

it('refuses to install a download whose checksum does not match', function (): void {
    file_put_contents($this->targetPath, 'current-database');

    Http::fake([
        '*suffix=tar.gz.sha256' => Http::response(str_repeat('a', 64).'  GeoLite2-City_20260721.tar.gz'),
        '*' => Http::response(MmdbFixture::archive($this->geoipDirectory)),
    ]);

    expect(fn () => app(GeoipDatabaseUpdater::class)->update('GeoLite2-City'))
        ->toThrow(RuntimeException::class);

    expect(file_get_contents($this->targetPath))->toBe('current-database');
});

it('refuses to install a database of a different edition', function (): void {
    file_put_contents($this->targetPath, 'current-database');

    geoipTestFake(MmdbFixture::archive(
        $this->geoipDirectory,
        'GeoLite2-City',
        MmdbFixture::database('GeoLite2-Country'),
    ));

    expect(fn () => app(GeoipDatabaseUpdater::class)->update('GeoLite2-City'))
        ->toThrow(RuntimeException::class);

    expect(file_get_contents($this->targetPath))->toBe('current-database');
});

it('fails the update command when MaxMind credentials are missing', function (): void {
    config()->set('geoip.update.license_key', '');
    Http::fake();

    $this->artisan('geoip:update')->assertExitCode(1);

    Http::assertNothingSent();
});

it('rejects an unknown edition id from the update command', function (): void {
    Http::fake();

    $this->artisan('geoip:update --edition=GeoLite2-Nope')->assertExitCode(1);

    Http::assertNothingSent();
});

function geoipCommandFailureLogs(): Closure
{
    $logged = [];
    $log = Log::spy();
    foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
        $log->shouldReceive($level)->andReturnUsing(function (mixed ...$arguments) use (&$logged, $level): void {
            $logged[] = $level.' '.json_encode($arguments, JSON_UNESCAPED_SLASHES);
        });
    }
    $log->shouldReceive('channel')->andReturnSelf();

    return function () use (&$logged): array {
        return $logged;
    };
}

it('reports a rejected MaxMind download with its HTTP status and a fixed reason', function (): void {
    $providerSecret = 'Invalid license key fake-geoip-provider-secret';
    Sleep::fake();
    Http::fake(['*' => Http::response($providerSecret, 401)]);
    $logs = geoipCommandFailureLogs();

    $exitCode = Artisan::call('geoip:update');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('GeoLite2-City: GeoipUpdateException (code 401): download_rejected')
        ->and($output)->not->toContain($providerSecret)
        ->and($output)->not->toContain('test-license-key')
        ->and($logs())->toHaveCount(1)
        ->and($logs()[0])->toStartWith('error ')
        ->and($logs()[0])->toContain('geoip.database.update_failed')
        ->and($logs()[0])->toContain('"code":401')
        ->and($logs()[0])->toContain('"reason":"download_rejected"')
        ->and($logs()[0])->not->toContain($providerSecret)
        ->and($logs()[0])->not->toContain('test-license-key');
});

it('reports a checksum mismatch with a fixed reason', function (): void {
    file_put_contents($this->targetPath, 'current-database');
    Http::fake([
        '*suffix=tar.gz.sha256' => Http::response(str_repeat('a', 64).'  GeoLite2-City_20260721.tar.gz'),
        '*' => Http::response(MmdbFixture::archive($this->geoipDirectory)),
    ]);
    $logs = geoipCommandFailureLogs();

    $exitCode = Artisan::call('geoip:update');

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('GeoLite2-City: GeoipUpdateException: checksum_mismatch')
        ->and($logs()[0])->toStartWith('error ')
        ->and($logs()[0])->toContain('"reason":"checksum_mismatch"')
        ->and(file_get_contents($this->targetPath))->toBe('current-database');
});
