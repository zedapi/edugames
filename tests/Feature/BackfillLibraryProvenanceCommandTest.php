<?php

use App\Models\LibraryBook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function provenanceRoot(): string
{
    $root = sys_get_temp_dir().'/library-provenance-'.Str::random(8);
    mkdir($root, 0777, true);

    return $root;
}

function provenanceFolder(string $root, string $id, mixed $pdfUrl): void
{
    mkdir($root.'/'.$id, 0777, true);
    file_put_contents($root.'/'.$id.'/book.json', json_encode(['pdfUrl' => $pdfUrl]));
}

function provenanceBook(array $overrides = []): LibraryBook
{
    $slug = 'tarbiya-'.Str::lower(Str::random(8));

    return LibraryBook::query()->create(array_replace([
        'public_id' => (string) Str::ulid(),
        'title' => 'Tarbiya',
        'slug' => $slug,
        'active_slug' => $slug,
        'language' => 'uz',
        'book_type' => 'textbook',
        'access_level' => 'paid',
        'is_active' => false,
        'import_reference' => 'book-a',
    ], $overrides));
}

it('reports what it would write and changes nothing on a dry run', function (): void {
    $root = provenanceRoot();
    provenanceFolder($root, 'book-a', 'https://cdn.edubaza.uz/library/books/a.pdf');
    $book = provenanceBook();
    $owner = User::factory()->create();

    $this->artisan('library:backfill-provenance', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
    ])->assertSuccessful()->expectsOutputToContain('book book-a would_update');

    expect($book->fresh()->source_url)->toBeNull();
});

it('writes the source url the folder records', function (): void {
    $root = provenanceRoot();
    provenanceFolder($root, 'book-a', 'https://cdn.edubaza.uz/library/books/a.pdf');
    $book = provenanceBook();
    $owner = User::factory()->create();

    $this->artisan('library:backfill-provenance', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('book book-a updated');

    expect($book->fresh()->source_url)->toBe('https://cdn.edubaza.uz/library/books/a.pdf');
});

it('leaves a row that already records provenance alone', function (): void {
    $root = provenanceRoot();
    provenanceFolder($root, 'book-a', 'https://cdn.edubaza.uz/library/books/a.pdf');
    $book = provenanceBook(['rights_note' => 'Owner holds the file.']);
    $owner = User::factory()->create();

    Artisan::call('library:backfill-provenance', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ]);

    expect(Artisan::output())->not->toContain('book-a')
        ->and($book->fresh()->source_url)->toBeNull();
});

it('names a row whose folder is gone instead of guessing', function (): void {
    $root = provenanceRoot();
    provenanceBook(['import_reference' => 'book-missing']);
    $owner = User::factory()->create();

    $this->artisan('library:backfill-provenance', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('book book-missing no_folder');
});

it('names a row whose book.json records no url', function (): void {
    $root = provenanceRoot();
    provenanceFolder($root, 'book-a', null);
    provenanceBook();
    $owner = User::factory()->create();

    $this->artisan('library:backfill-provenance', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('book book-a no_url');
});

it('refuses a url the model will not store rather than reporting it written', function (): void {
    $root = provenanceRoot();
    provenanceFolder($root, 'book-a', 'http://cdn.edubaza.uz/library/books/a.pdf');
    $book = provenanceBook();
    $owner = User::factory()->create();

    $this->artisan('library:backfill-provenance', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('book book-a refused source_url_rejected');

    expect($book->fresh()->source_url)->toBeNull();
});

it('refuses to run without a readable directory', function (): void {
    $owner = User::factory()->create();

    $this->artisan('library:backfill-provenance', [
        '--dir' => '/nowhere/at/all',
        '--owner' => $owner->getKey(),
    ])->assertFailed();
});

it('refuses to run without an operator', function (): void {
    $this->artisan('library:backfill-provenance', [
        '--dir' => provenanceRoot(),
    ])->assertFailed()->expectsOutputToContain('owner_missing');
});
