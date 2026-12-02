<?php

use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
});

/**
 * Age a faked file so the min-age-hours guard treats it as settled.
 */
function ageOrphanFile(string $path, int $hoursOld): void
{
    touch(Storage::disk('local')->path($path), now()->subHours($hoursOld)->getTimestamp());
}

function orphanMediaContentSet(User $owner): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Prune Set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);
}

it('reports orphan media files on a dry run without deleting them', function (): void {
    Storage::disk('local')->put('content/questions/orphan.webp', 'bin');
    ageOrphanFile('content/questions/orphan.webp', 3);

    $this->artisan('media:prune-orphans', ['--min-age-hours' => 1])
        ->assertSuccessful();

    Storage::disk('local')->assertExists('content/questions/orphan.webp');
});

it('deletes an aged orphan media file only with --apply', function (): void {
    Storage::disk('local')->put('content/questions/orphan.webp', 'bin');
    ageOrphanFile('content/questions/orphan.webp', 3);

    $this->artisan('media:prune-orphans', ['--min-age-hours' => 1, '--apply' => true])
        ->assertSuccessful();

    Storage::disk('local')->assertMissing('content/questions/orphan.webp');
});

it('never deletes a media file that still has a media_assets row', function (): void {
    $owner = User::factory()->create();

    Storage::disk('local')->put('content/questions/live.webp', 'bin');
    ageOrphanFile('content/questions/live.webp', 5);

    $set = orphanMediaContentSet($owner);

    $asset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/questions/live.webp',
        'original_name' => 'live.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);

    $this->artisan('media:prune-orphans', ['--min-age-hours' => 1, '--apply' => true])
        ->assertSuccessful();

    Storage::disk('local')->assertExists('content/questions/live.webp');
    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
});

it('leaves a freshly written orphan file in place until it is old enough', function (): void {
    Storage::disk('local')->put('content/questions/fresh.webp', 'bin');

    $this->artisan('media:prune-orphans', ['--apply' => true])
        ->assertSuccessful();

    Storage::disk('local')->assertExists('content/questions/fresh.webp');
});

it('never touches files outside the managed media directories', function (): void {
    Storage::disk('local')->put('random/loose.txt', 'keep');
    ageOrphanFile('random/loose.txt', 10);

    $this->artisan('media:prune-orphans', ['--min-age-hours' => 1, '--apply' => true])
        ->assertSuccessful();

    Storage::disk('local')->assertExists('random/loose.txt');
});

it('purges media of content sets soft-deleted beyond the retention window but keeps recently trashed ones', function (): void {
    $owner = User::factory()->create();

    Storage::disk('local')->put('content/covers/old.webp', 'bin');
    Storage::disk('local')->put('content/covers/recent.webp', 'bin');

    $oldAsset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/covers/old.webp',
        'original_name' => 'old.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::COVER_IMAGE_KIND,
    ]);

    $recentAsset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/covers/recent.webp',
        'original_name' => 'recent.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::COVER_IMAGE_KIND,
    ]);

    $oldSet = orphanMediaContentSet($owner);
    $oldSet->forceFill(['cover_media_id' => $oldAsset->getKey()])->save();
    $oldSet->delete();
    DB::table('content_sets')->where('id', $oldSet->getKey())->update(['deleted_at' => now()->subDays(40)]);

    $recentSet = orphanMediaContentSet($owner);
    $recentSet->forceFill(['cover_media_id' => $recentAsset->getKey()])->save();
    $recentSet->delete();
    DB::table('content_sets')->where('id', $recentSet->getKey())->update(['deleted_at' => now()->subDays(5)]);

    $this->artisan('media:prune-orphans', ['--days' => 30, '--min-age-hours' => 1, '--apply' => true])
        ->assertSuccessful();

    // Long-trashed set media is purged (row and file together).
    expect(MediaAsset::withTrashed()->whereKey($oldAsset->getKey())->exists())->toBeFalse();
    Storage::disk('local')->assertMissing('content/covers/old.webp');

    // Recently trashed media is still restorable, so it must survive.
    expect(MediaAsset::query()->whereKey($recentAsset->getKey())->exists())->toBeTrue();
    Storage::disk('local')->assertExists('content/covers/recent.webp');
});

it('is idempotent: a second apply run deletes nothing and keeps in-use media', function (): void {
    $owner = User::factory()->create();

    Storage::disk('local')->put('content/questions/orphan.webp', 'bin');
    ageOrphanFile('content/questions/orphan.webp', 5);

    Storage::disk('local')->put('content/questions/live.webp', 'bin');
    ageOrphanFile('content/questions/live.webp', 5);

    $liveAsset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/questions/live.webp',
        'original_name' => 'live.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);

    $this->artisan('media:prune-orphans', ['--min-age-hours' => 1, '--apply' => true])->assertSuccessful();
    $this->artisan('media:prune-orphans', ['--min-age-hours' => 1, '--apply' => true])->assertSuccessful();

    Storage::disk('local')->assertMissing('content/questions/orphan.webp');
    Storage::disk('local')->assertExists('content/questions/live.webp');
    expect(MediaAsset::query()->whereKey($liveAsset->getKey())->exists())->toBeTrue();
});
