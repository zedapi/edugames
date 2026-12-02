<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\LegacyGameMediaImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');

    $this->legacyMediaBasePath = storage_path('framework/testing/legacy-media-'.Str::uuid());

    File::ensureDirectoryExists($this->legacyMediaBasePath.'/uploads/true_false');

    // Raster image → supported.
    File::copy(
        base_path('tests/Fixtures/avatar-fixture.png'),
        $this->legacyMediaBasePath.'/uploads/true_false/photo.png',
    );

    // SVG by extension → rejected.
    File::put(
        $this->legacyMediaBasePath.'/uploads/true_false/logo.svg',
        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    );

    // SVG payload disguised behind a raster extension → rejected by mime sniffing.
    File::put(
        $this->legacyMediaBasePath.'/uploads/true_false/disguised.png',
        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    );
});

afterEach(function (): void {
    File::deleteDirectory($this->legacyMediaBasePath);
});

function legacyMediaItem(ContentSet $set, string $legacyPath, int $sortOrder): ContentItem
{
    return ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'type' => GameContentService::ITEM_TRUE_FALSE,
        'prompt' => 'Legacy statement '.$sortOrder,
        'sort_order' => $sortOrder,
        'answer_payload' => ['correct' => true, 'legacy_media' => $legacyPath],
    ]);
}

it('imports raster legacy media but skips svg by extension and by sniffed mime', function (): void {
    $owner = User::factory()->create();

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Legacy true/false set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TRUE_FALSE],
    ]);

    $png = legacyMediaItem($set, '/uploads/true_false/photo.png', 0);
    $svg = legacyMediaItem($set, '/uploads/true_false/logo.svg', 1);
    $disguised = legacyMediaItem($set, '/uploads/true_false/disguised.png', 2);

    $report = LegacyGameMediaImporter::make($this->legacyMediaBasePath)->apply();

    expect($report['images']['migrated'])->toBe(1)
        ->and($report['images']['unsupported_type'])->toBe(2)
        ->and(MediaAsset::query()->count())->toBe(1);

    // The raster image entered the media pipeline …
    $importedAsset = MediaAsset::query()->firstOrFail();

    expect($png->fresh()->media_id)->toBe($importedAsset->getKey())
        ->and($importedAsset->mime_type)->toBe('image/png')
        ->and($importedAsset->kind)->toBe(GameContentService::QUESTION_IMAGE_KIND);

    Storage::disk('local')->assertExists($importedAsset->path);

    // … while both SVG payloads stayed out of it (stored-XSS vector).
    expect($svg->fresh()->media_id)->toBeNull()
        ->and($svg->fresh()->answer_payload)->not->toHaveKey('legacy_media')
        ->and($disguised->fresh()->media_id)->toBeNull()
        ->and($disguised->fresh()->answer_payload)->not->toHaveKey('legacy_media');
});

it('refuses legacy game media paths that escape the source root', function (): void {
    $owner = User::factory()->create();
    $escapedPath = dirname($this->legacyMediaBasePath).'/escaped.png';
    File::copy(base_path('tests/Fixtures/avatar-fixture.png'), $escapedPath);

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Legacy traversal set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TRUE_FALSE],
    ]);

    $item = legacyMediaItem($set, '../escaped.png', 0);

    $report = LegacyGameMediaImporter::make($this->legacyMediaBasePath)->apply();

    expect($report['images']['missing_file'])->toBe(1)
        ->and($report['images']['migrated'])->toBe(0)
        ->and($item->fresh()->media_id)->toBeNull()
        ->and($item->fresh()->answer_payload)->not->toHaveKey('legacy_media')
        ->and(MediaAsset::query()->count())->toBe(0);

    File::delete($escapedPath);
});

it('uploads legacy game media to the cdn with the set owner id and stores cdn metadata', function (): void {
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 1);
    config()->set('edugames.media.cdn.poll_ready_sleep_ms', 50);

    $owner = User::factory()->create();
    $uuid = (string) Str::uuid();

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response([
            'data' => [
                'uuid' => $uuid,
                'type' => 'image',
                'status' => 'processing',
                'visibility' => 'public',
                'scan_status' => 'pending',
                'mime_type' => 'image/png',
                'detected_mime_type' => 'image/png',
                'size' => 1234,
                'preview_url' => null,
                'variants' => null,
                'width' => 96,
                'height' => 96,
                'duration' => null,
                'created_at' => '2026-07-12T09:14:00Z',
            ],
        ], 201),
        'https://cdn.test/api/v1/media/'.$uuid => Http::response([
            'data' => [
                'uuid' => $uuid,
                'type' => 'image',
                'status' => 'ready',
                'visibility' => 'public',
                'scan_status' => 'clean',
                'mime_type' => 'image/webp',
                'detected_mime_type' => 'image/webp',
                'size' => 2048,
                'preview_url' => 'https://cdn.edugames.uz/f/'.$uuid.'.webp',
                'variants' => [
                    'thumb' => 'https://cdn.edugames.uz/f/'.$uuid.'-thumb.webp',
                    'small' => 'https://cdn.edugames.uz/f/'.$uuid.'-small.webp',
                    'medium' => 'https://cdn.edugames.uz/f/'.$uuid.'-medium.webp',
                ],
                'width' => 96,
                'height' => 96,
                'duration' => null,
                'created_at' => '2026-07-12T09:14:00Z',
            ],
        ], 200),
    ]);

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Legacy CDN set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TRUE_FALSE],
    ]);

    $item = legacyMediaItem($set, '/uploads/true_false/photo.png', 0);

    $report = LegacyGameMediaImporter::make($this->legacyMediaBasePath)->apply();

    expect($report['images']['migrated'])->toBe(1)
        ->and($report['images']['missing_owner'])->toBe(0)
        ->and(MediaAsset::query()->count())->toBe(1);

    $asset = MediaAsset::query()->firstOrFail();

    expect($item->fresh()->media_id)->toBe($asset->getKey())
        ->and($asset->disk)->toBe('cdn')
        ->and($asset->path)->toBe('cdn/'.$uuid)
        ->and($asset->user_id)->toBe($owner->getKey())
        ->and(data_get($asset->metadata, 'origin_path'))->toBe('/uploads/true_false/photo.png')
        ->and(data_get($asset->metadata, 'cdn.uuid'))->toBe($uuid)
        ->and(data_get($asset->metadata, 'cdn.preview_url'))->toBe('https://cdn.edugames.uz/f/'.$uuid.'.webp')
        ->and(data_get($asset->metadata, 'cdn.variants.medium'))->toBe('https://cdn.edugames.uz/f/'.$uuid.'-medium.webp')
        ->and($asset->mime_type)->toBe('image/webp');

    expect(Storage::disk('local')->allFiles())->toBe([]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://cdn.test/api/v1/media/upload'
        && $request->header('X-Edugames-User-Id')[0] === (string) $owner->getKey()
        && $request->header('X-Edugames-Permissions')[0] === 'media.upload,media.download');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://cdn.test/api/v1/media/'.$uuid
        && $request->header('X-Edugames-User-Id')[0] === (string) $owner->getKey()
        && $request->header('X-Edugames-Permissions')[0] === 'media.download');
});
