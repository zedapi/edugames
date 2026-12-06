<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\LibraryBook;
use App\Models\LibraryBookGrade;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryBookDirectoryImporter;
use App\Services\Library\LibraryBookManagementService;
use App\Support\CdnUploadPacer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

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

function bookDirRoot(): string
{
    $dir = sys_get_temp_dir().'/library-dirs-'.Str::lower(Str::random(8));
    mkdir($dir);

    return $dir;
}

function bookDir(string $root, string $id, array $json, bool $cover = true, string $pdfBody = "%PDF-1.4\ntrailer\n%%EOF\n"): string
{
    $folder = $root.'/'.$id;
    mkdir($folder);
    file_put_contents($folder.'/book.json', json_encode($json, JSON_UNESCAPED_UNICODE));
    file_put_contents($folder.'/'.$id.'.pdf', $pdfBody);

    if ($cover) {
        file_put_contents($folder.'/cover.jpg', 'cover-bytes');
        file_put_contents($folder.'/thumb.jpg', 'thumb-bytes');
        file_put_contents($folder.'/thumb_sm.webp', 'sm');
    }

    return $folder;
}

function bookJson(array $overrides = []): array
{
    return array_replace([
        'titleUz' => 'Tarbiya 10-sinf',
        'titleRu' => 'Воспитание',
        'descriptionUz' => 'O\'ninchi sinf darsligi.',
        'descriptionRu' => null,
        'bookType' => 'textbook',
        'subject' => ['code' => 'ENGLISH', 'nameUz' => 'Ingliz tili (English)'],
        'gradeNumber' => 10,
        'authors' => ['N. Ismatova'],
        'publisher' => null,
        'publishYear' => 2021,
        'isbn' => ' 978-9943-7519-8-9',
        'pdfUrl' => 'https://cdn.edubaza.uz/library/books/example.pdf',
        'accessLevel' => 'BEMINNAT',
        'viewsCount' => 303,
        'downloadsCount' => 9,
    ], $overrides);
}

function bookDirCatalogue(): array
{
    $subject = EducationSubject::query()->firstOrCreate(
        ['code' => 'ENGLISH'],
        ['name' => 'Ingliz tili (English)', 'slug' => 'english'],
    );
    $grade = EducationGrade::query()->firstOrCreate(
        ['number' => 10],
        ['code' => 'g10', 'name' => '10-sinf'],
    );

    return [$subject, $grade];
}

function fakeBookDirUpload(int $bytes): void
{
    Http::fake(function () use ($bytes) {
        return Http::response(['data' => [
            'uuid' => (string) Str::uuid(),
            'status' => 'ready',
            'scan_status' => 'clean',
            'visibility' => 'private',
            'mime_type' => 'application/pdf',
            'size' => $bytes,
            'pages' => 12,
        ]], 201);
    });
}

it('lists a cleaned book and does not write it on a dry run', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    bookDir($root, 'book-a', bookJson());
    $owner = User::factory()->create();
    Http::fake();

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
    ])->assertSuccessful()->expectsOutputToContain('dir book-a valid');

    expect(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('uploads the pdf and the cover and stores the cleaned row', function (): void {
    [, $grade] = bookDirCatalogue();
    $root = bookDirRoot();
    $pdf = "%PDF-1.4\ntrailer\n%%EOF\n";
    bookDir($root, 'book-a', bookJson(), true, $pdf);
    $owner = User::factory()->create();
    fakeBookDirUpload(strlen($pdf));

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('dir book-a created')
        ->expectsOutputToContain('pages_pending=0');

    $book = LibraryBook::query()->firstOrFail();

    expect($book->title)->toBe('Tarbiya 10-sinf')
        ->and($book->language)->toBe('uz')
        ->and($book->access_level)->toBe('paid')
        ->and($book->is_active)->toBeFalse()
        ->and($book->source_url)->toBe('https://cdn.edubaza.uz/library/books/example.pdf')
        ->and($book->rights_note)->toBeNull()
        ->and($book->description)->toBe('O\'ninchi sinf darsligi.')
        ->and($book->isbn)->toBe('978-9943-7519-8-9')
        ->and($book->import_reference)->toBe('book-a')
        ->and($book->authors)->toBe(['N. Ismatova']);

    expect(LibraryBookGrade::query()->where('book_id', $book->getKey())->where('grade_id', $grade->getKey())->exists())->toBeTrue();

    $pdfAsset = MediaAsset::query()->findOrFail($book->pdf_media_id);
    $coverAsset = MediaAsset::query()->findOrFail($book->cover_media_id);

    expect($pdfAsset->kind)->toBe('library-pdf')
        ->and($coverAsset->kind)->toBe('library-cover')
        ->and(data_get($pdfAsset->metadata, 'cdn.visibility'))->toBe('private')
        ->and(data_get($coverAsset->metadata, 'cdn.visibility'))->toBe('private');

    expect(collect(Http::recorded())->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/media/upload')))->toHaveCount(2);
});

it('updates a second run without uploading again', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    $pdf = "%PDF-1.4\ntrailer\n%%EOF\n";
    bookDir($root, 'book-a', bookJson(), false, $pdf);
    $owner = User::factory()->create();
    fakeBookDirUpload(strlen($pdf));

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('dir book-a cover_missing');

    $sent = count(Http::recorded());
    expect($sent)->toBe(1);
    $json = bookJson(['titleUz' => 'Tarbiya yangilandi']);
    file_put_contents($root.'/book-a/book.json', json_encode($json));

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('dir book-a updated');

    expect(LibraryBook::query()->firstOrFail()->title)->toBe('Tarbiya yangilandi')
        ->and(count(Http::recorded()))->toBe($sent);
});

it('reports a changed pdf and does not upload it again', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    $pdf = "%PDF-1.4\ntrailer\n%%EOF\n";
    bookDir($root, 'book-a', bookJson(), false, $pdf);
    $owner = User::factory()->create();
    fakeBookDirUpload(strlen($pdf));

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful();

    $sent = count(Http::recorded());
    expect($sent)->toBe(1);
    file_put_contents($root.'/book-a/book-a.pdf', $pdf.' ', FILE_APPEND);

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('dir book-a file_changed');

    expect(count(Http::recorded()))->toBe($sent);
});

it('stops when saving an existing book fails', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    $pdf = "%PDF-1.4\ntrailer\n%%EOF\n";
    bookDir($root, 'book-a', bookJson(), false, $pdf);
    $owner = User::factory()->create();
    fakeBookDirUpload(strlen($pdf));

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful();

    file_put_contents($root.'/book-a/book.json', json_encode(bookJson(['titleUz' => 'Tarbiya yangilandi'])));
    bookDir($root, 'book-b', bookJson(), false, $pdf);
    $armed = true;
    LibraryBook::updating(function () use (&$armed): void {
        if ($armed) {
            throw new RuntimeException('forced_write_failure');
        }
    });

    try {
        $this->artisan('library:import-book-dirs', [
            '--dir' => $root,
            '--owner' => $owner->getKey(),
            '--apply' => true,
        ])->assertFailed()->expectsOutputToContain('dir book-a refused RuntimeException');

        expect(LibraryBook::query()->where('import_reference', 'book-b')->exists())->toBeFalse();
    } finally {
        $armed = false;
    }
});

it('stops on an unknown book type unless asked to continue', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    bookDir($root, 'a-bad', bookJson(['bookType' => 'poster']));
    bookDir($root, 'b-good', bookJson());
    $owner = User::factory()->create();
    fakeBookDirUpload(100);

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('dir a-bad refused book_type poster');

    expect(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('stores an anthology as a workbook and cleans a labelled isbn', function (): void {
    bookDirCatalogue();
    $math = EducationSubject::query()->where('name', 'Matematika')->first()
        ?? EducationSubject::query()->create([
            'code' => 'matematika-test',
            'name' => 'Matematika',
            'slug' => 'matematika-test',
        ]);
    $root = bookDirRoot();
    bookDir($root, 'book-a', bookJson([
        'bookType' => 'anthology',
        'isbn' => 'ISBN 9 7 8 -9 9 4 3 -7 4 7 2 -5 -8',
        'titleUz' => 'Matematika 6-sinf mashq daftari 1-qism',
        'subject' => ['code' => 'OTHER', 'nameUz' => 'Boshqa'],
    ]), false);
    $owner = User::factory()->create();
    fakeBookDirUpload(100);

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('dir book-a created');

    $book = LibraryBook::query()->firstOrFail();

    expect($book->book_type)->toBe('workbook')
        ->and($book->isbn)->toBe('978-9943-7472-5-8')
        ->and($book->subject_id)->toBe($math->getKey());
});

it('refuses to run while paid access is switched off', function (): void {
    config()->set('edugames.library.paid_access_enabled', false);
    bookDirCatalogue();
    $root = bookDirRoot();
    bookDir($root, 'book-a', bookJson());
    $owner = User::factory()->create();
    Http::fake();

    $code = Artisan::call('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ]);
    $output = Artisan::output();

    expect($code)->not->toBe(0)
        ->and($output)->toContain('paid_access_disabled')
        ->and($output)->not->toContain('dir book-a')
        ->and(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses a production run without an explicit flag', function (): void {
    $previous = app()['env'];
    app()['env'] = 'production';
    $root = bookDirRoot();
    $owner = User::factory()->create();

    try {
        $this->artisan('library:import-book-dirs', [
            '--dir' => $root,
            '--owner' => $owner->getKey(),
        ])->assertFailed()->expectsOutputToContain('production_refused');
    } finally {
        app()['env'] = $previous;
    }
});

it('paces each upload', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    bookDir($root, 'book-a', bookJson());
    bookDir($root, 'book-b', bookJson());
    $owner = User::factory()->create();
    fakeBookDirUpload(100);
    $waits = [];

    app(LibraryBookDirectoryImporter::class)
        ->usePacer(new CdnUploadPacer(1, function (float $seconds) use (&$waits): void {
            $waits[] = $seconds;
        }))
        ->import($owner, $root, true, true, null, 'paid');

    expect($waits)->toHaveCount(3)
        ->and(LibraryBook::query()->count())->toBe(2);
});

it('rejects an access level outside free or paid', function (): void {
    $root = bookDirRoot();
    $owner = User::factory()->create();

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--access' => 'beminat',
    ])->assertFailed()->expectsOutputToContain('access_invalid');
});

it('rejects a missing directory and a missing owner', function (): void {
    $owner = User::factory()->create();

    $this->artisan('library:import-book-dirs', [
        '--dir' => $owner->getKey().'-missing-library-dir',
        '--owner' => $owner->getKey(),
    ])->assertFailed()->expectsOutputToContain('directory_unreadable');

    $root = bookDirRoot();

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => 0,
    ])->assertFailed()->expectsOutputToContain('owner_missing');
});

it('checks the cdn only when the run writes', function (): void {
    config()->set('edugames.media.cdn.enabled', false);
    bookDirCatalogue();
    $root = bookDirRoot();
    bookDir($root, 'book-a', bookJson());
    $owner = User::factory()->create();

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
    ])->assertSuccessful()->expectsOutputToContain('dir book-a valid');

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('cdn_not_configured');

    expect(LibraryBook::query()->count())->toBe(0);
});

it('refuses a folder that is not one readable book', function (string $reason, callable $arrange): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    $arrange($root);
    $owner = User::factory()->create();
    fakeBookDirUpload(100);

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('dir book-a refused '.$reason);

    expect(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'json' => ['json', function (string $root): void {
        bookDir($root, 'book-a', bookJson());
        unlink($root.'/book-a/book.json');
    }],
    'title' => ['title', function (string $root): void {
        bookDir($root, 'book-a', bookJson(['titleUz' => '  ']));
    }],
    'subject' => ['subject NOPE', function (string $root): void {
        bookDir($root, 'book-a', bookJson(['subject' => ['code' => 'NOPE', 'nameUz' => 'Yo\'q']]));
    }],
    'grade' => ['grades 99', function (string $root): void {
        bookDir($root, 'book-a', bookJson(['gradeNumber' => 99]));
    }],
    'pdf header' => ['pdf', function (string $root): void {
        bookDir($root, 'book-a', bookJson(), false, "hello\n");
    }],
    'two pdfs' => ['pdf_many', function (string $root): void {
        bookDir($root, 'book-a', bookJson());
        file_put_contents($root.'/book-a/extra.pdf', "%PDF-1.4\n%%EOF\n");
    }],
]);

it('stores a book whose grade is absent', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    bookDir($root, 'book-a', bookJson(['gradeNumber' => null]), false);
    $owner = User::factory()->create();
    fakeBookDirUpload(100);

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('dir book-a created');

    expect(LibraryBookGrade::query()->count())->toBe(0);
});

it('continues after a refused folder when asked', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    bookDir($root, 'a-bad', bookJson(['bookType' => 'poster']));
    bookDir($root, 'b-good', bookJson());
    $owner = User::factory()->create();
    fakeBookDirUpload(100);

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
        '--continue-on-error' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('dir a-bad refused book_type poster')
        ->expectsOutputToContain('dir b-good created');

    expect(LibraryBook::query()->count())->toBe(1);
});

it('imports only the first folders when a limit is set', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    bookDir($root, 'book-a', bookJson(), false);
    bookDir($root, 'book-b', bookJson(), false);
    $owner = User::factory()->create();
    fakeBookDirUpload(100);

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
        '--limit' => 1,
    ])->assertSuccessful()->expectsOutputToContain('dir book-a created');

    expect(LibraryBook::query()->pluck('import_reference')->all())->toBe(['book-a']);
});

it('accepts a cover whose name is not lowercase', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    $folder = bookDir($root, 'book-a', bookJson(), false);
    file_put_contents($folder.'/Cover.JPG', 'cover-bytes');
    $owner = User::factory()->create();
    fakeBookDirUpload(100);

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('dir book-a created');

    expect(LibraryBook::query()->firstOrFail()->cover_media_id)->not->toBeNull();
});

it('allows a production dry run only with the explicit flag', function (): void {
    $previous = app()['env'];
    app()['env'] = 'production';
    $root = bookDirRoot();
    $owner = User::factory()->create();

    try {
        $this->artisan('library:import-book-dirs', [
            '--dir' => $root,
            '--owner' => $owner->getKey(),
            '--production' => true,
        ])->assertSuccessful()->doesntExpectOutputToContain('production_refused');
    } finally {
        app()['env'] = $previous;
    }
});

it('refuses an oversized pdf before any upload, on the same ceiling as the sheet importer', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    bookDir($root, 'book-a', bookJson(), true, "%PDF-1.4\n".str_repeat('a', 4096)."\n%%EOF\n");
    $owner = User::factory()->create();
    config()->set('edugames.library.pdf_max_kb', 1);
    Http::fake();

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('dir book-a refused file_size');

    expect(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('lets a pdf exactly on the ceiling through', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    $body = "%PDF-1.4\n".str_repeat('a', 2048)."\n%%EOF\n";
    bookDir($root, 'book-a', bookJson(), true, $body);
    $owner = User::factory()->create();
    config()->set('edugames.library.pdf_max_kb', (int) ceil(strlen($body) / 1024));
    fakeBookDirUpload(strlen($body));

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->doesntExpectOutputToContain('file_size');

    expect(LibraryBook::query()->count())->toBe(1);
});

it('stores the folder source url so the row can be published', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    $pdf = "%PDF-1.4\ntrailer\n%%EOF\n";
    bookDir($root, 'book-a', bookJson(), false, $pdf);
    $owner = User::factory()->create();
    fakeBookDirUpload(strlen($pdf));

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful();

    $book = LibraryBook::query()->firstOrFail();

    expect($book->source_url)->toBe('https://cdn.edubaza.uz/library/books/example.pdf')
        ->and($book->is_active)->toBeFalse();

    app(LibraryBookManagementService::class)->publish($book);

    expect($book->fresh()->is_active)->toBeTrue();
});

it('refuses to publish a folder whose book.json records no source url', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    $pdf = "%PDF-1.4\ntrailer\n%%EOF\n";
    bookDir($root, 'book-a', bookJson(['pdfUrl' => null]), false, $pdf);
    $owner = User::factory()->create();
    fakeBookDirUpload(strlen($pdf));

    $this->artisan('library:import-book-dirs', [
        '--dir' => $root,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful();

    $book = LibraryBook::query()->firstOrFail();

    expect($book->source_url)->toBeNull();
    expect(fn () => app(LibraryBookManagementService::class)->publish($book))
        ->toThrow(RuntimeException::class, 'library_book_provenance_missing');
});

it('never prints a provider failure body as the refusal reason', function (): void {
    bookDirCatalogue();
    $root = bookDirRoot();
    $pdf = "%PDF-1.4\ntrailer\n%%EOF\n";
    bookDir($root, 'book-a', bookJson(), false, $pdf);
    $owner = User::factory()->create();
    $markup = '<!DOCTYPE html><html><body>Cloudflare: request entity too large</body></html>';
    fakeBookDirUpload(strlen($pdf));
    $armed = true;

    LibraryBook::creating(function () use (&$armed, $markup): void {
        if ($armed) {
            throw new RuntimeException($markup);
        }
    });

    try {
        Artisan::call('library:import-book-dirs', [
            '--dir' => $root,
            '--owner' => $owner->getKey(),
            '--apply' => true,
        ]);
    } finally {
        $armed = false;
    }

    $output = Artisan::output();

    expect($output)->toContain('dir book-a refused RuntimeException')
        ->and($output)->not->toContain('Cloudflare')
        ->and($output)->not->toContain('<!DOCTYPE');
});
