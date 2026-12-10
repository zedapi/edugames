<?php

use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Search\SearchDocumentIndexer;
use App\Services\Search\SearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.library.enabled', true);
});

function indexedBook(array $overrides = []): LibraryBook
{
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $uuid = (string) Str::uuid();

    $asset = MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'book.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1024,
        'kind' => 'library-pdf',
        'metadata' => ['cdn' => ['uuid' => $uuid, 'status' => 'ready', 'scan_status' => 'clean', 'pages' => 30]],
    ]);

    $slug = $overrides['active_slug'] ?? 'kitob-'.Str::lower(Str::random(8));

    return LibraryBook::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'slug' => $slug,
        'active_slug' => $slug,
        'book_type' => 'textbook',
        'access_level' => 'free',
        'language' => 'uz',
        'title' => 'Adabiyot darsligi',
        'pdf_media_id' => $asset->getKey(),
        'pages_count' => 30,
        'is_active' => true,
        'created_by_id' => $owner->getKey(),
    ], $overrides));
}

function libraryDocument(LibraryBook $book): ?SearchDocument
{
    return SearchDocument::query()
        ->where('searchable_type', 'library_book')
        ->where('searchable_id', $book->getKey())
        ->first();
}

/**
 * Five coordinated edits make a content type searchable; missing one makes it silently
 * absent rather than broken. Each is asserted here so none can be dropped alone.
 */
it('registers the model with the indexer, the type list and the tab list', function (): void {
    expect(app(SearchDocumentIndexer::class)->modelClasses())->toContain(LibraryBook::class)
        ->and(SearchService::TYPES)->toContain(SearchDocumentIndexer::CATEGORY_LIBRARY);

    $this->get('/uz/search')->assertOk()->assertSee(__('search.types.library'));
});

it('writes a public document when a book is published', function (): void {
    $book = indexedBook(['title' => 'Qidiriladigan kitob']);
    app(SearchDocumentIndexer::class)->indexModel($book);

    $document = libraryDocument($book);

    expect($document)->not->toBeNull()
        ->and($document->category)->toBe(SearchDocumentIndexer::CATEGORY_LIBRARY)
        ->and($document->visibility)->toBe(SearchDocument::VISIBILITY_PUBLIC)
        ->and($document->title)->toBe('Qidiriladigan kitob')
        ->and($document->url)->toContain('/library/'.$book->active_slug)
        ->and($document->owner_id)->toBeNull();
});

/**
 * A book is reachable from every interface language, the way the catalogue lists it.
 */
it('files the document for every interface language and keeps its own page', function (): void {
    $book = indexedBook(['language' => 'ru', 'title' => 'Russkaya kniga']);
    app(SearchDocumentIndexer::class)->indexModel($book);

    expect(libraryDocument($book)->locale)->toBeNull()
        ->and(libraryDocument($book)->url)->toContain('/ru/library/');
});

it('finds a Russian book from the Uzbek interface', function (): void {
    $book = indexedBook(['language' => 'ru', 'title' => 'Fizika 10-klass']);
    app(SearchDocumentIndexer::class)->indexModel($book);

    $results = app(SearchService::class)->search(null, 'Fizika', 'all', 'uz');

    expect(collect($results['results'])->pluck('title')->all())->toContain('Fizika 10-klass');
});

it('removes the document when the book stops being publishable', function (string $column, mixed $value): void {
    $book = indexedBook();
    app(SearchDocumentIndexer::class)->indexModel($book);
    expect(libraryDocument($book))->not->toBeNull();

    $book->forceFill([$column => $value])->save();
    app(SearchDocumentIndexer::class)->indexModel($book->fresh());

    expect(libraryDocument($book))->toBeNull();
})->with([
    'unpublished' => ['is_active', false],
    'file removed' => ['pdf_media_id', null],
    'slug released' => ['active_slug', null],
    // The document's URL is resolved by `scopePublished()`, which requires a page count.
    // A predicate that is wider here indexes a book whose own page answers 404 — the case
    // a large PDF is in for as long as the CDN takes to report `pages`.
    'page count unknown' => ['pages_count', null],
]);

/**
 * One predicate, not a second copy of its conditions: whatever the indexer accepts, the
 * scope that resolves the document's URL must accept too.
 */
it('indexes exactly what the published scope will resolve', function (string $column, mixed $value): void {
    $book = indexedBook();
    $book->forceFill([$column => $value])->save();

    app(SearchDocumentIndexer::class)->indexModel($book->fresh());

    $listable = LibraryBook::query()->published()->whereKey($book->getKey())->exists();

    expect(libraryDocument($book) !== null)->toBe($listable && $book->active_slug !== null);
})->with([
    'listable' => ['sort_order', 1],
    'unpublished' => ['is_active', false],
    'file removed' => ['pdf_media_id', null],
    'page count unknown' => ['pages_count', null],
]);

it('removes the document when the book is soft deleted', function (): void {
    $book = indexedBook();
    app(SearchDocumentIndexer::class)->indexModel($book);

    $book->delete();
    app(SearchDocumentIndexer::class)->indexModel($book->fresh());

    expect(libraryDocument($book))->toBeNull();
});

it('never puts the provenance columns into the index', function (): void {
    $book = indexedBook([
        'source_url' => 'https://example.test/secret.pdf',
        'rights_note' => 'Internal permission note',
    ]);
    app(SearchDocumentIndexer::class)->indexModel($book);

    $document = libraryDocument($book);

    expect($document->toJson())->not->toContain('example.test')
        ->and($document->toJson())->not->toContain('Internal permission note');
});

/**
 * The launch plan enters books with `LIBRARY_ENABLED` off, so this runs on the main path,
 * not on an edge case: the routes 404 while the flag is off, and a search hit that leads
 * to a 404 is the whole defect. The gate is on the read, so the same test also covers the
 * rollback direction — a flag turned back off stops serving documents already written.
 */
it('keeps library documents out of search while the flag is off', function (): void {
    $book = indexedBook(['title' => 'Zoologiya darsligi']);
    app(SearchDocumentIndexer::class)->indexModel($book);

    expect(libraryDocument($book))->not->toBeNull();

    $enabled = app(SearchService::class)->search(null, 'Zoologiya', 'all', 'uz');
    expect($enabled['count'])->toBe(1);

    config()->set('edugames.library.enabled', false);

    $off = app(SearchService::class)->search(null, 'Zoologiya', 'all', 'uz');
    $offTyped = app(SearchService::class)->search(null, 'Zoologiya', 'library', 'uz');

    expect($off['count'])->toBe(0)
        ->and($offTyped['count'])->toBe(0)
        ->and(SearchService::types())->not->toContain('library')
        // The document stays: filtering the indexer instead would leave every book
        // already entered invisible on the day the flag is turned on.
        ->and(libraryDocument($book))->not->toBeNull();
});
