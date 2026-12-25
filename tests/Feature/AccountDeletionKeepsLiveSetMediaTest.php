<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Profile\AccountDeletionService;
use App\Services\Profile\AccountErasureService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

it('keeps the files the library and the blog still show and removes the personal ones', function (string $path, bool $booksTrashed): void {
    Http::preventStrayRequests();
    Http::fake(['https://cdn.test/api/v1/media/*' => Http::response([], 200)]);
    config([
        'edugames.media.cdn.enabled' => true,
        'edugames.media.cdn.base_url' => 'https://cdn.test',
        'edugames.media.cdn.internal_url' => 'https://cdn.test',
        'edugames.media.cdn.api_prefix' => '/api/v1',
        'edugames.media.cdn.hmac_secret' => 'test-secret',
        'edugames.account_deletion.enabled' => $path === 'erasure',
        'edugames.account_deletion.window_days' => 30,
        'edugames.account_deletion.effective_from' => null,
        'edugames.account_deletion.fingerprint_secret' => 'account-fingerprint-test-secret',
        'edugames.account_deletion.fingerprint_key_version' => 1,
    ]);

    $owner = User::factory()->create();
    $uuids = [];
    $media = function (string $kind) use ($owner, &$uuids): int {
        $uuid = (string) Str::uuid();
        $id = (int) DB::table('media_assets')->insertGetId([
            'uuid' => $uuid,
            'user_id' => $owner->getKey(),
            'disk' => 'cdn',
            'path' => 'cdn/'.$uuid,
            'mime_type' => 'image/webp',
            'kind' => $kind,
            'metadata' => json_encode(['cdn' => ['uuid' => $uuid, 'status' => 'ready']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $uuids[$id] = $uuid;

        return $id;
    };

    $pdf = $media('library-book');
    $bookCover = $media('library-cover');
    $postCover = $media('blog-cover');
    $categoryImage = $media('blog-category');
    $avatar = $media('avatar');
    $setImage = $media('game-cover');
    $trashedAt = $booksTrashed ? now() : null;

    DB::table('library_books')->insert([
        'public_id' => (string) Str::ulid(),
        'slug' => 'kitob',
        'active_slug' => $booksTrashed ? null : 'kitob',
        'book_type' => 'textbook',
        'access_level' => 'free',
        'language' => 'uz',
        'title' => 'Kitob',
        'pdf_media_id' => $pdf,
        'cover_media_id' => $bookCover,
        'is_active' => ! $booksTrashed,
        'created_by_id' => $owner->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
        'deleted_at' => $trashedAt,
    ]);
    $categoryId = (int) DB::table('blog_categories')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'created_by_id' => $owner->getKey(),
        'locale' => 'uz',
        'title' => 'Bo‘lim',
        'slug' => 'bolim',
        'image_media_id' => $categoryImage,
        'created_at' => now(),
        'updated_at' => now(),
        'deleted_at' => $trashedAt,
    ]);
    DB::table('blog_posts')->insert([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'author_id' => $owner->getKey(),
        'category_id' => $categoryId,
        'locale' => 'uz',
        'title' => 'Maqola',
        'slug' => 'maqola',
        'content' => 'Matn',
        'cover_image_media_id' => $postCover,
        'is_published' => true,
        'published_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
        'deleted_at' => $trashedAt,
    ]);
    DB::table('profiles')->updateOrInsert(['user_id' => $owner->getKey()], ['avatar_media_id' => $avatar]);
    ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Private set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => 'private',
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 1,
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ])->forceFill(['cover_media_id' => $setImage])->save();

    app(AccountDeletionService::class)->delete($owner);

    if ($path === 'erasure') {
        expect(DB::table('media_assets')->count())->toBe(6);
        app(AccountErasureService::class)->erase(User::onlyTrashed()->findOrFail($owner->getKey()));
    }

    $deletedUuids = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->method() === 'DELETE')
        ->map(fn (Request $request): string => basename((string) parse_url($request->url(), PHP_URL_PATH)))
        ->sort()->values()->all();

    expect(DB::table('media_assets')->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all())
        ->toBe([$pdf, $bookCover, $postCover, $categoryImage])
        ->and($deletedUuids)->toBe(collect([$uuids[$avatar], $uuids[$setImage]])->sort()->values()->all())
        ->and((int) DB::table('library_books')->value('pdf_media_id'))->toBe($pdf);
})->with(['closure', 'erasure'])->with(['shown' => false, 'taken down' => true]);
