<?php

use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.library.enabled', true);
    config()->set('edugames.library.paid_access_enabled', true);
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 0);
});

function coverSourceRoot(): string
{
    $dir = sys_get_temp_dir().'/library-covers-'.Str::lower(Str::random(8));
    mkdir($dir);

    return $dir;
}

function coverImage(string $root, string $name): string
{
    $path = $root.'/'.$name;
    file_put_contents($path, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
    ));

    return $path;
}

function coverManifest(string $root, array $items): string
{
    $path = $root.'/manifest.json';
    file_put_contents($path, json_encode(['items' => $items], JSON_UNESCAPED_UNICODE));

    return $path;
}

function coverlessBook(User $owner, string $reference): LibraryBook
{
    $uuid = (string) Str::uuid();
    $pdf = MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'book.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 2048,
        'kind' => 'library-pdf',
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'visibility' => 'private',
            'pages' => 12,
        ]],
    ]);

    return LibraryBook::query()->create([
        'public_id' => (string) Str::ulid(),
        'slug' => 'kitob-'.Str::lower(Str::random(6)),
        'active_slug' => 'kitob-'.Str::lower(Str::random(6)),
        'book_type' => 'textbook',
        'access_level' => 'paid',
        'language' => 'uz',
        'title' => 'Muqovasiz kitob',
        'pdf_media_id' => $pdf->getKey(),
        'cover_media_id' => null,
        'pages_count' => 12,
        'source_url' => 'https://example.test/book.pdf',
        'import_reference' => $reference,
        'is_active' => false,
        'created_by_id' => $owner->getKey(),
    ]);
}

function fakeCoverUpload(): void
{
    Http::fake(fn () => Http::response(['data' => [
        'uuid' => (string) Str::uuid(),
        'status' => 'ready',
        'scan_status' => 'clean',
        'visibility' => 'private',
        'mime_type' => 'image/png',
        'size' => 68,
    ]], 201));
}

it('lists a matched cover and writes nothing on a dry run', function (): void {
    $owner = User::factory()->create();
    $book = coverlessBook($owner, 'dir-a');
    $root = coverSourceRoot();
    $manifest = coverManifest($root, [['dir' => 'dir-a', 'cover_file' => coverImage($root, 'a.png')]]);
    Http::fake();

    $this->artisan('library:attach-covers', ['--manifest' => $manifest, '--owner' => $owner->getKey()])
        ->assertSuccessful()
        ->expectsOutputToContain('book dir-a valid');

    expect($book->refresh()->cover_media_id)->toBeNull();
    Http::assertNothingSent();
});

it('attaches the cover to the row the reference names', function (): void {
    $owner = User::factory()->create();
    $book = coverlessBook($owner, 'dir-a');
    $root = coverSourceRoot();
    $manifest = coverManifest($root, [['dir' => 'dir-a', 'cover_file' => coverImage($root, 'a.png')]]);
    fakeCoverUpload();

    $this->artisan('library:attach-covers', [
        '--manifest' => $manifest,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('book dir-a attached');

    $cover = $book->refresh()->coverMedia;

    expect($book->cover_media_id)->not->toBeNull()
        ->and($cover->kind)->toBe('library-cover')
        ->and($cover->disk)->toBe('cdn')
        ->and($cover->metadata['cdn']['visibility'] ?? null)->toBe('private');
});

it('leaves a book that already carries a cover alone and uploads nothing', function (): void {
    $owner = User::factory()->create();
    $book = coverlessBook($owner, 'dir-a');
    $existing = MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/existing',
        'original_name' => 'cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 512,
        'kind' => 'library-cover',
        'metadata' => ['cdn' => ['uuid' => (string) Str::uuid(), 'status' => 'ready', 'scan_status' => 'clean', 'visibility' => 'private']],
    ]);
    $book->forceFill(['cover_media_id' => $existing->getKey()])->save();
    $root = coverSourceRoot();
    $manifest = coverManifest($root, [['dir' => 'dir-a', 'cover_file' => coverImage($root, 'a.png')]]);
    Http::fake();

    $this->artisan('library:attach-covers', [
        '--manifest' => $manifest,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('book dir-a cover_present');

    expect($book->refresh()->cover_media_id)->toBe($existing->getKey());
    Http::assertNothingSent();
});

it('stops on a reference that matches no stored book', function (): void {
    $owner = User::factory()->create();
    $root = coverSourceRoot();
    $manifest = coverManifest($root, [['dir' => 'dir-missing', 'cover_file' => coverImage($root, 'a.png')]]);
    Http::fake();

    $this->artisan('library:attach-covers', [
        '--manifest' => $manifest,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('book dir-missing refused reference_missing');

    Http::assertNothingSent();
});

it('refuses a cover that is not an image and one that is not there', function (): void {
    $owner = User::factory()->create();
    coverlessBook($owner, 'dir-a');
    coverlessBook($owner, 'dir-b');
    $root = coverSourceRoot();
    file_put_contents($root.'/notes.txt', 'not an image');
    $manifest = coverManifest($root, [
        ['dir' => 'dir-a', 'cover_file' => $root.'/notes.txt'],
        ['dir' => 'dir-b', 'cover_file' => $root.'/absent.png'],
    ]);
    Http::fake();

    $this->artisan('library:attach-covers', [
        '--manifest' => $manifest,
        '--owner' => $owner->getKey(),
        '--apply' => true,
        '--continue-on-error' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('book dir-a refused cover_not_an_image')
        ->expectsOutputToContain('book dir-b refused cover_unreadable');

    Http::assertNothingSent();
});

it('refuses a cover above the configured image ceiling', function (): void {
    $owner = User::factory()->create();
    coverlessBook($owner, 'dir-a');
    config()->set('attachments.image_max_kb', 1);
    $root = coverSourceRoot();
    $path = $root.'/big.png';
    file_put_contents($path, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
    ).str_repeat('A', 2048));
    $manifest = coverManifest($root, [['dir' => 'dir-a', 'cover_file' => $path]]);
    Http::fake();

    $this->artisan('library:attach-covers', [
        '--manifest' => $manifest,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('book dir-a refused cover_too_large');

    Http::assertNothingSent();
});

it('refuses a manifest it cannot read', function (): void {
    $owner = User::factory()->create();

    $this->artisan('library:attach-covers', [
        '--manifest' => sys_get_temp_dir().'/library-covers-absent.json',
        '--owner' => $owner->getKey(),
    ])->assertFailed()->expectsOutputToContain('manifest_unreadable');
});

it('refuses an owner the database does not hold', function (): void {
    $this->artisan('library:attach-covers', ['--manifest' => 'x.json', '--owner' => 99999])
        ->assertFailed()->expectsOutputToContain('owner_missing');
});

it('never prints the provider body when the cdn refuses the cover', function (): void {
    $owner = User::factory()->create();
    coverlessBook($owner, 'dir-a');
    $root = coverSourceRoot();
    $manifest = coverManifest($root, [['dir' => 'dir-a', 'cover_file' => coverImage($root, 'a.png')]]);
    Http::fake(fn () => Http::response('<html><body>Cloudflare Error 1020 ray id 8ab</body></html>', 500));

    $this->artisan('library:attach-covers', [
        '--manifest' => $manifest,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()
        ->expectsOutputToContain('book dir-a refused RuntimeException')
        ->doesntExpectOutputToContain('Cloudflare')
        ->doesntExpectOutputToContain('ray id');
});
