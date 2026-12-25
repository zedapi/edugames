<?php

use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\MediaUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 0);
});

function localMediaAsset(User $owner, string $kind, string $path = 'avatars/a.webp'): MediaAsset
{
    Storage::disk('local')->put($path, 'binary-bytes');

    return MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => basename($path),
        'mime_type' => 'image/webp',
        'size_bytes' => 12,
        'kind' => $kind,
    ]);
}

it('rewrites the row in place, keeping the id and the public uuid', function (): void {
    $owner = User::factory()->create();
    $asset = localMediaAsset($owner, 'avatar');
    $originalUuid = $asset->uuid;
    $cdnUuid = (string) Str::uuid();

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response([
            'data' => ['uuid' => $cdnUuid, 'status' => 'ready', 'scan_status' => 'clean', 'size' => 12],
        ], 201),
    ]);

    $this->artisan('media:push-to-cdn', ['--apply' => true])->assertSuccessful();

    $asset->refresh();

    expect($asset->disk)->toBe('cdn');
    expect($asset->path)->toBe('cdn/'.$cdnUuid);
    expect($asset->uuid)->toBe($originalUuid);
    expect(data_get($asset->metadata, 'cdn.uuid'))->toBe($cdnUuid);
});

it('uploads a support attachment as private, not public', function (): void {
    $owner = User::factory()->create();
    localMediaAsset($owner, 'support-attachment', 'support/SUP-1/file.webp');

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response([
            'data' => ['uuid' => (string) Str::uuid(), 'status' => 'ready', 'scan_status' => 'clean'],
        ], 201),
    ]);

    $this->artisan('media:push-to-cdn', ['--apply' => true])->assertSuccessful();

    $body = (string) Http::recorded()[0][0]->body();

    expect($body)->toContain('private');
    expect($body)->not->toContain('name="visibility"'."\r\n\r\n".'public');
});

it('refuses to upload a kind it has no visibility for', function (): void {
    $owner = User::factory()->create();
    $asset = localMediaAsset($owner, 'something-new', 'blog/x.webp');

    Http::fake();

    $this->artisan('media:push-to-cdn', ['--apply' => true])->assertSuccessful();

    $asset->refresh();

    expect($asset->disk)->toBe('local');
    expect(Http::recorded())->toBeEmpty();
});

it('leaves an asset whose owner is gone on the local disk', function (): void {
    $owner = User::factory()->create();
    $asset = localMediaAsset($owner, 'avatar');
    $asset->forceFill(['user_id' => null])->save();

    Http::fake();

    $this->artisan('media:push-to-cdn', ['--apply' => true])->assertSuccessful();

    expect($asset->refresh()->disk)->toBe('local');
    expect(Http::recorded())->toBeEmpty();
});

it('never touches a row that is already cdn backed', function (): void {
    $owner = User::factory()->create();
    MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'cdn',
        'path' => 'cdn/'.Str::uuid(),
        'original_name' => 'a.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 12,
        'kind' => 'avatar',
        'metadata' => ['cdn' => ['uuid' => (string) Str::uuid()]],
    ]);

    Http::fake();

    $this->artisan('media:push-to-cdn', ['--apply' => true])->assertSuccessful();

    expect(Http::recorded())->toBeEmpty();
});

it('prints stable failure metadata without exposing a CDN migration exception', function (): void {
    $owner = User::factory()->create();
    $asset = localMediaAsset($owner, 'avatar');
    $transportSecret = 'https://cdn.test/private?signature=fake-command-secret';

    $uploads = Mockery::mock(MediaUploadService::class);
    $uploads->shouldReceive('migrateAssetToCdn')
        ->once()
        ->withArgs(fn (MediaAsset $candidate, User $candidateOwner, string $visibility): bool => $candidate->is($asset)
            && $candidateOwner->is($owner)
            && $visibility === 'public')
        ->andThrow(new RuntimeException($transportSecret, 52));
    app()->instance(MediaUploadService::class, $uploads);

    $exitCode = Artisan::call('media:push-to-cdn', ['--apply' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain((string) $asset->getKey())
        ->and($output)->toContain('RuntimeException (code 52)')
        ->and($output)->toContain('Failed')
        ->and($output)->not->toContain($transportSecret);
});

it('prints and logs the CDN HTTP status of a failed migration without the response body', function (int $status): void {
    $owner = User::factory()->create();
    $asset = localMediaAsset($owner, 'avatar');
    $providerSecret = 'https://cdn.test/private?signature=fake-command-body-secret';
    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response($providerSecret, $status),
    ]);
    $logged = [];
    $log = Log::spy();
    $log->shouldReceive('debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log', 'write')
        ->andReturnUsing(function (mixed ...$arguments) use (&$logged): void {
            $logged[] = (string) json_encode($arguments, JSON_UNESCAPED_SLASHES);
        });
    $log->shouldReceive('channel')->andReturnSelf();

    $exitCode = Artisan::call('media:push-to-cdn', ['--apply' => true]);
    $output = Artisan::output();
    $serializedLog = implode("\n", $logged);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain($asset->getKey().': CdnMediaException (code '.$status.'): cdn_media_http_'.$status)
        ->and($output)->not->toContain($providerSecret)
        ->and($serializedLog)->toContain('media.push-to-cdn failed')
        ->and($serializedLog)->toContain('"code":'.$status)
        ->and($serializedLog)->toContain('"reason":"cdn_media_http_'.$status.'"')
        ->and($serializedLog)->not->toContain($providerSecret)
        ->and($asset->refresh()->disk)->toBe('local');
})->with([
    'payload too large' => [413],
    'rate limited' => [429],
    'bad gateway' => [502],
]);

it('uploads a reading passage cover as public', function (): void {
    $asset = localMediaAsset(User::factory()->create(), 'reading-passage-cover', 'reading/covers/a.webp');

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response([
            'data' => ['uuid' => (string) Str::uuid(), 'status' => 'ready', 'scan_status' => 'clean'],
        ], 201),
    ]);

    $this->artisan('media:push-to-cdn', ['--apply' => true])->assertSuccessful();

    expect($asset->fresh()->disk)->toBe('cdn')
        ->and((string) Http::recorded()[0][0]->body())->toMatch('/name="visibility"[^p]*\r\n\r\npublic/');
});
