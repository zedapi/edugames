<?php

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

function temporaryMediaAsset(User $owner, string $kind, string $path, int $hoursOld): MediaAsset
{
    Storage::disk('local')->put($path, 'bin');

    $asset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => basename($path),
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => $kind,
    ]);

    $asset->forceFill(['created_at' => now()->subHours($hoursOld)])->save();

    return $asset;
}

it('purges temporary media older than the cutoff, removing the row and the file', function (): void {
    $owner = User::factory()->create();

    $asset = temporaryMediaAsset(
        $owner,
        GameContentService::TEMP_QUESTION_IMAGE_KIND,
        'content/questions/tmp/'.Str::uuid().'.webp',
        48,
    );

    $this->artisan('media:prune-temporary', ['--hours' => 24])->assertSuccessful();

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeFalse();
    Storage::disk('local')->assertMissing($asset->path);
});

it('keeps temporary media newer than the cutoff', function (): void {
    $owner = User::factory()->create();

    $asset = temporaryMediaAsset(
        $owner,
        GameContentService::TEMP_COVER_IMAGE_KIND,
        'content/covers/tmp/'.Str::uuid().'.webp',
        2,
    );

    $this->artisan('media:prune-temporary', ['--hours' => 24])->assertSuccessful();

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
    Storage::disk('local')->assertExists($asset->path);
});

it('never purges permanent (non-temporary) media even when it is old', function (): void {
    $owner = User::factory()->create();

    $asset = temporaryMediaAsset(
        $owner,
        GameContentService::QUESTION_IMAGE_KIND,
        'content/questions/'.Str::uuid().'.webp',
        240,
    );

    $this->artisan('media:prune-temporary', ['--hours' => 24])->assertSuccessful();

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
    Storage::disk('local')->assertExists($asset->path);
});

// A live builder draft may still reference an aged temp asset; purging it breaks
// the resumed draft's previews and silently drops the image on save (the draft
// window is 14 days, the media window 24 hours). Referenced assets wait for the
// draft prune to release them.
it('keeps aged temporary media that a live builder draft still references', function (): void {
    $owner = User::factory()->create();

    $referenced = temporaryMediaAsset(
        $owner,
        GameContentService::TEMP_QUESTION_IMAGE_KIND,
        'content/questions/tmp/'.Str::uuid().'.webp',
        48,
    );

    $orphan = temporaryMediaAsset(
        $owner,
        GameContentService::TEMP_QUESTION_IMAGE_KIND,
        'content/questions/tmp/'.Str::uuid().'.webp',
        48,
    );

    \App\Models\GameBuilderDraft::query()->create([
        'user_id' => $owner->getKey(),
        'game_key' => GameContentService::GAME_TUG_OF_WAR,
        'draft_key' => 'tug_of_war:new',
        'payload' => [
            'v' => 1,
            'questions' => [
                ['prompt' => 'Savol', 'temp_image_uuid' => (string) $referenced->uuid],
            ],
        ],
    ]);

    $this->artisan('media:prune-temporary', ['--hours' => 24])->assertSuccessful();

    expect(MediaAsset::query()->whereKey($referenced->getKey())->exists())->toBeTrue()
        ->and(MediaAsset::query()->whereKey($orphan->getKey())->exists())->toBeFalse();
    Storage::disk('local')->assertExists($referenced->path);
    Storage::disk('local')->assertMissing($orphan->path);
});

it('reads the expired files in portions and purges every one', function (): void {
    $owner = User::factory()->create();
    $rows = array_map(fn (int $number): array => [
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'content/questions/tmp/'.$number.'.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::TEMP_QUESTION_IMAGE_KIND,
        'created_at' => now()->subHours(48),
        'updated_at' => now()->subHours(48),
    ], range(1, 205));
    DB::table('media_assets')->insert($rows);

    $largest = 0;
    $read = 0;
    MediaAsset::retrieved(function () use (&$read): void {
        $read++;
    });
    MediaAsset::deleting(function () use (&$read, &$largest): void {
        $largest = max($largest, $read);
        $read = 0;
    });

    expect(app(GameContentService::class)->pruneExpiredTemporaryMedia(now()->subHours(24)))->toBe(205)
        ->and(MediaAsset::query()->count())->toBe(0)
        ->and($largest)->toBeLessThan(205);
})->after(fn () => MediaAsset::flushEventListeners());
