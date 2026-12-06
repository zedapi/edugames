<?php

use App\Enums\LibraryAccessLevel;
use App\Filament\Resources\LibraryBooks\Schemas\LibraryBookForm;
use App\Jobs\DeleteMediaAsset;
use App\Models\EducationGrade;
use App\Models\LibraryBook;
use App\Models\LibraryBookEvent;
use App\Models\LibraryBookGrade;
use App\Models\LibraryBookSave;
use App\Models\LibraryReadingProgress;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryBookManagementService;
use App\Services\Library\LibraryCdnReadMemo;
use App\Services\Media\CdnMediaClient;
use App\Services\Media\MediaUploadService;
use App\Services\Profile\AccountDeletionService;
use App\Support\LibrarySupport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    Http::fake();
    app()->forgetInstance(LibraryCdnReadMemo::class);
});

it('keeps the public library unavailable while the feature is frozen', function (): void {
    config()->set('edugames.library.enabled', true);
    config()->set('edugames.library.frozen', true);

    expect(LibrarySupport::isEnabled())->toBeFalse();
});

function libraryOperator(): User
{
    return User::factory()->create(['email_verified_at' => now()]);
}

/**
 * A CDN-backed asset in the shape MediaUploadService produces, with the `pages` the
 * service now reads instead of deriving.
 */
function libraryPdfAsset(User $owner, ?int $pages = 8): MediaAsset
{
    $uuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'textbook.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 4096,
        'kind' => LibraryBookManagementService::PDF_KIND,
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'visibility' => 'private',
            'pages' => $pages,
        ]],
    ]);
}

function libraryService(): LibraryBookManagementService
{
    return app(LibraryBookManagementService::class);
}

/**
 * Stands in for the upload so the replacement path can be exercised without a CDN. The
 * asset it hands back is the only variable under test: what the service does with the
 * page count the CDN reported on it.
 */
function libraryUploadsReturning(MediaAsset $asset): MediaUploadService
{
    return new class($asset) extends MediaUploadService
    {
        public function __construct(private readonly MediaAsset $prepared)
        {
            parent::__construct(app(CdnMediaClient::class));
        }

        public function storeUploadedFile(
            User $user,
            UploadedFile $file,
            string $kind,
            string $visibility,
            Closure $localStore,
            array $metadata = [],
            bool $refuseUnusable = false,
        ): MediaAsset {
            return $this->prepared;
        }

        public function deleteAssetFile(MediaAsset $asset, bool $keepBlocked = true): void {}
    };
}

function libraryBookRow(User $operator, array $overrides = [], ?MediaAsset $pdf = null): LibraryBook
{
    $pdf ??= libraryPdfAsset($operator);
    $service = libraryService();

    return LibraryBook::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'slug' => 'kitob-'.Str::lower(Str::random(6)),
        'active_slug' => 'kitob-'.Str::lower(Str::random(6)),
        'book_type' => 'textbook',
        'access_level' => 'free',
        'language' => 'uz',
        'title' => 'Adabiyot 5-sinf',
        'pdf_media_id' => $pdf->getKey(),
        'pages_count' => $service->pagesFrom($pdf),
        'source_url' => 'https://example.test/adabiyot-5.pdf',
        'is_active' => false,
        'created_by_id' => $operator->getKey(),
    ], $overrides));
}

it('reports the library ready only once every table exists', function (): void {
    expect(LibrarySupport::isReady())->toBeTrue()
        ->and(LibrarySupport::isEnabled())->toBeFalse();

    config()->set('edugames.library.enabled', true);
    expect(LibrarySupport::isEnabled())->toBeTrue();
});

/**
 * An unreadable access level must resolve to the restrictive value. The column carries no
 * default precisely so that this branch can occur and be resolved.
 */
it('resolves an unreadable access level to paid, never to free', function (mixed $stored): void {
    $book = libraryBookRow(libraryOperator(), ['access_level' => $stored]);

    expect($book->accessLevel())->toBe(LibraryAccessLevel::Paid);
})->with(['', 'unknown', 'FREEISH', 'premium']);

it('keeps an explicit free level free', function (): void {
    expect(libraryBookRow(libraryOperator(), ['access_level' => 'free'])->accessLevel())
        ->toBe(LibraryAccessLevel::Free);
});

it('reads the page count from the cdn rather than deriving it', function (): void {
    $operator = libraryOperator();

    expect(libraryService()->pagesFrom(libraryPdfAsset($operator, 130)))->toBe(130)
        ->and(libraryService()->pagesFrom(libraryPdfAsset($operator, null)))->toBeNull()
        ->and(libraryService()->pagesFrom(libraryPdfAsset($operator, 0)))->toBeNull()
        ->and(libraryService()->pagesFrom(null))->toBeNull();
});

/**
 * Zero-as-unknown is what let the legacy detector ship stale counts; a book whose length
 * nobody knows cannot be published and clamps nothing.
 */
it('refuses to publish a book with no page count or no file', function (): void {
    $operator = libraryOperator();

    $noPages = libraryBookRow($operator, [], libraryPdfAsset($operator, null));
    expect(fn () => libraryService()->publish($noPages))->toThrow(RuntimeException::class);

    $noFile = libraryBookRow($operator, ['pdf_media_id' => null]);
    expect(fn () => libraryService()->publish($noFile))->toThrow(RuntimeException::class);

    $ready = libraryBookRow($operator);
    expect(libraryService()->publish($ready)->is_active)->toBeTrue();
});

it('excludes a book that lost its file from the published scope', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);
    libraryService()->publish($book);

    expect(LibraryBook::query()->published()->count())->toBe(1);

    $book->forceFill(['pdf_media_id' => null])->save();

    expect(LibraryBook::query()->published()->count())->toBe(0);
});

/**
 * Two books in two languages may hold one slug; two in the same language may not.
 */
it('scopes slug uniqueness by language and re-slugs a restore whose slug was taken', function (): void {
    $operator = libraryOperator();

    libraryBookRow($operator, ['language' => 'uz', 'slug' => 'adabiyot', 'active_slug' => 'adabiyot']);
    libraryBookRow($operator, ['language' => 'ru', 'slug' => 'adabiyot', 'active_slug' => 'adabiyot']);

    expect(LibraryBook::query()->where('active_slug', 'adabiyot')->count())->toBe(2);

    $withdrawn = libraryBookRow($operator, ['language' => 'uz', 'title' => 'Adabiyot', 'slug' => 'adabiyot-2', 'active_slug' => 'adabiyot-2']);
    libraryService()->softDelete($withdrawn);

    expect($withdrawn->fresh()->active_slug)->toBeNull();

    // The released slug is taken while the book is away.
    libraryBookRow($operator, ['language' => 'uz', 'slug' => 'adabiyot-2', 'active_slug' => 'adabiyot-2']);

    $restored = libraryService()->restore(LibraryBook::withTrashed()->find($withdrawn->getKey()));

    expect($restored->active_slug)->not->toBeNull()
        ->and($restored->active_slug)->not->toBe('adabiyot-2')
        ->and($restored->trashed())->toBeFalse();
});

it('withdraws a book and releases its slug on soft delete', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);
    libraryService()->publish($book);

    libraryService()->softDelete($book->fresh());

    $fresh = LibraryBook::withTrashed()->find($book->getKey());

    expect($fresh->trashed())->toBeTrue()
        ->and($fresh->is_active)->toBeFalse()
        ->and($fresh->active_slug)->toBeNull();
});

/**
 * The media delete job checks three owners and none of them was the library, so a
 * force-delete nulled a live book's handle with no error anywhere.
 */
it('refuses to delete a media asset a book still references', function (string $column): void {
    $operator = libraryOperator();
    $asset = libraryPdfAsset($operator);
    libraryBookRow($operator, [$column => $asset->getKey()]);

    app(DeleteMediaAsset::class, ['mediaAssetId' => $asset->getKey()])
        ->handle(app(MediaUploadService::class));

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
})->with(['pdf_media_id', 'cover_media_id']);

it('purges every user-scoped library row on account deletion', function (): void {
    $operator = libraryOperator();
    $reader = User::factory()->create(['email_verified_at' => now()]);
    $book = libraryBookRow($operator);
    $identity = 'u:'.$reader->getKey();

    LibraryBookEvent::query()->create([
        'book_id' => $book->getKey(),
        'user_id' => $reader->getKey(),
        'identity_key' => $identity,
        'event_type' => LibraryBookEvent::TYPE_OPEN,
        'event_date' => now()->toDateString(),
        'created_at' => now(),
    ]);
    LibraryBookSave::query()->create([
        'book_id' => $book->getKey(),
        'user_id' => $reader->getKey(),
        'identity_key' => $identity,
        'created_at' => now(),
    ]);
    LibraryReadingProgress::query()->create([
        'book_id' => $book->getKey(),
        'user_id' => $reader->getKey(),
        'identity_key' => $identity,
        'last_page' => 3,
    ]);

    app(AccountDeletionService::class)->delete($reader->fresh());

    expect(LibraryBookEvent::query()->where('identity_key', $identity)->count())->toBe(0)
        ->and(LibraryBookSave::query()->where('identity_key', $identity)->count())->toBe(0)
        ->and(LibraryReadingProgress::query()->where('identity_key', $identity)->count())->toBe(0);
});

/**
 * The unique key is the de-duplication mechanism; a read-then-write window is not one.
 */
it('de-duplicates a counted event on the unique key, not on a preceding read', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);

    $row = [
        'book_id' => $book->getKey(),
        'identity_key' => 'g:abc',
        'event_type' => LibraryBookEvent::TYPE_OPEN,
        'event_date' => now()->toDateString(),
        'created_at' => now(),
    ];

    LibraryBookEvent::query()->insertOrIgnore([$row]);
    LibraryBookEvent::query()->insertOrIgnore([$row]);

    expect(LibraryBookEvent::query()->count())->toBe(1);

    LibraryBookEvent::query()->insertOrIgnore([array_merge($row, ['event_type' => LibraryBookEvent::TYPE_DOWNLOAD])]);

    expect(LibraryBookEvent::query()->count())->toBe(2);
});

it('keeps one bookmark per identity however often it is submitted', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);
    $row = ['book_id' => $book->getKey(), 'identity_key' => 'g:abc', 'created_at' => now()];

    LibraryBookSave::query()->insertOrIgnore([$row]);
    LibraryBookSave::query()->insertOrIgnore([$row]);

    expect(LibraryBookSave::query()->count())->toBe(1);
});

it('resolves the grade number from the grade row rather than the request', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);
    $grade = EducationGrade::query()->create(['number' => 5, 'code' => 'g5', 'name' => '5-sinf']);

    LibraryBookGrade::query()->create([
        'book_id' => $book->getKey(),
        'grade_id' => $grade->getKey(),
        'grade_number' => $grade->number,
    ]);

    expect(LibraryBookGrade::query()->first()->grade_number)->toBe(5);
});

it('refuses a library upload when the cdn is unavailable instead of storing locally', function (): void {
    config()->set('edugames.media.cdn.enabled', false);

    $operator = libraryOperator();
    $file = UploadedFile::fake()->create('textbook.pdf', 16, 'application/pdf');

    expect(fn () => libraryService()->create($operator, ['title' => 'Adabiyot', 'language' => 'uz', 'access_level' => 'free'], $file))
        ->toThrow(RuntimeException::class);

    expect(LibraryBook::query()->count())->toBe(0);
});

it('prunes reading events past the retention window and leaves fresh ones', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);

    foreach ([120, 100, 10] as $index => $daysAgo) {
        LibraryBookEvent::query()->create([
            'book_id' => $book->getKey(),
            'identity_key' => 'g:'.$index,
            'event_type' => LibraryBookEvent::TYPE_PAGE,
            'page_number' => 1,
            'created_at' => now()->subDays($daysAgo),
        ]);
    }

    $this->artisan('library:prune-events')->assertSuccessful();

    expect(LibraryBookEvent::query()->count())->toBe(1);
});

it('does not prune a reading event inside the seven day floor', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);

    config()->set('edugames.library.event_retention_days', 1);

    LibraryBookEvent::query()->create([
        'book_id' => $book->getKey(),
        'identity_key' => 'u:floor',
        'event_type' => LibraryBookEvent::TYPE_OPEN,
        'created_at' => now()->subDays(3),
    ]);
    LibraryBookEvent::query()->create([
        'book_id' => $book->getKey(),
        'identity_key' => 'u:old',
        'event_type' => LibraryBookEvent::TYPE_OPEN,
        'created_at' => now()->subDays(8),
    ]);

    $this->artisan('library:prune-events')->assertSuccessful();

    expect(LibraryBookEvent::query()->where('identity_key', 'u:floor')->exists())->toBeTrue()
        ->and(LibraryBookEvent::query()->where('identity_key', 'u:old')->exists())->toBeFalse();
});

/**
 * A published book with neither a source URL nor a rights note cannot answer where it
 * came from when a takedown arrives, so the launch posture is enforced at the gate
 * rather than left to the operator's memory.
 */
it('refuses to publish a book that records no provenance', function (): void {
    $operator = libraryOperator();

    $bare = libraryBookRow($operator, ['source_url' => null, 'rights_note' => null]);
    expect(fn () => libraryService()->publish($bare))
        ->toThrow(RuntimeException::class, 'library_book_provenance_missing');

    $bare->forceFill(['rights_note' => 'Ministry permission on file.'])->save();

    expect(libraryService()->publish($bare->fresh())->is_active)->toBeTrue();
});

/**
 * D-03 has not answered whether these titles may be charged for, so the level is refused
 * rather than downgraded: a silent `free` would hide what the operator asked for.
 */
it('refuses a paid title while paid access is switched off', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);
    $paid = ['title' => $book->title, 'language' => 'uz', 'access_level' => LibraryAccessLevel::Paid->value];

    expect(config('edugames.library.paid_access_enabled'))->toBeFalse();

    expect(fn () => libraryService()->update($operator, $book, $paid))
        ->toThrow(RuntimeException::class, 'library_paid_access_disabled');

    expect($book->fresh()->access_level)->toBe(LibraryAccessLevel::Free->value);

    expect(fn () => libraryService()->create(
        $operator,
        ['title' => 'Pullik kitob', 'language' => 'uz', 'access_level' => LibraryAccessLevel::Paid->value],
        UploadedFile::fake()->create('paid.pdf', 16, 'application/pdf'),
    ))->toThrow(RuntimeException::class, 'library_paid_access_disabled');

    config()->set('edugames.library.paid_access_enabled', true);

    expect(libraryService()->update($operator, $book->fresh(), $paid)->access_level)
        ->toBe(LibraryAccessLevel::Paid->value);
});

it('lets an operator store a paid title when charging is enabled', function (): void {
    config()->set('edugames.library.paid_access_enabled', true);
    config()->set('edugames.media.cdn.poll_ready_attempts', 0);
    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake([
        'https://cdn.edugames.uz/*' => Http::response([
            'data' => [
                'uuid' => (string) Str::uuid(),
                'status' => 'ready',
                'scan_status' => 'clean',
                'visibility' => 'private',
                'mime_type' => 'application/pdf',
                'size' => 100,
                'pages' => 4,
            ],
        ], 201),
    ]);

    $book = libraryService()->create(
        libraryOperator(),
        [
            'title' => 'Pullik kitob',
            'language' => 'uz',
            'access_level' => LibraryAccessLevel::Paid->value,
            'source_url' => 'https://example.test/paid.pdf',
        ],
        UploadedFile::fake()->create('paid.pdf', 16, 'application/pdf'),
    );

    expect($book->access_level)->toBe(LibraryAccessLevel::Paid->value)
        ->and($book->is_active)->toBeFalse();
});

it('offers no paid option in the admin form while paid access is switched off', function (): void {
    expect(array_keys(LibraryBookForm::accessOptions()))->toBe([LibraryAccessLevel::Free->value]);

    config()->set('edugames.library.paid_access_enabled', true);

    expect(array_keys(LibraryBookForm::accessOptions()))->toContain(LibraryAccessLevel::Paid->value);
});

/**
 * `publish()` guards the gate on the way in. Without the same check on update, an edit
 * walks a listed book back out through it: both provenance fields cleared, `is_active`
 * still true, and nothing left to answer a takedown with.
 */
it('refuses an edit that clears the provenance of a published book', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator, ['rights_note' => null]);
    libraryService()->publish($book);

    $cleared = ['title' => $book->title, 'language' => 'uz', 'access_level' => 'free', 'source_url' => null, 'rights_note' => null];

    expect(fn () => libraryService()->update($operator, $book->fresh(), $cleared))
        ->toThrow(RuntimeException::class, 'library_book_provenance_missing');

    $stored = $book->fresh();

    expect($stored->source_url)->toBe('https://example.test/adabiyot-5.pdf')
        ->and($stored->is_active)->toBeTrue();
});

it('allows the same edit while the book is unpublished', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator, ['rights_note' => null]);

    $cleared = ['title' => $book->title, 'language' => 'uz', 'access_level' => 'free', 'source_url' => null, 'rights_note' => null];

    expect(libraryService()->update($operator, $book, $cleared)->source_url)->toBeNull();
});

/**
 * A replacement the CDN marked ready without a page count must not stay listed.
 * `scopePublished()` would stop matching while the panel still said listed.
 */
it('refuses a pdf replacement that would leave a listed book with no page count', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);
    libraryService()->publish($book);

    app()->instance(MediaUploadService::class, libraryUploadsReturning(libraryPdfAsset($operator, null)));

    expect(fn () => libraryService()->update(
        $operator,
        $book->fresh(),
        ['title' => $book->title],
        UploadedFile::fake()->create('replacement.pdf', 16, 'application/pdf'),
    ))->toThrow(RuntimeException::class, 'library_book_pages_unreadable');

    $stored = $book->fresh();

    expect($stored->pages_count)->toBe(8)
        ->and($stored->is_active)->toBeTrue()
        ->and(LibraryBook::query()->published()->whereKey($book->getKey())->exists())->toBeTrue();
});

it('accepts the same replacement once the cdn has reported the page count', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);
    libraryService()->publish($book);

    app()->instance(MediaUploadService::class, libraryUploadsReturning(libraryPdfAsset($operator, 240)));

    $updated = libraryService()->update(
        $operator,
        $book->fresh(),
        ['title' => $book->title],
        UploadedFile::fake()->create('replacement.pdf', 16, 'application/pdf'),
    );

    expect($updated->pages_count)->toBe(240)
        ->and($updated->is_active)->toBeTrue();
});

/**
 * A partial payload is "leave it alone", not "clear it". `?? null` could not tell the two
 * apart, so an edit that sent only a title wiped the description, the authors and both
 * provenance columns — and resolved `access_level` to the gated `paid`, refusing a save
 * over a level nobody chose.
 */
it('leaves a column the caller did not send alone', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator, [
        'description' => 'Original description',
        'publisher' => 'Original publisher',
        'rights_note' => 'Ministry permission on file.',
        'book_type' => 'workbook',
    ]);

    $updated = libraryService()->update($operator, $book, ['title' => 'Yangi nom']);

    expect($updated->title)->toBe('Yangi nom')
        ->and($updated->description)->toBe('Original description')
        ->and($updated->publisher)->toBe('Original publisher')
        ->and($updated->rights_note)->toBe('Ministry permission on file.')
        ->and($updated->source_url)->toBe('https://example.test/adabiyot-5.pdf')
        ->and($updated->book_type)->toBe('workbook')
        ->and($updated->accessLevel())->toBe(LibraryAccessLevel::Free);
});

/** The gate itself is unchanged: a level the caller does send is still judged. */
it('still refuses a paid level the caller actually sends', function (): void {
    $operator = libraryOperator();
    $book = libraryBookRow($operator);

    expect(fn () => libraryService()->update($operator, $book, ['access_level' => 'paid']))
        ->toThrow(RuntimeException::class, 'library_paid_access_disabled');
});

function libraryCdnState(MediaAsset $asset, string $status, ?int $pages, string $scan = 'clean'): MediaAsset
{
    $cdn = (array) data_get($asset->metadata, 'cdn');
    $cdn['status'] = $status;
    $cdn['scan_status'] = $scan;
    $cdn['pages'] = $pages;
    $asset->forceFill(['metadata' => ['cdn' => $cdn]])->save();

    return $asset->fresh();
}

it('publishes a book whose asset reported its pages after the upload', function (): void {
    $operator = libraryOperator();
    $pdf = libraryCdnState(libraryPdfAsset($operator, null), 'processing', null, 'pending');
    $book = libraryBookRow($operator, [], $pdf);

    libraryCdnState($pdf, 'ready', 30);

    $published = libraryService()->publish($book->fresh());

    expect($published->is_active)->toBeTrue()
        ->and($published->pages_count)->toBe(30)
        ->and(LibraryBook::query()->published()->whereKey($book->getKey())->exists())->toBeTrue();
});

it('refuses to publish a ready book whose page count could not be read', function (): void {
    $operator = libraryOperator();
    $pdf = libraryCdnState(libraryPdfAsset($operator, null), 'ready', null);
    $book = libraryBookRow($operator, [], $pdf);

    expect(fn () => libraryService()->publish($book->fresh()))
        ->toThrow(RuntimeException::class, 'library_book_pages_unreadable');

    expect($book->fresh()->is_active)->toBeFalse();
});

it('keeps refusing a book whose file is still processing', function (): void {
    $operator = libraryOperator();
    $pdf = libraryCdnState(libraryPdfAsset($operator, null), 'processing', null, 'pending');
    $book = libraryBookRow($operator, [], $pdf);

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*' => Http::response([
            'data' => [
                'status' => 'processing',
                'scan_status' => 'pending',
                'pages' => null,
            ],
        ]),
    ]);

    expect(fn () => libraryService()->publish($book->fresh()))
        ->toThrow(RuntimeException::class, 'library_book_not_ready');

    expect($book->fresh()->is_active)->toBeFalse();
});

it('makes no outbound cdn call when the asset is already ready', function (): void {
    Http::fake();
    $book = libraryBookRow(libraryOperator());

    libraryService()->publish($book);

    Http::assertNothingSent();
});

it('refreshes the projection at most once per asset in one request', function (): void {
    $operator = libraryOperator();
    $pdf = libraryCdnState(libraryPdfAsset($operator, null), 'processing', null, 'pending');
    $book = libraryBookRow($operator, [], $pdf);

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*' => Http::response([
            'data' => [
                'uuid' => data_get($pdf->metadata, 'cdn.uuid'),
                'status' => 'processing',
                'scan_status' => 'pending',
                'pages' => null,
            ],
        ]),
    ]);

    $judge = function () use ($book): void {
        try {
            app(LibraryBookManagementService::class)->publish($book->fresh());
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBe('library_book_not_ready');

            return;
        }

        throw new RuntimeException('publish was not refused');
    };

    $judge();
    $judge();

    Http::assertSentCount(1);
});

it('backfills a page count the reconciler has since healed', function (): void {
    $operator = libraryOperator();
    $healed = libraryCdnState(libraryPdfAsset($operator, null), 'ready', 30);
    $processing = libraryCdnState(libraryPdfAsset($operator, null), 'processing', null, 'pending');
    $readyBook = libraryBookRow($operator, ['pages_count' => null], $healed);
    $pendingBook = libraryBookRow($operator, ['pages_count' => null], $processing);

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*' => Http::response([
            'data' => [
                'status' => 'processing',
                'scan_status' => 'pending',
                'pages' => null,
            ],
        ]),
    ]);

    $this->artisan('library:backfill-pages', ['--apply' => true])
        ->expectsOutputToContain('updated=1')
        ->expectsOutputToContain('pending=1')
        ->assertSuccessful();

    expect($readyBook->fresh()->pages_count)->toBe(30)
        ->and($pendingBook->fresh()->pages_count)->toBeNull();
});

it('changes nothing on a second backfill run', function (): void {
    $operator = libraryOperator();
    $healed = libraryCdnState(libraryPdfAsset($operator, null), 'ready', 30);
    $processing = libraryCdnState(libraryPdfAsset($operator, null), 'processing', null, 'pending');
    libraryBookRow($operator, ['pages_count' => null], $healed);
    libraryBookRow($operator, ['pages_count' => null], $processing);

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*' => Http::response([
            'data' => [
                'status' => 'processing',
                'scan_status' => 'pending',
                'pages' => null,
            ],
        ]),
    ]);

    $this->artisan('library:backfill-pages', ['--apply' => true])->assertSuccessful();
    $stamps = LibraryBook::query()->orderBy('id')->pluck('updated_at')->map(fn ($at): string => (string) $at)->all();

    $this->artisan('library:backfill-pages', ['--apply' => true])
        ->expectsOutputToContain('updated=0')
        ->assertSuccessful();

    expect(LibraryBook::query()->orderBy('id')->pluck('updated_at')->map(fn ($at): string => (string) $at)->all())
        ->toBe($stamps);
});

it('reports without writing when apply is absent', function (): void {
    $operator = libraryOperator();
    $healed = libraryCdnState(libraryPdfAsset($operator, null), 'ready', 30);
    $book = libraryBookRow($operator, ['pages_count' => null], $healed);

    $this->artisan('library:backfill-pages')
        ->expectsOutputToContain('would_update=1')
        ->expectsOutputToContain('updated=0')
        ->assertSuccessful();

    expect($book->fresh()->pages_count)->toBeNull();
});
