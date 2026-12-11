<?php

use App\Models\SearchDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['edugames.library.enabled' => true, 'search.blob_reads_enabled' => true]);
});

function layoutSearchDocument(string $category, int $number, ?User $owner = null): void
{
    SearchDocument::query()->create([
        'document_key' => $category.':layout:'.$number,
        'searchable_type' => 'tests', 'category' => $category,
        'owner_id' => $owner?->id,
        'visibility' => $owner ? SearchDocument::VISIBILITY_OWNER : SearchDocument::VISIBILITY_PUBLIC,
        'status' => 'active', 'title' => 'Fizika '.$category.' '.$number,
        'search_blob' => 'fizika '.$category.' '.$number,
        'url' => '/uz/'.$category.'/'.$number, 'weight' => 700,
    ]);
}

it('shows a block for each matching category with its total', function (): void {
    foreach (range(1, 25) as $number) {
        layoutSearchDocument('games', $number);
    }
    layoutSearchDocument('library', 1);

    $result = $this->getJson('/api/search?q=fizika&layout=blocks')->assertOk();
    expect($result->json('total'))->toBe(26)
        ->and($result->json('totals.games'))->toBe(25)
        ->and($result->json('totals.library'))->toBe(1)
        ->and(collect($result->json('blocks'))->pluck('category')->all())->toContain('games', 'library');
    $this->getJson('/api/search?q=fizika&type=library')->assertOk()
        ->assertJsonPath('totals.games', 25)->assertJsonPath('totals.library', 1);
});

it('retains a well-ranked library block beside large long-text categories', function (): void {
    foreach (['games', 'materials', 'blog', 'videos'] as $category) {
        foreach (range(1, 25) as $number) {
            layoutSearchDocument($category, $number);
        }
        SearchDocument::query()->where('category', $category)->update([
            'title' => $category === 'games' ? 'fizika' : 'Boshqa dars',
            'search_blob' => 'fizika '.str_repeat('mavzu ', 1200),
        ]);
    }
    foreach (range(1, 20) as $number) {
        layoutSearchDocument('library', $number);
    }

    $result = $this->getJson('/api/search?q=fizika&layout=blocks')->assertOk();
    $categories = collect($result->json('blocks'))->pluck('category')->all();
    expect($result->json('totals.library'))->toBe(20)
        ->and($categories)->toHaveCount(5)
        ->and(array_search('library', $categories, true))->toBeInt()->toBeLessThan(3);
});

it('paginates category results and excludes private rows from every total', function (): void {
    foreach (range(1, 25) as $number) {
        layoutSearchDocument('games', $number);
    }
    layoutSearchDocument('materials', 1, User::factory()->create());

    $first = $this->getJson('/api/search?q=fizika&type=games&page=1')->assertOk();
    $second = $this->getJson('/api/search?q=fizika&type=games&page=2')->assertOk();
    expect($first->json('total'))->toBe(25)
        ->and($first->json('totals.materials'))->toBeNull()
        ->and($second->json('page'))->toBe(2)
        ->and(array_intersect(array_column($first->json('results'), 'url'), array_column($second->json('results'), 'url')))->toBeEmpty();
});

it('clamps pages on both ends without rejecting the request', function (int $requested, int $served): void {
    foreach (range(1, 25) as $number) {
        layoutSearchDocument('games', $number);
    }

    $this->getJson('/api/search?q=fizika&type=games&page='.$requested)->assertOk()
        ->assertJsonPath('page', $served)->assertJsonPath('total', 25);
})->with([[0, 1], [-1, 1], [99, 2]]);

it('shows the depth limit with the true total after an excessively deep request', function (): void {
    foreach (range(1, 201) as $number) {
        layoutSearchDocument('games', $number);
    }
    $this->getJson('/api/search?q=fizika&type=games&page=99')->assertOk()
        ->assertJsonPath('page', 10)->assertJsonPath('total', 201)->assertJsonPath('depth_limited', true);
    $this->get('/uz/search?q=fizika&type=games&page=99')->assertOk()
        ->assertSee('201 ta natija')->assertSee('Yana natijalar bor');
});

it('keeps the guest caches for flat and block layouts distinct', function (): void {
    layoutSearchDocument('games', 1);
    layoutSearchDocument('library', 1);
    $this->getJson('/api/search?q=fizika&layout=blocks&limit=3')->assertOk()
        ->assertJsonCount(2, 'blocks');
    $this->getJson('/api/search?q=fizika&layout=flat&limit=3')->assertOk()
        ->assertJsonCount(0, 'blocks')->assertJsonCount(2, 'results');
});

it('interleaves categories in the flat dropdown layout', function (): void {
    foreach (range(1, 8) as $number) {
        layoutSearchDocument('games', $number);
        layoutSearchDocument('materials', $number);
        layoutSearchDocument('library', $number);
    }
    SearchDocument::query()->where('category', 'games')->update(['weight' => 900]);
    SearchDocument::query()->where('category', 'materials')->update(['weight' => 700]);
    SearchDocument::query()->where('category', 'library')->update(['weight' => 600]);

    $response = $this->getJson('/api/search?q=fizika&layout=flat&limit=3')->assertOk();
    expect(collect($response->json('results'))->pluck('type')->unique()->count())->toBe(3);
});

it('orders blocks by the mean of the top three scores instead of an outlier', function (): void {
    foreach (range(1, 3) as $number) {
        layoutSearchDocument('games', $number);
        layoutSearchDocument('materials', $number);
    }
    SearchDocument::query()->where('category', 'games')->update(['title' => 'fizika', 'weight' => 700]);
    SearchDocument::query()->where('category', 'materials')->update(['weight' => 500]);
    SearchDocument::query()->where('document_key', 'materials:layout:1')->update(['title' => 'fizika', 'weight' => 1000]);

    $result = $this->getJson('/api/search?q=fizika&layout=blocks')->assertOk();
    expect(collect($result->json('blocks'))->pluck('category')->all())->toBe(['games', 'materials']);
});

it('keeps fractional relevance when interleaving the dropdown', function (): void {
    foreach (['games', 'library'] as $category) {
        layoutSearchDocument($category, 1);
        layoutSearchDocument($category, 2);
    }
    foreach ([['games', 1, 900], ['games', 2, 710], ['library', 1, 600], ['library', 2, 550]] as [$category, $index, $weight]) {
        SearchDocument::query()->where('document_key', $category.':layout:'.$index)
            ->update(['title' => $index === 1 ? 'fizika' : 'fizika other', 'weight' => $weight]);
    }

    $result = $this->getJson('/api/search?q=fizika&layout=flat&limit=4')->assertOk();
    expect(collect($result->json('results'))->pluck('type')->all())->toBe(['games', 'library', 'library', 'games']);
});

it('matches only the requested zero-padded grade facet', function (int $grade, string $suffix): void {
    foreach ([1, 7, 10, 11] as $number) {
        layoutSearchDocument('library', $number);
        SearchDocument::query()->where('document_key', 'library:layout:'.$number)
            ->update(['search_blob' => 'sinf'.str_pad((string) $number, 2, '0', STR_PAD_LEFT).' fizika']);
    }

    $result = $this->getJson('/api/search?'.http_build_query(['q' => $grade.$suffix, 'type' => 'library']))->assertOk();
    expect($result->json('total'))->toBe(1)
        ->and($result->json('results.0.url'))->toBe('/uz/library/'.$grade);
})->with([[1, '-sinf'], [1, ' класс'], [7, '-sinf'], [7, ' класс'], [11, '-sinf'], [11, ' класс']]);

it('renders blocks and links to the next page of a category', function (): void {
    foreach (range(1, 25) as $number) {
        layoutSearchDocument('games', $number);
    }
    layoutSearchDocument('library', 1);

    $this->get('/uz/search?q=fizika')->assertOk()->assertSee('Kutubxona (1)')
        ->assertSee('Barcha 25 ta natija');
    $this->get('/uz/search?q=fizika&type=games')->assertOk()
        ->assertSee('Keyingi')->assertSee('page=2', false);
});

it('logs one anonymized zero result event on a guest cache miss', function (): void {
    \Illuminate\Support\Facades\Log::spy();
    $this->getJson('/api/search?q=unfindabletopic')->assertOk()->assertJsonPath('total', 0);
    $this->getJson('/api/search?q=unfindabletopic')->assertOk()->assertJsonPath('total', 0);

    \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->withArgs(
        fn (string $event, array $context): bool => $event === 'search.zero_results'
            && $context['query_hash'] === hash('sha256', 'unfindabletopic')
            && $context['token_count'] === 1
            && ! str_contains(json_encode($context), 'unfindabletopic')
            && ! array_key_exists('user_id', $context),
    )->once();
});

it('does not make extra image queries when a library result page grows', function (): void {
    foreach (range(1, 20) as $number) {
        layoutSearchDocument('library', $number);
    }
    $service = app(\App\Services\Search\SearchService::class);
    $viewer = User::factory()->create();
    $service->search($viewer, 'fizika', 'library', 'uz');
    \Illuminate\Support\Facades\DB::enableQueryLog();
    \Illuminate\Support\Facades\DB::flushQueryLog();
    $one = $service->search($viewer, 'fizika library 19', 'library', 'uz');
    $oneQueries = count(\Illuminate\Support\Facades\DB::getQueryLog());
    \Illuminate\Support\Facades\DB::flushQueryLog();
    $many = $service->search($viewer, 'fizika', 'library', 'uz');
    $manyQueries = count(\Illuminate\Support\Facades\DB::getQueryLog());
    \Illuminate\Support\Facades\DB::disableQueryLog();

    expect($one['count'])->toBe(1)->and($many['count'])->toBe(20)->and($manyQueries)->toBe($oneQueries);
});

it('renders rows on the search page when the flat layout is requested', function (): void {
    foreach (range(1, 5) as $number) {
        layoutSearchDocument('games', $number);
        layoutSearchDocument('materials', $number);
    }

    $page = $this->get('/uz/search?q=fizika&layout=flat')->assertOk()->getContent();

    expect(substr_count($page, 'Fizika games'))->toBeGreaterThan(0);
});

it('orders the category totals by the search vocabulary and not by the engine', function (): void {
    layoutSearchDocument('blog', 1);
    layoutSearchDocument('games', 1);
    layoutSearchDocument('library', 1);

    $totals = $this->getJson('/api/search?q=fizika')->assertOk()->json('totals');

    expect(array_keys($totals))->toBe(['games', 'blog', 'library']);
});

it('renders the search page itself on a clamped page and a withdrawn category', function (string $query): void {
    foreach (range(1, 25) as $number) {
        layoutSearchDocument('games', $number);
    }

    $this->get('/uz/search?q=fizika&'.$query)->assertOk();
})->with(['type=games&page=0', 'type=games&page=-1', 'type=games&page=99', 'type=subjects']);

it('bounds a short query to a word start instead of scanning the whole blob', function (): void {
    layoutSearchDocument('games', 1);

    expect($this->getJson('/api/search?q=fi')->assertOk()->json('total'))->toBe(1)
        ->and($this->getJson('/api/search?q=zi')->assertOk()->json('total'))->toBe(0);
});

it('renders the dropdown see-all label with a substitutable count in every locale', function (string $locale, string $expected): void {
    // The token is only half the contract: the label has to reach the page with the
    // count still substitutable, in the locale's own wording. The Playwright case
    // asserts the substituted result, and only in `uz`.
    expect($this->get('/'.$locale)->assertOk()->getContent())->toContain($expected);
})->with([
    'uz' => ['uz', 'Barcha {count} ta natija'],
    // Cyrillic leaves `Js::from` as \uXXXX escapes, which is the form the page carries.
    'ru' => ['ru', '\u0412\u0441\u0435 \u0440\u0435\u0437\u0443\u043b\u044c\u0442\u0430\u0442\u044b: {count}'],
    'en' => ['en', 'See all {count} results'],
    'de' => ['de', 'Alle {count} Ergebnisse'],
    'es' => ['es', 'Ver los {count} resultados'],
]);

it('keeps the header dropdown count substitution out of the translator placeholder space', function (): void {
    // The header rides on every page, so a `:count` left in its markup is a visible
    // placeholder on routes that have nothing to do with search — and the site-wide
    // guard in PricingFeatureTest reads it as a leak.
    $home = $this->get('/uz')->assertOk();

    $home->assertDontSee(':count');
    expect($home->getContent())->toContain('{count}');
});

it('puts an exact title above a heavier document that only mentions the query', function (): void {
    SearchDocument::query()->create([
        'document_key' => 'games:exact', 'searchable_type' => 'tests', 'category' => 'games',
        'visibility' => SearchDocument::VISIBILITY_PUBLIC, 'status' => 'active',
        'title' => 'Matematika', 'search_title' => 'matematika', 'search_blob' => 'matematika',
        'url' => '/uz/games/exact', 'weight' => 640,
    ]);
    SearchDocument::query()->create([
        'document_key' => 'games:mention', 'searchable_type' => 'tests', 'category' => 'games',
        'visibility' => SearchDocument::VISIBILITY_PUBLIC, 'status' => 'active',
        'title' => 'Informatika metodikasi', 'search_title' => 'informatika metodikasi',
        'search_blob' => "informatika metodikasi\nmatematika darsida nima qilinadi matematika",
        'description' => 'Metodika', 'url' => '/uz/games/mention', 'weight' => 900,
    ]);

    $titles = array_column($this->getJson('/api/search?q=matematika&type=games&limit=5')->assertOk()->json('results'), 'title');

    expect($titles)->toBe(['Matematika', 'Informatika metodikasi']);
});

it('counts a title that opens with the query on a word boundary as naming it', function (): void {
    // "Ingliz tili 1-sinf" names the query; "ingliz tilida gaplashish" only starts with it.
    foreach ([['book', 'Ingliz tili 1-sinf', 'ingliz tili 1-sinf', 'library', 780], ['talk', 'Ingliz tilida gaplashish', 'ingliz tilida gaplashish', 'games', 900]] as [$key, $title, $folded, $category, $weight]) {
        SearchDocument::query()->create([
            'document_key' => $category.':'.$key, 'searchable_type' => 'tests', 'category' => $category,
            'visibility' => SearchDocument::VISIBILITY_PUBLIC, 'status' => 'active',
            'title' => $title, 'search_title' => $folded, 'search_blob' => $folded,
            'url' => '/uz/'.$category.'/'.$key, 'weight' => $weight,
        ]);
    }

    $titles = array_column($this->getJson('/api/search?'.http_build_query(['q' => 'ingliz tili', 'type' => 'all', 'layout' => 'flat', 'limit' => 5]))->assertOk()->json('results'), 'title');

    expect($titles)->toBe(['Ingliz tili 1-sinf', 'Ingliz tilida gaplashish']);
});

it('keeps the title-head tier above the whole relevance term', function (): void {
    // The relevance term is unreachable on sqlite, where no MATCH runs, so the tier's
    // margin over it is asserted from the expression's own numbers.
    $read = function (string $name): int|float {
        $c = new ReflectionClass(App\Services\Search\SearchService::class);

        return $c->getConstant($name);
    };

    expect($read('TITLE_HEAD_BONUS'))->toBe(700)
        ->and($read('RELEVANCE_CAP') * $read('RELEVANCE_WEIGHT'))->toBe(600)
        ->and($read('TITLE_PREFIX_BONUS'))->toBe(400)
        ->and($read('TITLE_CONTAINS_BONUS'))->toBe(140);
});
