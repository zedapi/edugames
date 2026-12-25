<?php

use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Library\LibraryBookManagementService;
use App\Services\Media\CdnMediaClient;
use App\Services\Media\MediaUploadService;
use App\Support\CdnAssetMetadata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'edugames.media.cdn.enabled' => true,
        'edugames.media.cdn.internal_url' => 'https://cdn.edugames.uz',
        'edugames.media.cdn.base_url' => 'https://cdn.edugames.uz',
        'edugames.media.cdn.api_prefix' => '/api/v1',
        'edugames.media.cdn.hmac_secret' => 'test-secret',
        'edugames.media.cdn.ca_bundle' => null,
    ]);
    $this->uuid = (string) Str::uuid();
    $this->asset = MediaAsset::query()->create([
        'uuid' => $this->uuid,
        'user_id' => User::factory()->create()->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$this->uuid,
        'original_name' => 'a.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::TEMP_QUESTION_IMAGE_KIND,
        'metadata' => ['width' => 40, 'cdn' => cdnStateWriteData($this->uuid, 'processing')],
    ]);
});

function cdnStateWriteData(string $uuid, string $state): array
{
    return [
        'uuid' => $uuid,
        'status' => ['ready' => 'ready', 'processing' => 'processing', 'blocked' => 'failed'][$state],
        'scan_status' => ['ready' => 'clean', 'processing' => 'pending', 'blocked' => 'blocked'][$state],
        'unavailable_reason' => $state === 'blocked' ? 'blocked' : null,
        'preview_url' => $state === 'ready' ? 'https://cdn.edugames.uz/f/'.$uuid.'.webp' : null,
    ];
}

function cdnStateWriteStore(MediaAsset $asset, array $metadata): void
{
    DB::table('media_assets')->where('id', $asset->getKey())->update(['metadata' => json_encode($metadata)]);
}

function cdnStateWriteWebhook(array $data): Illuminate\Testing\TestResponse
{
    $body = json_encode(['event' => 'media.ready', 'data' => $data], JSON_UNESCAPED_SLASHES);
    $timestamp = (string) time();
    $nonce = (string) Str::uuid();
    $digest = hash('sha256', $body);

    return test()->call('POST', '/webhooks/cdn-media', [], [], [], [
        'HTTP_X_EDUGAMES_TIMESTAMP' => $timestamp,
        'HTTP_X_EDUGAMES_NONCE' => $nonce,
        'HTTP_X_EDUGAMES_USER_ID' => '1',
        'HTTP_X_EDUGAMES_PERMISSIONS' => 'media.webhook',
        'HTTP_X_EDUGAMES_BODY_SHA256' => $digest,
        'HTTP_X_EDUGAMES_SIGNATURE' => app(CdnMediaClient::class)
            ->signatureFor('POST', '/webhooks/cdn-media', $timestamp, $nonce, '1', 'media.webhook', $digest),
        'CONTENT_TYPE' => 'application/json',
    ], $body);
}

it('keeps a block that was stored while the older answer was on its way', function (string $writer): void {
    $ready = cdnStateWriteData($this->uuid, 'ready');
    $block = fn () => cdnStateWriteStore($this->asset, [
        'width' => 40, 'note' => 'kept', 'refused' => true, 'cdn' => cdnStateWriteData($this->uuid, 'blocked'),
    ]);
    Http::fake(function () use ($block, $ready) {
        $block();

        return Http::response(['data' => $ready]);
    });

    match ($writer) {
        'image' => $this->actingAs($this->asset->user()->firstOrFail())->get('/uz/images/'.$this->uuid),
        'refresh' => app(MediaUploadService::class)->refreshCdnState($this->asset),
        'library' => (function () use ($block, $ready): void {
            $block();
            (fn () => $this->projectCdn(test()->asset, $ready))->call(app(LibraryBookManagementService::class));
        })(),
        'webhook' => (function () use ($block, $ready): void {
            $block();
            cdnStateWriteWebhook($ready)->assertOk();
        })(),
    };

    $stored = json_decode((string) DB::table('media_assets')->where('id', $this->asset->getKey())->value('metadata'), true);

    expect(data_get($stored, 'cdn.unavailable_reason'))->toBe('blocked')
        ->and(data_get($stored, 'cdn.status'))->toBe('failed')
        ->and($stored['note'] ?? null)->toBe('kept')
        ->and($stored['refused'] ?? null)->toBeTrue();
})->with(['image', 'refresh', 'library', 'webhook']);

it('hands the caller the state that was kept', function (): void {
    cdnStateWriteStore($this->asset, ['cdn' => cdnStateWriteData($this->uuid, 'blocked')]);

    CdnAssetMetadata::store($this->asset, cdnStateWriteData($this->uuid, 'ready'));

    expect(data_get($this->asset->metadata, 'cdn.unavailable_reason'))->toBe('blocked')
        ->and($this->asset->isDirty())->toBeFalse();
});

it('accepts an answer asked for after the block was known', function (): void {
    cdnStateWriteStore($this->asset, ['refused' => true, 'cdn' => cdnStateWriteData($this->uuid, 'blocked')]);
    Http::fake(['*' => Http::response(['data' => cdnStateWriteData($this->uuid, 'ready')])]);

    $asset = app(MediaUploadService::class)->refreshCdnState($this->asset->fresh());

    expect(data_get($asset->metadata, 'cdn.status'))->toBe('ready')
        ->and(data_get($this->asset->fresh()->metadata, 'cdn.unavailable_reason'))->toBeNull()
        ->and($this->asset->fresh()->metadata)->not->toHaveKey('refused');
});

it('keeps what another request added to the stored details', function (): void {
    cdnStateWriteStore($this->asset, ['width' => 40, 'note' => 'kept', 'cdn' => cdnStateWriteData($this->uuid, 'processing')]);

    CdnAssetMetadata::store($this->asset, cdnStateWriteData($this->uuid, 'ready'));

    expect($this->asset->fresh()->metadata)->toMatchArray(['width' => 40, 'note' => 'kept'])
        ->and(data_get($this->asset->metadata, 'cdn.status'))->toBe('ready');
});
