<?php

use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryCoverUrlService;
use App\Support\MediaAssetUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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

function privateCoverAsset(): MediaAsset
{
    $owner = User::factory()->create();
    $uuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 2048,
        'kind' => 'library-cover',
        // Exactly what the CDN returns for a private asset: no preview_url, no variants.
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'visibility' => 'private',
            'preview_url' => null,
            'variants' => null,
        ]],
    ]);
}

function fakeMint(int $exp): void
{
    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*/signed-url' => Http::response([
            'data' => ['url' => 'https://cdn.edugames.uz/s/'.Str::uuid().'?exp='.$exp.'&sig=abc&c=300'],
        ]),
    ]);
}

/**
 * The defect this covers: a private asset has no `variants` and no `preview_url`, so the
 * path every other module uses returns null for every library book.
 */
it('renders a cover the variant path cannot produce', function (): void {
    $asset = privateCoverAsset();
    fakeMint(time() + 500);

    expect(MediaAssetUrl::cdnVariantUrl($asset, 'small'))->toBeNull()
        ->and(MediaAssetUrl::cdnPreviewUrl($asset))->toBeNull()
        ->and(app(LibraryCoverUrlService::class)->forAsset($asset))->toContain('/s/');
});

it('mints one url per window however many times the cover is rendered', function (): void {
    $asset = privateCoverAsset();
    fakeMint(time() + 500);

    $first = app(LibraryCoverUrlService::class)->forAsset($asset);
    $second = app(LibraryCoverUrlService::class)->forAsset($asset);

    expect($second)->toBe($first);
    Http::assertSentCount(1);
});

it('asks for a stable url by sending cache_seconds', function (): void {
    $asset = privateCoverAsset();
    fakeMint(time() + 500);

    app(LibraryCoverUrlService::class)->forAsset($asset);

    Http::assertSent(fn ($request): bool => ($request->data()['cache_seconds'] ?? null) === LibraryCoverUrlService::CACHE_SECONDS
        && ($request->data()['expires_in_seconds'] ?? null) === LibraryCoverUrlService::CACHE_SECONDS * 2);
});

/**
 * `exp` is snapped down to a shared boundary, so a mint taken mid-window dies before the
 * window does. Caching for the window length would hand out an expired URL — a 403 in the
 * reader's browser — for the remainder of it.
 */
it('never caches a minted url that is already dead', function (): void {
    $asset = privateCoverAsset();
    fakeMint(time() - 5);

    app(LibraryCoverUrlService::class)->forAsset($asset);
    app(LibraryCoverUrlService::class)->forAsset($asset);

    Http::assertSentCount(2);
});

it('does not cache a url whose expiry cannot be read', function (): void {
    $asset = privateCoverAsset();
    $uuid = data_get($asset->metadata, 'cdn.uuid');

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*/signed-url' => Http::response([
            'data' => ['url' => 'https://cdn.edugames.uz/s/'.$uuid.'?sig=abc'],
        ]),
    ]);

    app(LibraryCoverUrlService::class)->forAsset($asset);
    app(LibraryCoverUrlService::class)->forAsset($asset);

    Http::assertSentCount(2);
});

/**
 * A catalogue page renders twelve covers and the detail page four more, each its own
 * mint. Letting the exception out turned one unreachable asset into a 500 on the whole
 * catalogue, the book page and the admin list — where every call site already guards for
 * a null cover and would have rendered the page without the image.
 */
it('degrades to no cover when the cdn refuses the mint', function (): void {
    $asset = privateCoverAsset();

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*/signed-url' => Http::response(['detail' => 'boom'], 500),
    ]);

    expect(app(LibraryCoverUrlService::class)->forAsset($asset))->toBeNull();
});

it('stops asking for a window after the cdn refused', function (): void {
    $asset = privateCoverAsset();

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*/signed-url' => Http::response(['detail' => 'boom'], 500),
    ]);

    app(LibraryCoverUrlService::class)->forAsset($asset);
    $sentAfterFirst = 0;
    Http::assertSent(function () use (&$sentAfterFirst): bool {
        $sentAfterFirst++;

        return true;
    });

    app(LibraryCoverUrlService::class)->forAsset($asset);

    Http::assertSentCount($sentAfterFirst);
});

it('returns nothing for an asset that is not ready', function (): void {
    $asset = privateCoverAsset();
    $metadata = $asset->metadata;
    $metadata['cdn']['status'] = 'failed';
    $asset->forceFill(['metadata' => $metadata])->save();

    Http::fake();

    expect(app(LibraryCoverUrlService::class)->forAsset($asset->fresh()))->toBeNull();
    Http::assertNothingSent();
});
