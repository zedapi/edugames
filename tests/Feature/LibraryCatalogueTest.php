<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\LibraryBook;
use App\Models\LibraryBookGrade;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryAccessService;
use App\Services\Library\LibraryCatalogueService;
use App\Services\Library\LibraryCoverUrlService;
use App\Services\Search\SearchDocumentIndexer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.library.enabled', true);
    config()->set('search.blob_reads_enabled', true);
});

function catalogueBook(array $overrides = [], array $gradeNumbers = []): LibraryBook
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
        'metadata' => ['cdn' => ['uuid' => $uuid, 'status' => 'ready', 'scan_status' => 'clean', 'pages' => 40]],
    ]);

    $slug = $overrides['active_slug'] ?? 'kitob-'.Str::lower(Str::random(8));

    $book = LibraryBook::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'slug' => $slug,
        'active_slug' => $slug,
        'book_type' => 'textbook',
        'access_level' => 'free',
        'language' => 'uz',
        'title' => 'Adabiyot',
        'pdf_media_id' => $asset->getKey(),
        'pages_count' => 40,
        'is_active' => true,
        'created_by_id' => $owner->getKey(),
    ], $overrides));

    foreach ($gradeNumbers as $number) {
        $grade = EducationGrade::query()->firstOrCreate(
            ['number' => $number],
            ['code' => 'g'.$number, 'name' => $number.'-sinf'],
        );

        LibraryBookGrade::query()->create([
            'book_id' => $book->getKey(),
            'grade_id' => $grade->getKey(),
            'grade_number' => $number,
        ]);
    }

    $book = $book->fresh(['subject']);
    app(SearchDocumentIndexer::class)->indexModel($book);

    return $book->fresh();
}

it('answers 404 for the catalogue while the flag is off', function (): void {
    config()->set('edugames.library.enabled', false);
    catalogueBook();

    $this->get('/uz/library')->assertNotFound();
});

it('lists a published book and hides an unpublished one', function (): void {
    catalogueBook(['title' => 'Chop etilgan kitob']);
    catalogueBook(['title' => 'Yashirin kitob', 'is_active' => false]);

    $this->get('/uz/library')
        ->assertOk()
        ->assertSee('Chop etilgan kitob')
        ->assertDontSee('Yashirin kitob');
});

/**
 * A book whose asset was force-deleted keeps a null handle; it must not be offered.
 */
it('hides a book that lost its file or its page count', function (string $column): void {
    $book = catalogueBook(['title' => 'Fayli yo\'q kitob']);
    $book->forceFill([$column => null])->save();

    $this->get('/uz/library')->assertOk()->assertDontSee('Fayli yo\'q kitob');
})->with(['pdf_media_id', 'pages_count']);

it('defaults the catalogue to the request language and widens it on request', function (): void {
    catalogueBook(['title' => 'Ozbekcha kitob', 'language' => 'uz']);
    catalogueBook(['title' => 'Ruscha kitob', 'language' => 'ru']);

    $this->get('/uz/library')->assertOk()->assertSee('Ozbekcha kitob')->assertDontSee('Ruscha kitob');
    $this->get('/uz/library?lang=ru')->assertOk()->assertSee('Ruscha kitob')->assertDontSee('Ozbekcha kitob');
    $this->get('/uz/library?lang=all')->assertOk()->assertSee('Ozbekcha kitob')->assertSee('Ruscha kitob');
});

it('opens on every language until the request language holds a published book', function (): void {
    config()->set('edugames.seo.index', true);
    catalogueBook(['title' => 'Ruscha kitob', 'language' => 'ru']);
    catalogueBook(['title' => 'Yashirin kitob', 'language' => 'en', 'is_active' => false]);

    $this->get('/en/library')
        ->assertOk()
        ->assertSee('Ruscha kitob')
        ->assertDontSee('<meta name="robots" content="noindex', false);

    $this->get('/en/library?lang=en')
        ->assertOk()
        ->assertDontSee('Ruscha kitob')
        ->assertSee(__('library.empty.title', [], 'en'))
        ->assertSee('<link rel="canonical" href="http://localhost/en/library">', false)
        ->assertDontSee('<meta name="robots" content="noindex', false);

    catalogueBook(['title' => 'Inglizcha kitob', 'language' => 'en']);

    $this->get('/en/library')->assertOk()->assertSee('Inglizcha kitob')->assertDontSee('Ruscha kitob');
});

it('names the language of each book only in a list that mixes languages', function (): void {
    catalogueBook(['title' => 'Ruscha kitob', 'language' => 'ru']);
    $chip = '<span class="library-chip" lang="ru">';

    $this->get('/en/library')->assertOk()->assertSee('Ruscha kitob')->assertSee($chip, false);
    $this->get('/ru/library')->assertOk()->assertSee('Ruscha kitob')->assertDontSee($chip, false);
});

it('answers an empty catalogue with a page that stays out of the index', function (): void {
    config()->set('edugames.seo.index', true);

    $this->get('/en/library')
        ->assertOk()
        ->assertSee(__('library.empty.catalogue_title', [], 'en'))
        ->assertSee('<meta name="robots" content="noindex, follow">', false);
});

it('names no other language from the second catalogue page on', function (): void {
    config()->set('edugames.library.per_page', 1);
    catalogueBook(['title' => 'Birinchi']);
    catalogueBook(['title' => 'Ikkinchi']);

    $this->get('/uz/library')
        ->assertOk()
        ->assertSee('hreflang="ru" href="http://localhost/ru/library"', false)
        ->assertSee('hreflang="x-default" href="http://localhost/uz/library"', false);

    $this->get('/uz/library?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/library?page=2">', false)
        ->assertDontSee('hreflang=', false);

    $this->get('/uz/library?page=9')->assertRedirect('http://localhost/uz/library?page=2');
});

it('indexes only the first page of a list that repeats the whole catalogue', function (): void {
    config()->set(['edugames.library.per_page' => 1, 'edugames.seo.index' => true]);
    catalogueBook(['title' => 'Birinchi', 'language' => 'ru']);
    catalogueBook(['title' => 'Ikkinchi', 'language' => 'ru']);
    $noindex = '<meta name="robots" content="noindex, follow">';

    $this->get('/en/library')->assertOk()->assertDontSee($noindex, false);
    $this->get('/en/library?page=2')->assertOk()->assertSee($noindex, false);
    $this->get('/ru/library?page=2')->assertOk()->assertDontSee($noindex, false);
});

it('names a canonical that agrees with the page it is printed on', function (string $url, string $canonical, bool $noindex): void {
    config()->set(['edugames.library.per_page' => 1, 'edugames.seo.index' => true]);
    catalogueBook(['title' => 'Birinchi', 'language' => 'ru']);
    catalogueBook(['title' => 'Ikkinchi', 'language' => 'ru']);
    catalogueBook(['title' => 'Uchinchi', 'language' => 'uz']);
    catalogueBook(['title' => "To'rtinchi", 'language' => 'uz']);
    $robots = '<meta name="robots" content="noindex, follow">';
    $assertRobots = $noindex ? 'assertSee' : 'assertDontSee';

    $this->get($url)
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost'.$canonical.'">', false)
        ->{$assertRobots}($robots, false);

    $this->get($canonical)->assertOk()->{$assertRobots}($robots, false);
})->with([
    'en second page' => ['/en/library?page=2', '/en/library?page=2', true],
    'en all second page' => ['/en/library?lang=all&page=2', '/en/library?page=2', true],
    'en unknown language second page' => ['/en/library?lang=zz&page=2', '/en/library?page=2', true],
    'en other language second page' => ['/en/library?lang=ru&page=2', '/en/library', false],
    'uz second page' => ['/uz/library?page=2', '/uz/library?page=2', false],
    'uz own language second page' => ['/uz/library?lang=uz&page=2', '/uz/library?page=2', false],
    'uz all third page' => ['/uz/library?lang=all&page=3', '/uz/library', false],
    'uz other language second page' => ['/uz/library?lang=ru&page=2', '/uz/library', false],
]);

it('gives a book one address for search engines whatever the reader language', function (string $locale): void {
    catalogueBook(['title' => 'Ruscha kitob', 'active_slug' => 'ruscha-kitob', 'language' => 'ru']);

    $this->get('/'.$locale.'/library/ruscha-kitob')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/ru/library/ruscha-kitob">', false)
        ->assertSee('<meta property="og:url" content="http://localhost/ru/library/ruscha-kitob">', false)
        ->assertDontSee('hreflang=', false);
})->with(['en', 'ru']);

it('lists a book in a language without an interface under the site default', function (): void {
    catalogueBook(['title' => 'Qozoqcha kitob', 'active_slug' => 'qozoqcha-kitob', 'language' => 'kk']);

    $canonical = 'http://localhost/uz/library/qozoqcha-kitob';

    $this->get('/sitemap.xml', ['Accept-Language' => 'ru'])
        ->assertOk()
        ->assertSee('<loc>'.$canonical.'</loc>', false)
        ->assertDontSee('/ru/library/qozoqcha-kitob', false);

    $this->get('/ru/library/qozoqcha-kitob')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="'.$canonical.'">', false);
});

it('lists the catalogue in the sitemap once for each language that holds its own books', function (): void {
    config()->set('edugames.seo.index', true);
    $dates = [
        'ozbekcha-eski' => ['uz', '2026-11-10 02:30:00', true],
        'ozbekcha-yangi' => ['uz', '2026-11-20 02:30:00', true],
        'ruscha' => ['ru', '2026-11-25 02:30:00', true],
        'inglizcha-yashirin' => ['en', '2026-11-28 02:30:00', false],
        'ozbekcha-yashirin' => ['uz', '2026-11-29 02:30:00', false],
        'qozoqcha' => ['kk', '2026-11-30 02:30:00', true],
    ];

    foreach ($dates as $slug => [$language, $updatedAt, $active]) {
        $book = catalogueBook(['active_slug' => $slug, 'language' => $language, 'is_active' => $active]);
        LibraryBook::query()->whereKey($book->getKey())->toBase()->update(['updated_at' => $updatedAt]);
    }

    $xml = $this->get('/sitemap.xml', ['Accept-Language' => 'de'])->assertOk()->getContent();
    preg_match_all('#<loc>([^<]+)</loc><lastmod>([^<]+)</lastmod>#', $xml, $matches);
    $lastmod = array_combine($matches[1], $matches[2]);
    preg_match_all('#<loc>([^<]+/library)</loc>#', $xml, $listed);

    expect($listed[1])->toBe(['http://localhost/uz/library', 'http://localhost/ru/library'])
        ->and($lastmod['http://localhost/uz/library'])->toBe('2026-11-20T02:30:00+05:00')
        ->and($lastmod['http://localhost/uz/library'])->toBe($lastmod['http://localhost/uz/library/ozbekcha-yangi'])
        ->and($lastmod['http://localhost/ru/library'])->toBe($lastmod['http://localhost/ru/library/ruscha']);

    foreach ($listed[1] as $address) {
        $this->get($address)
            ->assertOk()
            ->assertSee('<link rel="canonical" href="'.$address.'">', false)
            ->assertSee('<meta name="robots" content="index, follow', false);
    }

    $this->get('/en/library')->assertOk();
});

it('takes the catalogue out of the sitemap when it has nothing to list', function (Closure $empty): void {
    $book = catalogueBook();

    $this->get('/sitemap.xml')->assertOk()->assertSee('<loc>http://localhost/uz/library</loc>', false);

    $empty($book);
    Cache::flush();

    $this->get('/sitemap.xml')->assertOk()->assertDontSee('/library</loc>', false);
})->with([
    'no book' => [fn (LibraryBook $book) => $book->delete()],
    'no published book' => [fn (LibraryBook $book) => $book->update(['is_active' => false])],
    'library switched off' => [fn () => config()->set('edugames.library.enabled', false)],
]);

it('narrows the catalogue by grade, type and title', function (): void {
    $subject = EducationSubject::query()->firstOrCreate(
        ['slug' => 'adabiyot'],
        ['code' => 'adb', 'name' => 'Adabiyot'],
    );

    catalogueBook(['title' => 'Beshinchi sinf darsligi', 'subject_id' => $subject->getKey()], [5]);
    catalogueBook(['title' => 'Oltinchi sinf mashqi', 'book_type' => 'workbook'], [6]);

    $this->get('/uz/library?grade=5')->assertOk()->assertSee('Beshinchi sinf darsligi')->assertDontSee('Oltinchi sinf mashqi');
    $this->get('/uz/library?type=workbook')->assertOk()->assertSee('Oltinchi sinf mashqi')->assertDontSee('Beshinchi sinf darsligi');
    $this->get('/uz/library?subject=adabiyot')->assertOk()->assertSee('Beshinchi sinf darsligi')->assertDontSee('Oltinchi sinf mashqi');
    $this->get('/uz/library?q=Beshinchi')->assertOk()->assertSee('Beshinchi sinf darsligi')->assertDontSee('Oltinchi sinf mashqi');
});

/**
 * An unknown or out-of-range value is dropped, not error-ed, and never reaches the query.
 */
it('drops an unknown filter value instead of failing', function (string $query): void {
    catalogueBook(['title' => 'Har doim korinadi']);

    $this->get('/uz/library?'.$query)->assertOk()->assertSee('Har doim korinadi');
})->with([
    'grade=99',
    'grade=abc',
    'type=nonsense',
    'subject=does-not-exist',
    'sort=; DROP TABLE library_books',
    'lang=zz',
]);

it('escapes wildcards in the search term rather than matching on them', function (): void {
    catalogueBook(['title' => 'Aniq nom']);

    $this->get('/uz/library?q=%')->assertOk()->assertDontSee('Aniq nom');
    $this->get('/uz/library?q='.urlencode('A%q'))->assertOk()->assertDontSee('Aniq nom');
    $this->get('/uz/library?q=niq')->assertOk()->assertSee('Aniq nom');
    $this->get('/uz/library?'.http_build_query(['q' => "''"]))->assertOk()->assertDontSee('Aniq nom');
});

it('matches a grade query against indexed facets without including other grades', function (): void {
    catalogueBook(['title' => 'Yettinchi darslik'], [7]);
    catalogueBook(['title' => 'Birinchi darslik'], [1]);

    $this->get('/uz/library?q=7-sinf')->assertOk()->assertSee('Yettinchi darslik')->assertDontSee('Birinchi darslik');
    $this->get('/uz/library?q=7%20класс')->assertOk()->assertSee('Yettinchi darslik')->assertDontSee('Birinchi darslik');
});

it('keeps short title prefixes searchable when grade facets precede the title', function (): void {
    catalogueBook(['title' => 'Fizika darsligi'], [7]);

    $this->get('/uz/library?q=fi')->assertOk()->assertSee('Fizika darsligi');
});

it('keeps legacy catalogue counts stable during a partial blob backfill', function (): void {
    $first = catalogueBook(['title' => 'Fizika 7-sinf birinchi'], [7]);
    $second = catalogueBook(['title' => 'Fizika 7-sinf ikkinchi'], [7]);
    \App\Models\SearchDocument::query()->where('searchable_id', $first->id)->where('searchable_type', 'library_book')->update(['search_blob' => null]);
    \App\Models\SearchDocument::query()->where('searchable_id', $second->id)->where('searchable_type', 'library_book')->update(['search_blob' => 'sinf07 unrelated']);
    config(['search.blob_reads_enabled' => false]);
    $this->get('/uz/library?q=fizika')->assertOk()->assertSee('Fizika 7-sinf birinchi')->assertSee('Fizika 7-sinf ikkinchi');
    $this->get('/uz/library?q=7-sinf')->assertOk()->assertSee('Fizika 7-sinf birinchi')->assertSee('Fizika 7-sinf ikkinchi');

    app(SearchDocumentIndexer::class)->indexModel($first->fresh());
    app(SearchDocumentIndexer::class)->indexModel($second->fresh());
    $this->get('/uz/library?q=fizika')->assertOk()->assertSee('Fizika 7-sinf birinchi')->assertSee('Fizika 7-sinf ikkinchi');
    $this->get('/uz/library?q=7-sinf')->assertOk()->assertSee('Fizika 7-sinf birinchi')->assertSee('Fizika 7-sinf ikkinchi');
    config(['search.blob_reads_enabled' => true]);
    $this->get('/uz/library?q=fizika')->assertOk()->assertSee('Fizika 7-sinf birinchi')->assertSee('Fizika 7-sinf ikkinchi');
    $this->get('/uz/library?q=7-sinf')->assertOk()->assertSee('Fizika 7-sinf birinchi')->assertSee('Fizika 7-sinf ikkinchi');
});

/**
 * Every sort ends on a unique column; without one, pagination duplicates and skips rows.
 */
it('paginates without repeating a book across pages', function (): void {
    config()->set('edugames.library.per_page', 2);

    foreach (range(1, 5) as $index) {
        catalogueBook(['title' => 'Kitob raqam '.$index, 'views_count' => 7]);
    }

    $collect = function (string $url): array {
        $html = $this->get($url)->assertOk()->getContent();
        preg_match_all('/Kitob raqam (\d+)/', $html, $matches);

        return array_values(array_unique($matches[1]));
    };

    foreach (['newest', 'popular', 'title'] as $sort) {
        $first = $collect('/uz/library?sort='.$sort);
        $second = $collect('/uz/library?sort='.$sort.'&page=2');

        expect($first)->toHaveCount(2)
            ->and($second)->toHaveCount(2)
            ->and(array_intersect($first, $second))->toBe([]);
    }
});

it('keeps every filter in the paginator links so a result stays linkable', function (): void {
    config()->set('edugames.library.per_page', 1);
    catalogueBook(['title' => 'Birinchi'], [5]);
    catalogueBook(['title' => 'Ikkinchi'], [5]);

    $this->get('/uz/library?grade=5&sort=title&q=i')
        ->assertOk()
        ->assertSee('grade=5', false)
        ->assertSee('sort=title', false);
});

it('renders the detail page for a published book and 404s an unpublished one', function (): void {
    $published = catalogueBook(['title' => 'Ochiq kitob', 'active_slug' => 'ochiq-kitob']);
    $hidden = catalogueBook(['title' => 'Yopiq kitob', 'active_slug' => 'yopiq-kitob', 'is_active' => false]);

    $this->get('/uz/library/'.$published->active_slug)->assertOk()->assertSee('Ochiq kitob');
    $this->get('/uz/library/'.$hidden->active_slug)->assertNotFound();
});

/**
 * The book stays discoverable and indexable; only the bytes are gated.
 */
it('shows a paid book with its metadata and a paywall instead of the read action', function (): void {
    $book = catalogueBook([
        'title' => 'Pulli kitob',
        'active_slug' => 'pulli-kitob',
        'access_level' => 'paid',
        'description' => 'Kitob haqida qisqacha',
    ]);

    $this->get('/uz/library/'.$book->active_slug)
        ->assertOk()
        ->assertSee('Pulli kitob')
        ->assertSee('Kitob haqida qisqacha')
        ->assertSee(__('library.detail.sign_in', [], 'uz'))
        ->assertSee(__('library.detail.sign_in_action', [], 'uz'))
        ->assertDontSee(__('library.detail.locked', [], 'uz'))
        ->assertDontSee(__('library.card.read', [], 'uz'));

    expect(session('url.intended'))->toContain('/library/'.$book->active_slug);

    $account = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($account)
        ->get('/uz/library/'.$book->active_slug)
        ->assertOk()
        ->assertSee(__('library.detail.locked', [], 'uz'))
        ->assertSee(__('library.detail.locked_action', [], 'uz'))
        ->assertDontSee(__('library.detail.sign_in', [], 'uz'))
        ->assertDontSee(__('library.card.read', [], 'uz'));
});

it('never renders an unknown page count as zero', function (): void {
    $book = catalogueBook(['title' => 'Sahifasiz', 'active_slug' => 'sahifasiz']);
    // Published rows always carry a count, so the view is exercised through the payload.
    expect(app(App\Services\Library\LibraryCatalogueService::class)->cardPayload($book, 'uz')['pagesCount'])
        ->toBe(40);

    $book->forceFill(['pages_count' => null])->save();

    expect(app(App\Services\Library\LibraryCatalogueService::class)->cardPayload($book->fresh(), 'uz')['pagesCount'])
        ->toBeNull();
});

it('never leaks the operator, the media ids or the provenance columns into a payload', function (): void {
    $book = catalogueBook([
        'title' => 'Manbali kitob',
        'source_url' => 'https://example.test/book.pdf',
        'rights_note' => 'Internal permission note',
    ]);

    $payload = app(App\Services\Library\LibraryCatalogueService::class)->cardPayload($book, 'uz');

    expect($payload)->not->toHaveKeys(['source_url', 'rights_note', 'created_by_id', 'pdf_media_id', 'cover_media_id'])
        ->and(json_encode($payload))->not->toContain('example.test')
        ->and(json_encode($payload))->not->toContain('Internal permission note');
});

it('redirects the bare path into the locale prefix', function (): void {
    $this->get('/library')->assertRedirect();
});

it('adds the library entry to the content navigation only while the flag is on', function (): void {
    expect(collect(App\Helpers\MenuHelper::getContentItems())->pluck('icon'))->toContain('library');

    config()->set('edugames.library.enabled', false);

    expect(collect(App\Helpers\MenuHelper::getContentItems())->pluck('icon'))->not->toContain('library');
});

/**
 * The escape character has to be declared: MySQL defaults to a backslash and SQLite has
 * no default at all, so a term holding `%` matched as a wildcard in exactly the place the
 * behaviour is asserted.
 */
it('treats a wildcard in the search term as a literal', function (): void {
    catalogueBook(['title' => '100% Adabiyot']);
    catalogueBook(['title' => 'Zoologiya']);

    $service = app(App\Services\Library\LibraryCatalogueService::class);

    $exact = $service->query(['language' => 'uz', 'grade' => null, 'subject' => null,
        'type' => null, 'q' => '100%', 'sort' => 'newest'])->get();

    $wildcardOnly = $service->query(['language' => 'uz', 'grade' => null, 'subject' => null,
        'type' => null, 'q' => '%', 'sort' => 'newest'])->get();

    expect($exact)->toHaveCount(1)
        ->and($exact->first()->title)->toBe('100% Adabiyot')
        // A bare `%` is a literal here, and no title starts with one.
        ->and($wildcardOnly)->toHaveCount(0);
});

/**
 * Covers upload CDN-private, so `variants` and `preview_url` are null for every book and
 * the field every other module reads produced no `og:image` at all — a `summary_large_image`
 * card with no image on every share. A minted URL is not the fix either: a preview crawler
 * fetches this long after the mint has expired.
 */
function catalogueCover(LibraryBook $book): MediaAsset
{
    $uuid = (string) Str::uuid();

    $cover = MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $book->created_by_id,
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 2048,
        'kind' => 'library-cover',
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'visibility' => 'private',
            'preview_url' => null,
            'variants' => null,
        ]],
    ]);

    $book->forceFill(['cover_media_id' => $cover->getKey()])->save();

    return $cover;
}

it('gives a book page a share image at a stable same-origin address', function (): void {
    $book = catalogueBook();
    $cover = catalogueCover($book);

    $response = $this->get('/uz/library/'.$book->active_slug)->assertOk();

    $expected = e(url('/uz/images/'.$cover->uuid));

    $response->assertSee('<meta property="og:image" content="'.$expected.'">', false)
        ->assertSee('<meta name="twitter:image" content="'.$expected.'">', false)
        ->assertDontSee('cdn.edugames.uz/s/', false);
});

it('resolves that address to the cover and follows the book out of publication', function (): void {
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);

    $book = catalogueBook();
    $cover = catalogueCover($book);

    Illuminate\Support\Facades\Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*/signed-url' => Illuminate\Support\Facades\Http::response([
            'data' => ['url' => 'https://cdn.edugames.uz/s/'.$cover->uuid.'?exp='.(time() + 500).'&sig=abc&c=300'],
        ]),
    ]);

    $redirect = (string) $this->get('/uz/images/'.$cover->uuid)
        ->assertRedirect()
        ->headers->get('Location');

    expect($redirect)->toStartWith('https://cdn.edugames.uz/s/'.$cover->uuid);

    $book->forceFill(['is_active' => false])->save();

    $this->get('/uz/images/'.$cover->uuid)->assertNotFound();
});

it('withholds the cover address entirely while the library flag is off', function (): void {
    $book = catalogueBook();
    $cover = catalogueCover($book);

    config()->set('edugames.library.enabled', false);

    $this->get('/uz/images/'.$cover->uuid)->assertNotFound();
});

it('tells a visitor the catalogue is unstocked rather than blaming the filters', function (): void {
    $body = $this->get('/uz/library')
        ->assertOk()
        ->assertSee(__('library.empty.catalogue_title', [], 'uz'))
        ->assertDontSee(__('library.empty.title', [], 'uz'))
        ->getContent();

    // The filter bar carries its own reset control, so the count is what separates
    // "no CTA in the empty state" from "no reset anywhere on the page".
    expect(substr_count((string) $body, __('library.filters.reset', [], 'uz')))->toBe(1);
});

it('keeps the filter wording when a book exists but the language filter hides it', function (): void {
    catalogueBook(['language' => 'ru', 'title' => 'Ruscha kitob']);

    $body = $this->get('/uz/library?lang=uz')
        ->assertOk()
        ->assertSee(__('library.empty.title', [], 'uz'))
        ->assertDontSee(__('library.empty.catalogue_title', [], 'uz'))
        ->getContent();

    expect(substr_count((string) $body, __('library.filters.reset', [], 'uz')))->toBe(2);

    LibraryBook::query()->where('language', 'ru')->update(['is_active' => false]);
    catalogueBook(['language' => 'uz', 'title' => 'Ozbekcha kitob']);
    Cache::flush();

    $this->get('/ru/library?lang=ru')
        ->assertOk()
        ->assertSee(__('library.empty.title', [], 'ru'))
        ->assertDontSee(__('library.empty.catalogue_title', [], 'ru'))
        ->assertSee('value="uz"', false);
});

it('describes the book once, in its own language, and with the stable cover address', function (): void {
    $book = catalogueBook([
        'title' => 'Strukturali kitob',
        'active_slug' => 'strukturali-kitob',
        'authors' => ['Alisher Navoiy'],
        'language' => 'uz',
        'publisher' => 'Oqituvchi nashriyoti',
        'pages_count' => 148,
    ]);
    $cover = catalogueCover($book);
    $image = e(url('/uz/images/'.$cover->uuid));

    $this->get('/uz/library/'.$book->active_slug)
        ->assertOk()
        ->assertSee('"@type": "Book"', false)
        ->assertSee('"name": "Strukturali kitob"', false)
        ->assertSee('"inLanguage": "uz"', false)
        ->assertSee('"name": "Alisher Navoiy"', false)
        ->assertSee('"name": "Oqituvchi nashriyoti"', false)
        ->assertSee('"numberOfPages": 148', false)
        ->assertSee($image, false)
        ->assertDontSee('sc=pages', false);

    $sitemap = $this->get('/sitemap.xml')->assertOk()->getContent();

    expect($sitemap)->toContain('/uz/library/strukturali-kitob')
        ->and($sitemap)->not->toContain('/ru/library/strukturali-kitob');
});

it('never puts a page credential on a catalogue card', function (): void {
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*/signed-url' => Http::response([
            'data' => ['url' => 'https://cdn.edugames.uz/s/cover?exp='.(time() + 500).'&sig=abc&c=300'],
        ]),
    ]);

    $uploaded = catalogueBook(['title' => 'Yuklangan muqova']);
    catalogueCover($uploaded);
    $rendered = catalogueBook(['title' => 'Chizilgan muqova']);
    catalogueCover($rendered);

    $service = app(App\Services\Library\LibraryCatalogueService::class);
    $guest = $service->cardPayload($uploaded->fresh(['coverMedia', 'subject', 'grades']), 'uz');
    $account = User::factory()->create();
    $signedIn = $service->cardPayload($rendered->fresh(['coverMedia', 'subject', 'grades']), 'uz', $account);

    expect($guest['coverUrl'])->not->toContain('sc=pages')
        ->and($guest['coverUrl'])->not->toContain('/p/')
        ->and($signedIn['coverUrl'])->not->toContain('sc=pages')
        ->and($signedIn['coverUrl'])->not->toContain('/p/');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/signed-url')
        && ($request->data()['scope'] ?? null) !== 'pages');
    Http::assertNotSent(fn ($request): bool => ($request->data()['scope'] ?? null) === 'pages');
});

it('offers no download figure in the card payload', function (): void {
    $payload = app(App\Services\Library\LibraryCatalogueService::class)
        ->cardPayload(catalogueBook()->fresh(['coverMedia', 'subject', 'grades']), 'uz');

    expect($payload)->not->toHaveKey('downloadsCount')
        ->and($payload)->not->toHaveKey('downloads');
});

it('names no download string in any user-facing language', function (): void {
    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        /** @var array<string, mixed> $copy */
        $copy = require lang_path($locale.'/library.php');
        $stats = is_array($copy['stats'] ?? null) ? $copy['stats'] : [];

        expect($stats)->not->toHaveKey('downloads');
    }
});

it('translates the sign-in action in every user-facing language', function (string $locale, string $sentence, string $action): void {
    $book = catalogueBook(['title' => 'Mehmon kitobi', 'active_slug' => 'mehmon-'.$locale]);

    $this->get('/'.$locale.'/library/'.$book->active_slug)
        ->assertOk()
        ->assertSee($sentence)
        ->assertSee($action)
        ->assertDontSee('library.detail.sign_in', false);
})->with([
    'en' => ['en', 'Sign in to read this book.', 'Sign in'],
    'uz' => ['uz', 'Bu kitobni o\'qish uchun tizimga kiring.', 'Kirish'],
    'ru' => ['ru', 'Войдите, чтобы читать эту книгу.', 'Войти'],
    'de' => ['de', 'Melden Sie sich an, um dieses Buch zu lesen.', 'Anmelden'],
    'es' => ['es', 'Inicia sesión para leer este libro.', 'Iniciar sesión'],
]);

it('offers only languages that hold a published book', function (): void {
    catalogueBook(['language' => 'uz', 'title' => 'Faqat ozbekcha']);
    Cache::flush();

    $this->get('/uz/library')
        ->assertOk()
        ->assertSee('value="uz"', false)
        ->assertDontSee('value="ru"', false)
        ->assertDontSee('value="en"', false);
});

function catalogueServiceRejectingFullText(array $errorInfo): LibraryCatalogueService
{
    return new class($errorInfo, app(LibraryCoverUrlService::class), app(LibraryAccessService::class)) extends LibraryCatalogueService
    {
        private bool $rejected = false;

        public function __construct(
            private readonly array $errorInfo,
            LibraryCoverUrlService $covers,
            LibraryAccessService $access,
        ) {
            parent::__construct($covers, $access);
        }

        protected function supportsFullText(string $term, string $boolean): bool
        {
            // The driver list is the only thing this double replaces: it answers as a
            // MySQL connection would, and still honours the degradation switch.
            return $this->fullTextAvailable && mb_strlen($term) >= 3 && $boolean !== '';
        }

        protected function paginateOnce(array $filters): LengthAwarePaginator
        {
            if (! $this->rejected) {
                // Builds the reader's own query, so the full-text decision is recorded,
                // then answers the way a server with no FULLTEXT index answers.
                $this->query($filters)->toSql();
                $this->rejected = true;
                $previous = new PDOException('rejected');
                $previous->errorInfo = $this->errorInfo;

                throw new QueryException('mysql', 'select 1', [], $previous);
            }

            return parent::paginateOnce($filters);
        }
    };
}

it('degrades the catalogue to the portable predicate when the column has no full-text index', function (): void {
    catalogueBook(['title' => 'Fizika darsligi'], [7]);
    app()->instance(LibraryCatalogueService::class, catalogueServiceRejectingFullText(['HY000', 1191, 'no matching key']));
    Log::spy();

    $this->get('/uz/library?q=fizika')->assertOk()->assertSee('Fizika darsligi');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'library.fulltext_rejected'
            // The literal the search reader hashes for this query, so one refused
            // query correlates across both logs.
            && $context['query_hash'] === hash('sha256', '+fizika*')
            && $context['driver_code'] === 1191
            && ! str_contains(json_encode($context), 'fizika'))
        ->once();
});

it('does not hide any other catalogue database failure behind the portable predicate', function (): void {
    catalogueBook(['title' => 'Fizika darsligi'], [7]);
    app()->instance(LibraryCatalogueService::class, catalogueServiceRejectingFullText(['HY000', 2006, 'server has gone away']));
    Log::spy();

    $this->get('/uz/library?q=fizika')->assertStatus(500);

    Log::shouldNotHaveReceived('warning', fn (string $message): bool => $message === 'library.fulltext_rejected');
});

it('does not swallow a full-text refusal on a query that never used the index', function (): void {
    catalogueBook(['title' => 'Fizika darsligi'], [7]);
    app()->instance(LibraryCatalogueService::class, catalogueServiceRejectingFullText(['HY000', 1191, 'no matching key']));
    Log::spy();

    // Two characters: the reader is on its LIKE leg, so a missing index cannot be the
    // cause and retrying would only hide the real failure.
    $this->get('/uz/library?q=fi')->assertStatus(500);

    Log::shouldNotHaveReceived('warning', fn (string $message): bool => $message === 'library.fulltext_rejected');
});

it('leaves the degradation behind with the read that caused it', function (): void {
    catalogueBook(['title' => 'Fizika darsligi'], [7]);
    $service = catalogueServiceRejectingFullText(['HY000', 1191, 'no matching key']);
    app()->instance(LibraryCatalogueService::class, $service);

    $this->get('/uz/library?q=fizika')->assertOk()->assertSee('Fizika darsligi');

    // `query()` is public and resets nothing, so a degradation that outlived its read
    // would hand this caller the LIKE predicate for good.
    $filters = $service->filters(Request::create('/uz/library?q=fizika'));
    expect(strtolower($service->query($filters)->toSql()))->toContain('match');
});

// Six controls do not tell a reader what the list is filtered by; the hub has
// shown the applied set as removable chips since the last wave.
it('shows one removable chip per applied library filter', function (): void {
    $html = (string) $this->get('/uz/library?grade=5&type=textbook&lang=uz&sort=newest')
        ->assertOk()
        ->getContent();

    expect(substr_count($html, 'library-chip--applied'))->toBe(3)
        ->and($html)->toContain(e(__('library.filters.applied')));

    // Removing one chip drops exactly that parameter and keeps the rest.
    expect($html)->toContain('?'.e(http_build_query(['type' => 'textbook', 'lang' => 'uz', 'sort' => 'newest'])));
});

it('shows no chips when nothing is applied', function (): void {
    $html = (string) $this->get('/uz/library?lang=all')
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('library-chip--applied');
});

function bookMetaDescription(LibraryBook $book, string $locale = 'uz'): string
{
    $html = test()->get('/'.$locale.'/library/'.$book->active_slug)->assertOk()->getContent();
    preg_match('/<meta name="description" content="([^"]*)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

it('builds a book meta description from the facts, not the stored description', function (): void {
    $subject = EducationSubject::query()->where('slug', 'matematika')->firstOrFail();
    $first = catalogueBook(['title' => 'Algebra', 'description' => 'Умумий тавсиф', 'subject_id' => $subject->getKey(), 'publish_year' => 2022, 'pages_count' => 144], [7]);
    $second = catalogueBook(['title' => 'Geometriya', 'description' => 'Умумий тавсиф', 'book_type' => 'workbook', 'pages_count' => 21], [8]);

    expect(bookMetaDescription($first))->toBe("Algebra: Darslik, Matematika, 7-sinf, 2022, 144 bet. Brauzerda onlayn o'qing.")
        ->and(bookMetaDescription($second))->toBe("Geometriya: Mashq daftari, 8-sinf, 21 bet. Brauzerda onlayn o'qing.")
        ->and(bookMetaDescription($first, 'ru'))->toBe('Algebra: Учебник, '.$subject->localizedName('ru').', 7 класс, 2022, 144 страницы. Читайте онлайн в браузере.');

    $this->get('/uz/library/'.$first->active_slug)->assertSee('Умумий тавсиф');
});

it('leaves no empty comma where a book fact is missing', function (): void {
    $book = catalogueBook(['title' => 'Alifbo']);

    expect(bookMetaDescription($book))->toBe("Alifbo: Darslik, 40 bet. Brauzerda onlayn o'qing.");
});

it('keeps the book meta description inside the limit without cutting the title', function (int $length): void {
    $title = str_repeat('a', $length);
    $book = catalogueBook(['title' => $title, 'publish_year' => 2022], [7]);
    $description = bookMetaDescription($book);

    expect(mb_strlen($description))->toBeLessThanOrEqual(160)
        ->and($description)->toStartWith($title)
        ->and($description)->not->toContain(', .');
})->with([100, 150]);

it('drops book facts from the end first', function (): void {
    $book = catalogueBook(['title' => str_repeat('a', 105), 'publish_year' => 2022], [7]);

    expect(bookMetaDescription($book))->toBe(str_repeat('a', 105).": Darslik, 7-sinf, 2022. Brauzerda onlayn o'qing.");
});
