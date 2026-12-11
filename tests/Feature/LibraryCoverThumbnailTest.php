<?php

use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryCoverUrlService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['edugames.library.enabled' => true, 'edugames.media.cdn.base_url' => 'https://cdn.example.test']);
});

function thumbnailFixture(bool $published = true, ?string $imageBinary = null): array
{
    $owner = User::factory()->create();
    $pdf = MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(), 'user_id' => $owner->id, 'disk' => 'cdn', 'path' => 'pdf',
        'original_name' => 'book.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 100, 'kind' => 'library-pdf',
    ]);
    $coverUuid = (string) Str::uuid();
    $cover = MediaAsset::query()->create([
        'uuid' => $coverUuid, 'user_id' => $owner->id, 'disk' => 'cdn', 'path' => 'cover',
        'original_name' => 'cover.png', 'mime_type' => 'image/png', 'size_bytes' => 100, 'kind' => 'library-cover',
        'metadata' => ['cdn' => ['uuid' => $coverUuid, 'status' => 'ready', 'scan_status' => 'clean']],
    ]);
    $book = LibraryBook::query()->create([
        'public_id' => (string) Str::ulid(), 'slug' => 'cover-test', 'active_slug' => 'cover-test',
        'book_type' => 'textbook', 'access_level' => 'free', 'language' => 'uz', 'title' => 'Cover test',
        'pdf_media_id' => $pdf->id, 'cover_media_id' => $cover->id, 'pages_count' => 20,
        'is_active' => $published, 'created_by_id' => $owner->id,
    ]);
    $urlService = Mockery::mock(LibraryCoverUrlService::class);
    $urlService->shouldReceive('forAsset')->andReturn('https://cdn.example.test/s/cover');
    app()->instance(LibraryCoverUrlService::class, $urlService);
    if ($imageBinary === null) {
        $image = imagecreatetruecolor(400, 600);
        ob_start();
        imagepng($image);
        $imageBinary = ob_get_clean();
        imagedestroy($image);
    }
    Http::fake(['cdn.example.test/*' => Http::response($imageBinary, 200, ['Content-Type' => 'image/png'])]);

    return [$book, $cover];
}

it('serves a cached 192 pixel webp without a session cookie and stops after takedown', function (): void {
    [$book, $cover] = thumbnailFixture();
    $path = '/library/covers/'.$cover->uuid.'/192.webp';
    $first = $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/webp')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noimageindex')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $info = getimagesizefromstring($first->getContent());
    expect($info[0])->toBe(192)
        ->and($first->headers->get('Cache-Control'))->toContain('max-age=60')
        ->and($first->headers->getCookies())->toBeEmpty();
    $this->get($path)->assertOk();
    $this->withHeader('If-None-Match', $first->headers->get('ETag'))->get($path)->assertStatus(304);
    Http::assertSentCount(1);
    $this->get('/library/covers/'.$cover->uuid.'/96.webp')->assertNotFound();
    $book->delete();
    $this->get($path)->assertNotFound();
});

it('does not fetch an untrusted signed cover URL', function (string $url): void {
    [, $cover] = thumbnailFixture();
    $urlService = Mockery::mock(LibraryCoverUrlService::class);
    $urlService->shouldReceive('forAsset')->andReturn($url);
    app()->instance(LibraryCoverUrlService::class, $urlService);
    Http::fake();

    $this->get('/library/covers/'.$cover->uuid.'/192.webp')->assertNotFound();
    Http::assertNothingSent();
})->with(['https://127.0.0.1/s/cover', 'https://cdn.example.test:8443/s/cover', 'https://user@cdn.example.test/s/cover']);

it('keeps a visually complex thumbnail within the library image budget', function (): void {
    $image = imagecreatetruecolor(400, 600);
    $state = 12345;
    for ($y = 0; $y < 600; $y++) {
        for ($x = 0; $x < 400; $x++) {
            $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;
            imagesetpixel($image, $x, $y, $state & 0xFFFFFF);
        }
    }
    ob_start();
    imagepng($image);
    $binary = ob_get_clean();
    imagedestroy($image);
    [, $cover] = thumbnailFixture(imageBinary: $binary);

    $response = $this->get('/library/covers/'.$cover->uuid.'/192.webp')->assertOk();
    expect(getimagesizefromstring($response->getContent())[0])->toBe(192)
        ->and(strlen($response->getContent()))->toBeLessThanOrEqual(15000);
});

it('keeps an unusually tall cover within the thumbnail dimensions and budget', function (): void {
    $image = imagecreatetruecolor(40, 8000);
    ob_start();
    imagepng($image);
    $binary = ob_get_clean();
    imagedestroy($image);
    [, $cover] = thumbnailFixture(imageBinary: $binary);

    $response = $this->get('/library/covers/'.$cover->uuid.'/192.webp')->assertOk();
    $dimensions = getimagesizefromstring($response->getContent());
    expect($dimensions[0])->toBe(192)->and($dimensions[1])->toBeLessThanOrEqual(384)
        ->and(strlen($response->getContent()))->toBeLessThanOrEqual(15000);
});

it('stops serving a cached cover when the CDN marks the asset unsafe', function (string $mutation): void {
    [, $cover] = thumbnailFixture();
    $path = '/library/covers/'.$cover->uuid.'/192.webp';
    $this->get($path)->assertOk();
    $metadata = $cover->metadata;
    if ($mutation === 'status') {
        $metadata['cdn']['status'] = 'failed';
    } elseif ($mutation === 'scan') {
        $metadata['cdn']['scan_status'] = 'infected';
    } else {
        unset($metadata['cdn']['uuid']);
    }
    $cover->forceFill(['metadata' => $metadata])->save();

    $this->get($path)->assertNotFound();
    Http::assertSentCount(1);
})->with(['status', 'scan', 'missing_uuid']);

it('denies an unpublished cover to a guest and lets a manager view it privately', function (): void {
    [$book, $cover] = thumbnailFixture(false);
    $path = '/library/covers/'.$cover->uuid.'/192.webp';
    $this->get($path)->assertNotFound();
    $manager = User::factory()->admin()->create();
    $manager->givePermissionTo(config('admin.permissions.library_manage'));
    $response = $this->actingAs($manager)->get($path)->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
});

it('reads an existing manager session without setting a session cookie', function (): void {
    [, $cover] = thumbnailFixture(false);
    $manager = User::factory()->admin()->create();
    $manager->givePermissionTo(config('admin.permissions.library_manage'));
    $guardName = auth()->guard('web')->getName();
    session()->start();
    session()->put($guardName, $manager->id);
    session()->save();
    $sessionId = session()->getId();
    \Illuminate\Support\Facades\Auth::forgetGuards();

    $response = $this->withCookie(config('session.cookie'), $sessionId)
        ->get('/library/covers/'.$cover->uuid.'/192.webp')->assertOk();
    expect($response->headers->getCookies())->toBeEmpty()
        ->and($response->headers->get('Cache-Control'))->toContain('private');
});

it('does not create an anonymous database session for a cover request', function (): void {
    [, $cover] = thumbnailFixture();
    config(['session.driver' => 'database']);
    app('session')->forgetDrivers();
    $before = \Illuminate\Support\Facades\DB::table('sessions')->count();

    $response = $this->get('/library/covers/'.$cover->uuid.'/192.webp')->assertOk();

    expect($response->headers->getCookies())->toBeEmpty()
        ->and(\Illuminate\Support\Facades\DB::table('sessions')->count())->toBe($before);
});

it('holds the thumbnail lock beyond the full configured CDN retry and fetch budget', function (int $timeout): void {
    [, $cover] = thumbnailFixture();
    config(['edugames.media.cdn.timeout' => $timeout]);
    $lock = Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
    $lock->shouldReceive('block')->once()->andReturnNull();
    \Illuminate\Support\Facades\Cache::shouldReceive('get')->once()->andReturnNull();
    \Illuminate\Support\Facades\Cache::shouldReceive('lock')->once()
        ->withArgs(fn (string $key, int $seconds): bool => str_ends_with($key, ':lock') && $seconds > 2 * $timeout + 15)
        ->andReturn($lock);

    expect(app(\App\Services\Library\LibraryCoverThumbnailService::class)->render($cover, 192))->toBeNull();
})->with([60, 120]);

it('does not start an unbounded CDN request while holding a thumbnail lock', function (): void {
    [, $cover] = thumbnailFixture();
    config(['edugames.media.cdn.timeout' => 0]);

    expect(app(\App\Services\Library\LibraryCoverThumbnailService::class)->render($cover, 192))->toBeNull();
    Http::assertNothingSent();
});

it('bounds each streamed CDN body read and disables redirects', function (): void {
    [, $cover] = thumbnailFixture();
    $image = imagecreatetruecolor(400, 600);
    ob_start();
    imagepng($image);
    $binary = ob_get_clean();
    imagedestroy($image);
    $requestOptions = [];
    Http::fake(function ($request, array $options) use (&$requestOptions, $binary) {
        $requestOptions = $options;

        return Http::response($binary, 200, ['Content-Type' => 'image/png']);
    });

    $this->get('/library/covers/'.$cover->uuid.'/192.webp')->assertOk();
    expect($requestOptions['stream'])->toBeTrue()
        ->and($requestOptions['allow_redirects'])->toBeFalse()
        ->and($requestOptions['read_timeout'] ?? null)->toBe(2)
        ->and($requestOptions['timeout'])->toBe(15);
});

it('discards a body that finishes after the total fetch deadline', function (): void {
    [, $cover] = thumbnailFixture();
    $service = Mockery::mock(\App\Services\Library\LibraryCoverThumbnailService::class, [app(LibraryCoverUrlService::class)])
        ->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('monotonicNanoseconds')->andReturn(0, 0, 0, 15_000_000_001);

    expect($service->render($cover, 192))->toBeNull();
    Http::assertSentCount(1);
});

it('fetches and encodes a concurrent cache miss only once', function (): void {
    if (! function_exists('pcntl_fork')) {
        test()->markTestSkipped('pcntl is required for the concurrent cache test');
    }
    [, $cover] = thumbnailFixture();
    config(['cache.default' => 'file']);
    \Illuminate\Support\Facades\Cache::forgetDriver('file');
    $counter = tempnam(sys_get_temp_dir(), 'cover-count-');
    $barrier = tempnam(sys_get_temp_dir(), 'cover-ready-');
    $first = tempnam(sys_get_temp_dir(), 'cover-first-');
    $second = tempnam(sys_get_temp_dir(), 'cover-second-');
    $image = imagecreatetruecolor(400, 600);
    ob_start();
    imagepng($image);
    $binary = ob_get_clean();
    imagedestroy($image);
    Http::fake(function () use ($counter, $binary) {
        $file = fopen($counter, 'c+');
        flock($file, LOCK_EX);
        $count = (int) stream_get_contents($file);
        rewind($file);
        fwrite($file, (string) ($count + 1));
        fflush($file);
        flock($file, LOCK_UN);
        fclose($file);
        usleep(300000);

        return Http::response($binary, 200, ['Content-Type' => 'image/png']);
    });
    $children = [];
    foreach ([$first, $second] as $output) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $ready = fopen($barrier, 'c+');
            flock($ready, LOCK_EX);
            $count = (int) stream_get_contents($ready);
            rewind($ready);
            fwrite($ready, (string) ($count + 1));
            fflush($ready);
            flock($ready, LOCK_UN);
            fclose($ready);
            $deadline = microtime(true) + 3;
            while ((int) file_get_contents($barrier) < 2 && microtime(true) < $deadline) {
                usleep(10000);
            }
            if ((int) file_get_contents($barrier) < 2) {
                exit(2);
            }
            $bytes = app(\App\Services\Library\LibraryCoverThumbnailService::class)->render($cover, 192);
            file_put_contents($output, $bytes ?? '');
            exit($bytes === null ? 1 : 0);
        }
        $children[] = $pid;
    }
    try {
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            expect(pcntl_wexitstatus($status))->toBe(0);
        }
        expect((int) file_get_contents($counter))->toBe(1)
            ->and(file_get_contents($first))->not->toBe('')
            ->and(file_get_contents($first))->toBe(file_get_contents($second));
    } finally {
        unlink($counter);
        unlink($barrier);
        unlink($first);
        unlink($second);
    }
});

it('meters covers in their own bucket, so a cover sweep cannot refuse the other image routes', function (): void {
    [, $cover] = thumbnailFixture();
    $path = '/library/covers/'.$cover->uuid.'/192.webp';

    $first = $this->get($path)->assertOk();
    expect($first->headers->get('X-RateLimit-Limit'))->toBe('600')
        ->and($first->headers->get('X-RateLimit-Remaining'))->toBe('599');

    // A request the shared image bucket meters. Its own response is a 404, which
    // carries no headers, but the hit is taken before the controller runs.
    $this->get('/uz/images/'.(string) Str::uuid())->assertNotFound();

    expect($this->get($path)->assertOk()->headers->get('X-RateLimit-Remaining'))->toBe('598');
});
