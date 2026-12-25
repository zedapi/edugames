<?php

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\ContentSet;
use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\Profile;
use App\Models\ReadingPassage;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['https://cdn.test/api/v1/media/*' => Http::response([], 200)]);
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    $this->owner = User::factory()->create();
});

function sweepCdnAsset(User $owner): MediaAsset
{
    $uuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'a.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
        'metadata' => ['cdn' => ['uuid' => $uuid]],
    ]);
}

function sweepSet(User $owner, MediaAsset $asset, ?int $trashedDaysAgo): ContentSet
{
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Sweep Set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'cover_media_id' => $asset->getKey(),
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    if ($trashedDaysAgo !== null) {
        DB::table('content_sets')->where('id', $set->getKey())->update(['deleted_at' => now()->subDays($trashedDaysAgo)]);
    }

    return $set;
}

function sweepPassage(User $owner, MediaAsset $asset, ?int $trashedDaysAgo): ReadingPassage
{
    $passage = ReadingPassage::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $owner->getKey(),
        'title' => 'Sweep Passage',
        'language' => 'uz',
        'body' => 'Text',
        'word_count' => 1,
        'visibility' => 'public',
        'source' => 'manual',
        'cover_media_id' => $asset->getKey(),
    ]);

    if ($trashedDaysAgo !== null) {
        DB::table('reading_passages')->where('id', $passage->getKey())->update(['deleted_at' => now()->subDays($trashedDaysAgo)]);
    }

    return $passage;
}

it('lists CDN images of long trashed sets without deleting anything', function (): void {
    $asset = sweepCdnAsset($this->owner);
    sweepSet($this->owner, $asset, 31);

    $this->artisan('media:prune-orphans', ['--disk' => 'cdn'])
        ->expectsTable(['Media id'], [[$asset->getKey()]])
        ->assertSuccessful();

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
    Http::assertNothingSent();
});

it('deletes a CDN image of a long trashed set only with --apply and keeps a shared one', function (): void {
    $only = sweepCdnAsset($this->owner);
    $shared = sweepCdnAsset($this->owner);
    sweepSet($this->owner, $only, 31);
    sweepSet($this->owner, $shared, 31);
    sweepSet($this->owner, $shared, null);

    $this->artisan('media:prune-orphans', ['--disk' => 'cdn', '--apply' => true])->assertSuccessful();

    expect(MediaAsset::withTrashed()->whereKey($only->getKey())->exists())->toBeFalse()
        ->and(MediaAsset::query()->whereKey($shared->getKey())->exists())->toBeTrue();
    Http::assertSentCount(1);
});

it('never lists an image another surface still shows', function (string $table, string $column): void {
    $asset = sweepCdnAsset($this->owner);
    sweepSet($this->owner, $asset, 31);
    $id = $asset->getKey();
    $own = ['public_id' => (string) Str::ulid(), 'slug' => 'sweep-'.Str::lower(Str::random(8))];

    match ($table) {
        'profiles' => Profile::query()->updateOrCreate(['user_id' => $this->owner->getKey()], ['avatar_media_id' => $id]),
        'library_books' => LibraryBook::query()->create([
            ...$own, 'book_type' => 'textbook', 'access_level' => 'free', 'language' => 'uz', 'title' => 'Book',
            'created_by_id' => $this->owner->getKey(), $column => $id,
        ]),
        'blog_categories' => BlogCategory::query()->create([
            ...$own, 'translation_key' => (string) Str::ulid(), 'created_by_id' => $this->owner->getKey(),
            'locale' => 'uz', 'title' => 'Category', $column => $id,
        ]),
        'blog_posts' => BlogPost::query()->create([
            ...$own, 'translation_key' => (string) Str::ulid(), 'author_id' => $this->owner->getKey(),
            'locale' => 'uz', 'title' => 'Post', 'content' => 'Text', $column => $id,
        ]),
        'support_attachments' => SupportTicket::query()->create([
            'public_id' => 'sup-sweep-001', 'user_id' => $this->owner->getKey(),
            'category' => SupportTicket::CATEGORY_TECHNICAL, 'subject' => 'Sweep',
            'status' => SupportTicket::STATUS_NEW, 'locale' => 'uz', 'last_message_at' => now(),
        ])->messages()->create([
            'sender_id' => $this->owner->getKey(), 'sender_role' => SupportMessage::ROLE_USER,
            'type' => SupportMessage::TYPE_MESSAGE, 'message' => 'Text',
        ])->attachments()->create([$column => $id]),
    };

    $this->artisan('media:prune-orphans', ['--disk' => 'cdn'])
        ->doesntExpectOutputToContain('Media id')
        ->assertSuccessful();
    $this->artisan('media:prune-orphans', ['--disk' => 'cdn', '--apply' => true])->assertSuccessful();

    expect(MediaAsset::query()->whereKey($id)->exists())->toBeTrue();
    Http::assertNothingSent();
})->with([
    'avatar' => ['profiles', 'avatar_media_id'],
    'book file' => ['library_books', 'pdf_media_id'],
    'book cover' => ['library_books', 'cover_media_id'],
    'blog category' => ['blog_categories', 'image_media_id'],
    'blog cover' => ['blog_posts', 'cover_image_media_id'],
    'support attachment' => ['support_attachments', 'media_id'],
]);

it('lists the cover of a long trashed reading passage without deleting anything', function (): void {
    $old = sweepCdnAsset($this->owner);
    $recent = sweepCdnAsset($this->owner);
    $live = sweepCdnAsset($this->owner);
    $sharedWithLive = sweepCdnAsset($this->owner);
    $sharedWithTrashedSet = sweepCdnAsset($this->owner);
    sweepPassage($this->owner, $old, 31);
    sweepPassage($this->owner, $recent, 29);
    sweepPassage($this->owner, $live, null);
    sweepPassage($this->owner, $sharedWithLive, 31);
    sweepPassage($this->owner, $sharedWithLive, null);
    sweepPassage($this->owner, $sharedWithTrashedSet, 31);
    sweepSet($this->owner, $sharedWithTrashedSet, 31);

    $this->artisan('media:prune-orphans', ['--disk' => 'cdn'])
        ->expectsTable(['Media id'], [[$old->getKey()], [$sharedWithTrashedSet->getKey()]])
        ->assertSuccessful();

    expect(MediaAsset::query()->count())->toBe(5)
        ->and(ReadingPassage::withTrashed()->whereNotNull('cover_media_id')->count())->toBe(6);
    Http::assertNothingSent();
});

it('keeps a trashed set image that a live reading passage shows', function (): void {
    $asset = sweepCdnAsset($this->owner);
    sweepSet($this->owner, $asset, 31);
    sweepPassage($this->owner, $asset, null);

    $this->artisan('media:prune-orphans', ['--disk' => 'cdn', '--apply' => true])->assertSuccessful();

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
    Http::assertNothingSent();
});

it('removes the cover of a long trashed reading passage only with --apply', function (): void {
    $only = sweepCdnAsset($this->owner);
    $shared = sweepCdnAsset($this->owner);
    $passage = sweepPassage($this->owner, $only, 31);
    sweepPassage($this->owner, $shared, 31);
    sweepPassage($this->owner, $shared, 29);

    $this->artisan('media:prune-orphans', ['--disk' => 'cdn', '--apply' => true])->assertSuccessful();

    expect(MediaAsset::withTrashed()->whereKey($only->getKey())->exists())->toBeFalse()
        ->and(MediaAsset::query()->whereKey($shared->getKey())->exists())->toBeTrue()
        ->and(ReadingPassage::withTrashed()->whereKey($passage->getKey())->exists())->toBeTrue();
    Http::assertSentCount(1);
});

it('logs the report at warning level only when it lists something', function (): void {
    Log::spy();

    $this->artisan('media:prune-orphans', ['--disk' => 'cdn'])->assertSuccessful();
    Log::shouldNotHaveReceived('warning');
    Log::shouldHaveReceived('info')->withArgs(fn (string $message): bool => $message === 'media.prune-orphans')->once();

    sweepPassage($this->owner, sweepCdnAsset($this->owner), 31);

    $this->artisan('media:prune-orphans', ['--disk' => 'cdn'])->assertSuccessful();
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'media.prune-orphans'
            && $context['disk'] === 'cdn'
            && $context['dry_run'] === true
            && $context['trashed_content_assets'] === 1
            && $context['deleted_assets'] === 0)
        ->once();
});

it('refuses to apply a CDN sweep while the CDN is not configured', function (): void {
    $asset = sweepCdnAsset($this->owner);
    sweepSet($this->owner, $asset, 31);
    config()->set('edugames.media.cdn.enabled', false);

    $this->artisan('media:prune-orphans', ['--disk' => 'cdn', '--apply' => true])->assertFailed();

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
});

it('keeps an image that gains a holder after it was listed', function (): void {
    $asset = sweepCdnAsset($this->owner);
    sweepSet($this->owner, $asset, 31);
    MediaAsset::retrieved(function (MediaAsset $row): void {
        if ($row->user_id === null) {
            return;
        }

        Profile::query()->updateOrCreate(['user_id' => $row->user_id], ['avatar_media_id' => $row->getKey()]);
    });

    $this->artisan('media:prune-orphans', ['--disk' => 'cdn', '--apply' => true])->assertSuccessful();

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
    Http::assertNothingSent();
});
