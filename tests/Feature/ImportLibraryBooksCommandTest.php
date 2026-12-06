<?php

use App\Exceptions\LibraryRefused;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryBookImporter;
use App\Support\CdnUploadPacer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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

function importWorkspace(): string
{
    $dir = sys_get_temp_dir().'/library-import-'.Str::lower(Str::random(8));
    mkdir($dir);

    return $dir;
}

function importPdf(string $dir, string $name, int $bytes = 64): string
{
    $body = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n".str_repeat(' ', max(0, $bytes - 48));
    file_put_contents($dir.'/'.$name, $body);

    return $dir.'/'.$name;
}

function importSheet(string $dir, array $rows): string
{
    $header = 'file,title,language,book_type,subject,grades,authors,publisher,publish_year,isbn,access_level,source_url,rights_note,sort_order,cover';
    $lines = [$header];

    foreach ($rows as $row) {
        $lines[] = implode(',', $row);
    }

    $path = $dir.'/sheet.csv';
    file_put_contents($path, implode("\n", $lines)."\n");

    return $path;
}

function importCatalogue(): array
{
    $subject = EducationSubject::query()->firstOrCreate(
        ['slug' => 'adabiyot'],
        ['code' => 'adb', 'name' => 'Adabiyot'],
    );
    $grade = EducationGrade::query()->firstOrCreate(
        ['number' => 5],
        ['code' => 'g5', 'name' => '5-sinf'],
    );

    return [$subject, $grade];
}

function importRow(string $file, array $overrides = []): array
{
    $row = [
        'file' => $file,
        'title' => 'Alisher haqida',
        'language' => 'uz',
        'book_type' => 'textbook',
        'subject' => 'adabiyot',
        'grades' => '5',
        'authors' => 'Alisher',
        'publisher' => 'Nashr',
        'publish_year' => '2020',
        'isbn' => '123',
        'access_level' => 'free',
        'source_url' => 'https://example.test/a.pdf',
        'rights_note' => '',
        'sort_order' => '0',
        'cover' => '',
    ];

    return array_replace($row, $overrides);
}

function fakeLibraryUpload(?int $pages = 4, ?int $size = null): void
{
    Http::fake(function ($request) use ($pages, $size) {
        $url = $request->url();

        if (str_contains($url, '/media/upload')) {
            $data = [
                'uuid' => (string) Str::uuid(),
                'status' => 'ready',
                'scan_status' => 'clean',
                'visibility' => 'private',
                'mime_type' => 'application/pdf',
                'size' => $size ?? 100,
            ];

            if ($pages !== null) {
                $data['pages'] = $pages;
            }

            return Http::response(['data' => $data], 201);
        }

        if (str_contains($url, '/signed-url')) {
            return Http::response([
                'data' => ['url' => 'https://cdn.edugames.uz/s/'.Str::uuid().'?exp='.(time() + 600).'&sig=abc&c=300&sc=pages'],
            ]);
        }

        if (str_contains($url, '/p/1.webp')) {
            return Http::response('RIFFxxxxWEBP', 200, ['Content-Type' => 'image/webp']);
        }

        return Http::response(['detail' => 'unexpected'], 500);
    });
}

it('validates a sheet without writing anything', function (): void {
    [$subject] = importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    importPdf($dir, 'b.pdf');
    $sheet = importSheet($dir, [
        array_values(importRow('a.pdf')),
        array_values(importRow('b.pdf', ['title' => ''])),
    ]);
    $owner = User::factory()->create();
    Http::fake();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
    ])->assertSuccessful()
        ->expectsOutputToContain('row 2 valid')
        ->expectsOutputToContain('row 3 refused title');

    expect(LibraryBook::query()->count())->toBe(0)
        ->and(MediaAsset::query()->count())->toBe(0);

    Http::assertNothingSent();
    expect($subject->exists)->toBeTrue();
});

it('creates an unpublished book and updates it on the second run without a second upload', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    $pdf = importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf'))]);
    $owner = User::factory()->create();
    fakeLibraryUpload(4, filesize($pdf));

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('row 2 created');

    $book = LibraryBook::query()->first();
    $uploads = count(Http::recorded());

    expect($book->is_active)->toBeFalse()
        ->and($book->import_reference)->toBe('a.pdf')
        ->and($book->title)->toBe('Alisher haqida')
        ->and($book->authors)->toBe(['Alisher'])
        ->and($book->subject->slug)->toBe('adabiyot')
        ->and($book->grades()->count())->toBe(1)
        ->and($book->cover_media_id)->not->toBeNull()
        ->and($book->coverMedia->kind)->toBe('library-cover');

    $sheet = importSheet($dir, [array_values(importRow('a.pdf', ['title' => 'Yangilangan sarlavha']))]);

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('row 2 updated');

    expect(LibraryBook::query()->count())->toBe(1)
        ->and(LibraryBook::query()->first()->title)->toBe('Yangilangan sarlavha')
        ->and(count(Http::recorded()))->toBe($uploads);
});

it('refuses an oversized file before any upload', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf', 4000);
    $sheet = importSheet($dir, [array_values(importRow('a.pdf'))]);
    $owner = User::factory()->create();
    config()->set('edugames.library.pdf_max_kb', 1);
    Http::fake();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('row 2 refused file_size');

    expect(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses an empty access level instead of storing it as paid', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf', ['access_level' => '']))]);
    $owner = User::factory()->create();
    Http::fake();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('refused access_level');

    expect(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('aborts before an upload when a required column is missing', function (): void {
    $dir = importWorkspace();
    $path = $dir.'/sheet.csv';
    file_put_contents($path, "file,language\na.pdf,uz\n");
    $owner = User::factory()->create();
    Http::fake();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $path,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('missing_column title');

    Http::assertNothingSent();
});

it('refuses to run when the cdn is not configured', function (): void {
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf'))]);
    $owner = User::factory()->create();
    config()->set('edugames.media.cdn.enabled', false);
    Http::fake();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('cdn_not_configured');

    expect(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('reports a file whose size changed and does not upload it again', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    $pdf = importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf'))]);
    $owner = User::factory()->create();
    fakeLibraryUpload(4, filesize($pdf));

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful();

    $uploads = count(Http::recorded());
    file_put_contents($pdf, file_get_contents($pdf).' ', FILE_APPEND);

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()->expectsOutputToContain('file_changed');

    expect(LibraryBook::query()->count())->toBe(1)
        ->and(count(Http::recorded()))->toBe($uploads);
});

it('creates a book whose page count has not arrived', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf'))]);
    $owner = User::factory()->create();
    fakeLibraryUpload(null, 100);

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('row 2 created')
        ->expectsOutputToContain('pages_unreadable=1');

    expect(LibraryBook::query()->first()->pages_count)->toBeNull()
        ->and(LibraryBook::query()->first()->is_active)->toBeFalse();
});

it('renders page one into a separate private cover', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf', ['cover' => '']))]);
    $owner = User::factory()->create();
    fakeLibraryUpload(4, 100);

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertSuccessful();

    $book = LibraryBook::query()->first();

    expect($book->coverMedia)->not->toBeNull()
        ->and($book->coverMedia->kind)->toBe('library-cover')
        ->and($book->cover_media_id)->not->toBe($book->pdf_media_id);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/signed-url')
        && ($request->data()['scope'] ?? null) === 'pages');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/p/1.webp'));
});

it('paces three uploads down to two waits', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    importPdf($dir, 'b.pdf');
    importPdf($dir, 'c.pdf');
    $sheet = importSheet($dir, [
        array_values(importRow('a.pdf', ['title' => 'Birinchi'])),
        array_values(importRow('b.pdf', ['title' => 'Ikkinchi'])),
        array_values(importRow('c.pdf', ['title' => 'Uchinchi'])),
    ]);
    $owner = User::factory()->create();
    fakeLibraryUpload(4, 100);
    $waits = [];

    app(LibraryBookImporter::class)
        ->usePacer(new CdnUploadPacer(1, function (float $seconds) use (&$waits): void {
            $waits[] = $seconds;
        }))
        ->import($owner, $dir, $sheet, true, true, null);

    expect($waits)->toHaveCount(2)
        ->and(LibraryBook::query()->count())->toBe(3);
});

it('refuses an ambiguous subject name', function (): void {
    EducationSubject::query()->firstOrCreate(['slug' => 'adabiyot-1'], ['code' => 'a1', 'name' => 'Adabiyot']);
    EducationSubject::query()->firstOrCreate(['slug' => 'adabiyot-2'], ['code' => 'a2', 'name' => 'Adabiyot']);
    EducationGrade::query()->firstOrCreate(['number' => 5], ['code' => 'g5', 'name' => '5-sinf']);
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf', ['subject' => 'Adabiyot']))]);
    $owner = User::factory()->create();
    Http::fake();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('refused subject Adabiyot');

    expect(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses a row that records no provenance', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf', ['source_url' => '', 'rights_note' => '']))]);
    $owner = User::factory()->create();
    Http::fake();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('row 2 refused provenance');

    expect(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses a row whose cell cannot be stored', function (array $overrides, string $reason): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf', $overrides))]);
    $owner = User::factory()->create();
    Http::fake();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('row 2 refused '.$reason);

    expect(LibraryBook::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'empty title' => [['title' => ''], 'title'],
    'empty language' => [['language' => ''], 'language'],
    'unknown language' => [['language' => 'xx'], 'language'],
    'unknown type' => [['book_type' => 'nope'], 'book_type'],
    'unknown access level' => [['access_level' => 'nope'], 'access_level'],
    'unknown subject' => [['subject' => 'yoq'], 'subject yoq'],
    'unknown grade' => [['grades' => '99'], 'grades 99'],
]);

it('continues after a failed row when asked', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    importPdf($dir, 'b.pdf');
    importPdf($dir, 'c.pdf');
    $sheet = importSheet($dir, [
        array_values(importRow('a.pdf', ['title' => 'Birinchi'])),
        array_values(importRow('b.pdf', ['title' => ''])),
        array_values(importRow('c.pdf', ['title' => 'Uchinchi'])),
    ]);
    $owner = User::factory()->create();
    fakeLibraryUpload();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
        '--continue-on-error' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('row 2 created')
        ->expectsOutputToContain('row 3 refused title')
        ->expectsOutputToContain('row 4 created');

    expect(LibraryBook::query()->count())->toBe(2);
});

it('leaves no book and no orphan upload when a row fails mid-write', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf'))]);
    $owner = User::factory()->create();
    fakeLibraryUpload();
    $armed = true;

    LibraryBook::creating(function () use (&$armed): void {
        if ($armed) {
            throw new \RuntimeException('forced_write_failure');
        }
    });

    try {
        $this->artisan('library:import-books', [
            '--dir' => $dir,
            '--sheet' => $sheet,
            '--owner' => $owner->getKey(),
            '--apply' => true,
        ])->assertFailed()->expectsOutputToContain('row 2 refused RuntimeException');
    } finally {
        $armed = false;
    }

    expect(LibraryBook::withTrashed()->count())->toBe(0)
        ->and(MediaAsset::query()->count())->toBe(0);

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE');
});

it('never prints a provider failure body as the refusal reason', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf'))]);
    $owner = User::factory()->create();
    $markup = '<!DOCTYPE html><html><body>Cloudflare: request entity too large</body></html>';
    fakeLibraryUpload();
    $armed = true;

    LibraryBook::creating(function () use (&$armed, $markup): void {
        if ($armed) {
            throw new \RuntimeException($markup);
        }
    });

    try {
        Artisan::call('library:import-books', [
            '--dir' => $dir,
            '--sheet' => $sheet,
            '--owner' => $owner->getKey(),
            '--apply' => true,
        ]);
    } finally {
        $armed = false;
    }

    $output = Artisan::output();

    expect($output)->toContain('row 2 refused RuntimeException')
        ->and($output)->not->toContain('Cloudflare')
        ->and($output)->not->toContain('<!DOCTYPE');
});

it('prints the module\'s own refusal code when the application refused the row', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf'))]);
    $owner = User::factory()->create();
    fakeLibraryUpload();
    $armed = true;

    LibraryBook::creating(function () use (&$armed): void {
        if ($armed) {
            throw new LibraryRefused('library_book_provenance_missing');
        }
    });

    try {
        Artisan::call('library:import-books', [
            '--dir' => $dir,
            '--sheet' => $sheet,
            '--owner' => $owner->getKey(),
            '--apply' => true,
        ]);
    } finally {
        $armed = false;
    }

    expect(Artisan::output())->toContain('row 2 refused LibraryRefused: library_book_provenance_missing');
});

it('exits non-zero when it abandons the sheet mid-run', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    importPdf($dir, 'b.pdf');
    $sheet = importSheet($dir, [
        array_values(importRow('a.pdf', ['source_url' => '', 'rights_note' => ''])),
        array_values(importRow('b.pdf')),
    ]);
    $owner = User::factory()->create();
    Http::fake();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('row 2 refused provenance');

    expect(LibraryBook::query()->count())->toBe(0);
});

it('exits zero when told to continue after a refused row', function (): void {
    importCatalogue();
    $dir = importWorkspace();
    importPdf($dir, 'a.pdf');
    $sheet = importSheet($dir, [array_values(importRow('a.pdf', ['source_url' => '', 'rights_note' => '']))]);
    $owner = User::factory()->create();
    Http::fake();

    $this->artisan('library:import-books', [
        '--dir' => $dir,
        '--sheet' => $sheet,
        '--owner' => $owner->getKey(),
        '--apply' => true,
        '--continue-on-error' => true,
    ])->assertSuccessful()->expectsOutputToContain('row 2 refused provenance');
});

it('refuses a production run that was not asked for', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('library:import-books', [
        '--dir' => importWorkspace(),
        '--sheet' => 'nowhere.csv',
        '--apply' => true,
    ])->assertFailed()->expectsOutputToContain('production_refused');
});

it('runs on production when it is asked for', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('library:import-books', [
        '--dir' => importWorkspace(),
        '--sheet' => 'nowhere.csv',
        '--apply' => true,
        '--production' => true,
    ])->assertFailed()->doesntExpectOutputToContain('production_refused');
});
