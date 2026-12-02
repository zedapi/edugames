<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Profile\AccountDeletionService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

/**
 * O-131: O-102 keeps a deleted author's sets, and the images are half of that content.
 * The media a set that is not itself trashed still points at survives the deletion — the
 * cover, an item's image and an option's image — while the avatar, an unreferenced upload
 * and the cover of a trashed set are purged as before.
 */
it('keeps the media of a live set and purges the rest of a deleted account\'s uploads', function (): void {
    $owner = User::factory()->create();

    $media = fn (string $name): int => (int) DB::table('media_assets')->insertGetId([
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => 'content/'.$name.'.webp',
        'mime_type' => 'image/webp',
        'kind' => 'image',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $cover = $media('cover');
    $itemImage = $media('item');
    $optionImage = $media('option');
    $trashedCover = $media('trashed-cover');
    $avatar = $media('avatar');
    $loose = $media('loose');

    $set = fn (string $title, ?int $coverId): ContentSet => tap(ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => 'public',
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 1,
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]), fn (ContentSet $row) => $row->forceFill(['cover_media_id' => $coverId])->save());

    $live = $set('Live set', $cover);
    $trashed = $set('Trashed set', $trashedCover);
    $trashed->delete();

    $item = ContentItem::query()->create([
        'set_id' => $live->getKey(),
        'type' => 'question',
        'prompt' => 'Savol',
        'sort_order' => 0,
    ]);
    DB::table('content_items')->where('id', $item->getKey())->update(['media_id' => $itemImage]);

    $option = ContentItemOption::query()->create([
        'item_id' => $item->getKey(),
        'text' => 'Javob',
        'is_correct' => true,
        'sort_order' => 0,
    ]);
    DB::table('content_item_options')->where('id', $option->getKey())->update(['media_id' => $optionImage]);

    DB::table('profiles')->updateOrInsert(['user_id' => $owner->getKey()], ['avatar_media_id' => $avatar]);

    app(AccountDeletionService::class)->delete($owner);

    $remaining = DB::table('media_assets')->pluck('id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();

    expect(User::query()->find($owner->getKey()))->toBeNull()
        ->and($remaining)->toBe(collect([$cover, $itemImage, $optionImage])->sort()->values()->all())
        ->and((int) DB::table('content_sets')->where('id', $live->getKey())->value('cover_media_id'))->toBe($cover)
        ->and((int) DB::table('content_items')->where('id', $item->getKey())->value('media_id'))->toBe($itemImage)
        ->and($loose)->not->toBeIn($remaining);
});

/**
 * ARCH-12 (`2026-09-25-audit-02.md` ARCH-03), owner answer 2026-09-25: terms §4 keeps only
 * content the author had already published. A private set is trashed with the account and its
 * images are purged; the public set and its image stay.
 */
it('trashes a deleted account\'s private sets and their images while the public ones stay', function (): void {
    $owner = User::factory()->create();

    $media = fn (string $name): int => (int) DB::table('media_assets')->insertGetId([
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => 'content/'.$name.'.webp',
        'mime_type' => 'image/webp',
        'kind' => 'image',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $publicCover = $media('public-cover');
    $privateCover = $media('private-cover');

    $set = fn (string $title, string $visibility, int $coverId): ContentSet => tap(ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 1,
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]), fn (ContentSet $row) => $row->forceFill(['cover_media_id' => $coverId])->save());

    $public = $set('Public set', GameContentService::VISIBILITY_PUBLIC, $publicCover);
    $private = $set('Private set', GameContentService::VISIBILITY_PRIVATE, $privateCover);

    app(AccountDeletionService::class)->delete($owner);

    expect(ContentSet::query()->find($public->getKey()))->not->toBeNull()
        ->and(ContentSet::query()->find($private->getKey()))->toBeNull()
        ->and(ContentSet::withTrashed()->find($private->getKey()))->not->toBeNull()
        ->and(DB::table('media_assets')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all())->toBe([$publicCover]);
});
