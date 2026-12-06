<?php

use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function publishableBook(User $owner, string $reference, bool $withProvenance = true, int $pages = 12): LibraryBook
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
            'pages' => $pages,
        ]],
    ]);

    return LibraryBook::query()->create([
        'public_id' => (string) Str::ulid(),
        'slug' => 'kitob-'.Str::lower(Str::random(6)),
        'active_slug' => 'kitob-'.Str::lower(Str::random(6)),
        'book_type' => 'textbook',
        'access_level' => 'free',
        'language' => 'uz',
        'title' => 'Chop etiladigan kitob',
        'pdf_media_id' => $pdf->getKey(),
        'pages_count' => $pages,
        'source_url' => $withProvenance ? 'https://example.test/book.pdf' : null,
        'rights_note' => null,
        'import_reference' => $reference,
        'is_active' => false,
        'created_by_id' => $owner->getKey(),
    ]);
}

it('lists what it would publish and writes nothing on a dry run', function (): void {
    $owner = User::factory()->create();
    $book = publishableBook($owner, 'dir-a');

    $this->artisan('library:publish-books')
        ->assertSuccessful()
        ->expectsOutputToContain('book dir-a valid');

    expect($book->refresh()->is_active)->toBeFalse();
});

it('publishes every unpublished book', function (): void {
    $owner = User::factory()->create();
    $first = publishableBook($owner, 'dir-a');
    $second = publishableBook($owner, 'dir-b');

    $this->artisan('library:publish-books', ['--apply' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('book dir-a published')
        ->expectsOutputToContain('book dir-b published');

    expect($first->refresh()->is_active)->toBeTrue()
        ->and($second->refresh()->is_active)->toBeTrue();
});

it('leaves a published book out of the run', function (): void {
    $owner = User::factory()->create();
    $published = publishableBook($owner, 'dir-a');
    $published->forceFill(['is_active' => true])->save();

    $this->artisan('library:publish-books', ['--apply' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('nothing_to_publish')
        ->doesntExpectOutputToContain('book dir-a');
});

it('stops on a book that records no provenance and leaves it unpublished', function (): void {
    $owner = User::factory()->create();
    $bad = publishableBook($owner, 'dir-bad', withProvenance: false);
    $good = publishableBook($owner, 'dir-good');

    $this->artisan('library:publish-books', ['--apply' => true])
        ->assertFailed()
        ->expectsOutputToContain('book dir-bad refused');

    expect($bad->refresh()->is_active)->toBeFalse()
        ->and($good->refresh()->is_active)->toBeFalse();
});

it('continues past a refused book when asked', function (): void {
    $owner = User::factory()->create();
    $bad = publishableBook($owner, 'dir-bad', withProvenance: false);
    $good = publishableBook($owner, 'dir-good');

    $this->artisan('library:publish-books', ['--apply' => true, '--continue-on-error' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('book dir-bad refused')
        ->expectsOutputToContain('book dir-good published');

    expect($bad->refresh()->is_active)->toBeFalse()
        ->and($good->refresh()->is_active)->toBeTrue();
});

it('publishes no more than the limit', function (): void {
    $owner = User::factory()->create();
    publishableBook($owner, 'dir-a');
    publishableBook($owner, 'dir-b');

    $this->artisan('library:publish-books', ['--apply' => true, '--limit' => 1])
        ->assertSuccessful()
        ->expectsOutputToContain('book dir-a published')
        ->doesntExpectOutputToContain('book dir-b');

    expect(LibraryBook::query()->where('is_active', true)->count())->toBe(1);
});

it('refuses a production run that does not ask for production', function (): void {
    $owner = User::factory()->create();
    publishableBook($owner, 'dir-a');
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('library:publish-books', ['--apply' => true])
        ->assertFailed()
        ->expectsOutputToContain('production_refused');

    expect(LibraryBook::query()->where('is_active', true)->count())->toBe(0);
});
