<?php

use App\Jobs\DeleteCdnObject;
use App\Models\MediaAsset;
use App\Models\Profile;
use App\Models\User;
use App\Services\Media\CdnMediaClient;
use App\Services\Media\MediaUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    $this->uuid = (string) Str::uuid();
    $this->owner = User::factory()->create();
    $this->asset = MediaAsset::query()->create([
        'uuid' => $this->uuid,
        'user_id' => $this->owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$this->uuid,
        'original_name' => 'a.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => 'avatar',
        'metadata' => ['cdn' => ['uuid' => $this->uuid]],
    ]);
});

it('queues a retry when the CDN delete fails and the retry sends the delete', function (): void {
    Http::fake(['https://cdn.test/api/v1/media/'.$this->uuid => Http::sequence()->push([], 503)->push([], 503)->push([], 200)]);

    app(MediaUploadService::class)->deleteAssetFile($this->asset);

    Queue::assertPushed(DeleteCdnObject::class, 1);
    $job = Queue::pushed(DeleteCdnObject::class)->first();
    expect($job->cdnUuid)->toBe($this->uuid)->and($job->userId)->toBe($this->owner->getKey());

    $this->asset->forceDelete();
    $job->handle(app(CdnMediaClient::class));

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE');
});

it('queues the delete while the CDN is switched off', function (): void {
    config()->set('edugames.media.cdn.enabled', false);

    app(MediaUploadService::class)->deleteAssetFile($this->asset);

    Queue::assertPushed(DeleteCdnObject::class, 1);
});

it('queues nothing when the CDN delete succeeds or the object is already gone', function (int $status): void {
    Http::fake(['https://cdn.test/api/v1/media/'.$this->uuid => Http::response([], $status)]);

    app(MediaUploadService::class)->deleteAssetFile($this->asset);
    $this->asset->forceDelete();
    (new DeleteCdnObject($this->uuid, $this->owner->getKey()))->handle(app(CdnMediaClient::class));

    Queue::assertNothingPushed();
})->with([200, 404]);

it('keeps the retry job failing while the CDN still refuses', function (): void {
    Http::fake(['https://cdn.test/api/v1/media/'.$this->uuid => Http::response([], 500)]);

    $this->asset->forceDelete();
    (new DeleteCdnObject($this->uuid, $this->owner->getKey()))->handle(app(CdnMediaClient::class));
})->throws(App\Services\Media\CdnMediaException::class);

it('stops the retry while a media row still needs the object', function (string $hold): void {
    Http::fake();
    match ($hold) {
        'blocked' => $this->asset->forceFill(['metadata' => ['cdn' => [
            'uuid' => $this->uuid, 'status' => 'blocked', 'scan_status' => 'blocked', 'unavailable_reason' => 'blocked',
        ]]])->save(),
        'referenced' => Profile::query()->updateOrCreate(['user_id' => $this->owner->getKey()], ['avatar_media_id' => $this->asset->getKey()]),
    };

    (new DeleteCdnObject($this->uuid, $this->owner->getKey()))->handle(app(CdnMediaClient::class));

    Http::assertNothingSent();
})->with(['blocked', 'referenced']);

it('sends the retry for a blocked object whose removal the account asked for', function (): void {
    Http::fake(['https://cdn.test/api/v1/media/'.$this->uuid => Http::response([], 200)]);
    $this->asset->forceFill(['metadata' => ['cdn' => [
        'uuid' => $this->uuid, 'status' => 'blocked', 'scan_status' => 'blocked', 'unavailable_reason' => 'blocked',
    ]]])->save();

    (new DeleteCdnObject($this->uuid, $this->owner->getKey(), keepBlocked: false))->handle(app(CdnMediaClient::class));

    Http::assertSentCount(1);
});
