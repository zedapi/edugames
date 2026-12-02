<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    Cache::flush();
});

function serveEdgeSet(User $owner, string $visibility): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Serve Edge Set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);
}

function serveEdgeQuestionAsset(User $owner, string $path, bool $storeFile = true): MediaAsset
{
    if ($storeFile) {
        Storage::disk('local')->put($path, 'img');
    }

    return MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => 'q.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);
}

it('returns 404 when the stored media file is missing', function (): void {
    $owner = User::factory()->create();

    $asset = serveEdgeQuestionAsset($owner, 'content/questions/gone.webp', storeFile: false);
    $set = serveEdgeSet($owner, GameContentService::VISIBILITY_PUBLIC);

    ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'media_id' => $asset->getKey(),
        'type' => 'question',
        'prompt' => 'Missing file?',
        'sort_order' => 1,
    ]);

    $this->get('/uz/images/'.$asset->uuid)->assertNotFound();
});

it('returns 404 for an unknown media kind', function (): void {
    $owner = User::factory()->create();

    Storage::disk('local')->put('content/questions/x.webp', 'img');

    $asset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/questions/x.webp',
        'original_name' => 'x.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => 'totally-unknown-kind',
    ]);

    $this->get('/uz/images/'.$asset->uuid)->assertNotFound();
});

it('rejects a stored path traversal in the media pipeline with a 404', function (): void {
    $owner = User::factory()->create();

    // A legacy row whose path escapes the disk root must never resolve; flysystem
    // raises PathTraversalDetected and the controller has to answer 404, not 500.
    $asset = serveEdgeQuestionAsset($owner, '../../../../etc/passwd', storeFile: false);
    $set = serveEdgeSet($owner, GameContentService::VISIBILITY_PUBLIC);

    ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'media_id' => $asset->getKey(),
        'type' => 'question',
        'prompt' => 'Traversal?',
        'sort_order' => 1,
    ]);

    $this->get('/uz/images/'.$asset->uuid)->assertNotFound();
});

it('denies a guest the cover image of a private set', function (): void {
    $owner = User::factory()->create();

    Storage::disk('local')->put('content/covers/private.webp', 'img');

    $asset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/covers/private.webp',
        'original_name' => 'cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::COVER_IMAGE_KIND,
    ]);

    $set = serveEdgeSet($owner, GameContentService::VISIBILITY_PRIVATE);
    $set->forceFill(['cover_media_id' => $asset->getKey()])->save();

    $this->get('/uz/games/'.$set->uuid.'/cover-image')->assertForbidden();
});

it('denies cross-user access to a temporary cover image', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    Storage::disk('local')->put('content/covers/tmp/temp.webp', 'img');

    $asset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/covers/tmp/temp.webp',
        'original_name' => 'temp.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::TEMP_COVER_IMAGE_KIND,
    ]);

    $this->actingAs($other)
        ->get('/uz/games/cover-image/'.$asset->getKey().'/temp')
        ->assertForbidden();
});

it('returns 404 for a temporary cover image whose file is missing for the owner', function (): void {
    $owner = User::factory()->create();

    $asset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/covers/tmp/gone.webp',
        'original_name' => 'gone.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::TEMP_COVER_IMAGE_KIND,
    ]);

    $this->actingAs($owner)
        ->get('/uz/games/cover-image/'.$asset->getKey().'/temp')
        ->assertNotFound();
});

it('does not let a non-owner delete another user temporary media', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    Storage::disk('local')->put('content/questions/tmp/keep.webp', 'img');

    $asset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/questions/tmp/keep.webp',
        'original_name' => 'keep.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::TEMP_QUESTION_IMAGE_KIND,
    ]);

    $this->actingAs($other)
        ->delete('/uz/games/temp-media/'.$asset->getKey())
        ->assertNotFound();

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
    Storage::disk('local')->assertExists('content/questions/tmp/keep.webp');
});
