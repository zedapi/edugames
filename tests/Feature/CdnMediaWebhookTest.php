<?php

use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\CdnMediaClient;
use App\Support\CdnAssetMetadata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
});

function cdnWebhookAsset(?int $pages = null): MediaAsset
{
    $owner = User::factory()->create();
    $uuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'textbook.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 4096,
        'kind' => 'library-pdf',
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'processing',
            'scan_status' => 'pending',
            'visibility' => 'private',
            'pages' => $pages,
        ]],
    ]);
}

function cdnWebhookPost(array $payload, ?callable $mutate = null): Illuminate\Testing\TestResponse
{
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
    $digest = hash('sha256', $body);
    $headers = [
        'X-Edugames-Timestamp' => (string) time(),
        'X-Edugames-Nonce' => (string) Str::uuid(),
        'X-Edugames-User-Id' => '1',
        'X-Edugames-Roles' => '',
        'X-Edugames-Permissions' => 'media.webhook',
        'X-Edugames-Body-SHA256' => $digest,
        'Content-Type' => 'application/json',
    ];

    if ($mutate) {
        $headers = $mutate($headers, $body);
    }

    $headers['X-Edugames-Signature'] ??= app(CdnMediaClient::class)->signatureFor(
        'POST',
        '/webhooks/cdn-media',
        $headers['X-Edugames-Timestamp'],
        $headers['X-Edugames-Nonce'],
        $headers['X-Edugames-User-Id'],
        $headers['X-Edugames-Permissions'],
        $headers['X-Edugames-Body-SHA256'],
    );

    return test()->call('POST', '/webhooks/cdn-media', [], [], [], array_combine(
        array_map(fn (string $name): string => 'HTTP_'.strtoupper(str_replace('-', '_', $name)), array_keys($headers)),
        array_values($headers),
    ), $body);
}

it('persists the page count an upload never stored', function (): void {
    $projected = CdnAssetMetadata::project(['uuid' => 'u', 'status' => 'ready', 'pages' => 240]);

    expect($projected)->toHaveKey('pages')
        ->and($projected['pages'])->toBe(240)
        ->and($projected)->toHaveKey('unavailable_reason');
});

it('applies a media.ready event to the asset it names', function (): void {
    $asset = cdnWebhookAsset();
    $uuid = data_get($asset->metadata, 'cdn.uuid');

    cdnWebhookPost([
        'event' => 'media.ready',
        'data' => ['uuid' => $uuid, 'status' => 'ready', 'scan_status' => 'clean', 'pages' => 240],
    ])->assertOk()->assertJson(['status' => 'applied']);

    $fresh = $asset->fresh();

    expect(data_get($fresh->metadata, 'cdn.status'))->toBe('ready')
        ->and(data_get($fresh->metadata, 'cdn.pages'))->toBe(240);
});

/**
 * `media.quarantined` is never sent. An infected file arrives as `media.failed` carrying
 * the scan verdict, so a handler keyed on the event name alone would stay silent on it.
 */
it('records an infected file arriving as media.failed', function (): void {
    $asset = cdnWebhookAsset();
    $uuid = data_get($asset->metadata, 'cdn.uuid');

    cdnWebhookPost([
        'event' => 'media.failed',
        'data' => [
            'uuid' => $uuid,
            'status' => 'failed',
            'scan_status' => 'quarantined',
            'unavailable_reason' => 'infected',
        ],
    ])->assertOk();

    $fresh = $asset->fresh();

    expect(data_get($fresh->metadata, 'cdn.scan_status'))->toBe('quarantined')
        ->and(data_get($fresh->metadata, 'cdn.unavailable_reason'))->toBe('infected');
});

it('answers a replayed delivery without applying it twice', function (): void {
    $asset = cdnWebhookAsset();
    $uuid = data_get($asset->metadata, 'cdn.uuid');
    $payload = ['event' => 'media.ready', 'data' => ['uuid' => $uuid, 'status' => 'ready', 'pages' => 8]];
    $nonce = (string) Str::uuid();
    $pin = fn (array $headers): array => array_merge($headers, ['X-Edugames-Nonce' => $nonce]);

    cdnWebhookPost($payload, $pin)->assertOk()->assertJson(['status' => 'applied']);
    cdnWebhookPost($payload, $pin)->assertOk()->assertJson(['status' => 'duplicate']);
});

it('refuses a tampered body, a wrong signature and a stale timestamp', function (): void {
    $asset = cdnWebhookAsset();
    $uuid = data_get($asset->metadata, 'cdn.uuid');
    $payload = ['event' => 'media.ready', 'data' => ['uuid' => $uuid, 'status' => 'ready']];

    cdnWebhookPost($payload, fn (array $h): array => array_merge($h, [
        'X-Edugames-Body-SHA256' => hash('sha256', 'something else'),
    ]))->assertStatus(401);

    cdnWebhookPost($payload, fn (array $h): array => array_merge($h, [
        'X-Edugames-Signature' => 'not-the-signature',
    ]))->assertStatus(401);

    cdnWebhookPost($payload, fn (array $h): array => array_merge($h, [
        'X-Edugames-Timestamp' => (string) (time() - 3600),
    ]))->assertStatus(401);

    expect(data_get($asset->fresh()->metadata, 'cdn.status'))->toBe('processing');
});

it('refuses a delivery that does not claim media.webhook', function (): void {
    $asset = cdnWebhookAsset();
    $uuid = data_get($asset->metadata, 'cdn.uuid');

    cdnWebhookPost(
        ['event' => 'media.ready', 'data' => ['uuid' => $uuid, 'status' => 'ready']],
        fn (array $h): array => array_merge($h, ['X-Edugames-Permissions' => 'media.download']),
    )->assertStatus(401);
});

it('acknowledges an asset it has never stored rather than earning four more deliveries', function (): void {
    cdnWebhookPost([
        'event' => 'media.ready',
        'data' => ['uuid' => (string) Str::uuid(), 'status' => 'ready'],
    ])->assertOk()->assertJson(['status' => 'unknown_asset']);
});
