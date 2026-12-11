<?php

use App\Models\SearchDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class);

it('uses the portable search fallback when fulltext search is unavailable', function () {
    SearchDocument::query()->create([
        'document_key' => 'test-search:1',
        'searchable_type' => 'tests',
        'category' => 'games',
        'visibility' => SearchDocument::VISIBILITY_PUBLIC,
        'status' => 'active',
        'title' => 'Alphabet game',
        'description' => 'Alphabet learning set',
        'keywords' => 'alphabet,letters',
        'url' => '/uz/games/alphabet',
        'icon' => 'search',
        'weight' => 100,
        'popularity' => 10,
    ]);

    getJson('/api/search?q=alphabet')
        ->assertOk()
        ->assertJsonPath('count', 1)
        ->assertJsonPath('results.0.title', 'Alphabet game');
});

it('keeps the search results page noindex even when indexing is enabled', function (): void {
    config(['edugames.seo.index' => true]);

    $this->get('/uz/search?q=alphabet')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

    $this->get('/uz/about')
        ->assertOk()
        ->assertHeaderMissing('X-Robots-Tag');
});

it('keeps owner-only documents private in the portable search fallback', function (): void {
    $owner = \App\Models\User::factory()->create();
    $other = \App\Models\User::factory()->create();

    SearchDocument::query()->create([
        'document_key' => 'test-search:private',
        'searchable_type' => 'tests',
        'owner_id' => $owner->getKey(),
        'category' => 'materials',
        'visibility' => SearchDocument::VISIBILITY_OWNER,
        'status' => 'active',
        'title' => 'Private algebra worksheet',
        'description' => 'Owner only',
        'keywords' => 'algebra',
        'url' => '/uz/materials/private',
    ]);

    $this->actingAs($other)
        ->getJson('/api/search?q=algebra')
        ->assertOk()
        ->assertJsonPath('count', 0);

    $this->actingAs($owner)
        ->getJson('/api/search?q=algebra')
        ->assertOk()
        ->assertJsonPath('count', 1)
        ->assertJsonPath('results.0.title', 'Private algebra worksheet');
});

it('withdraws subject rows even while they remain indexed and accepts old subject links', function (): void {
    SearchDocument::query()->create([
        'document_key' => 'subject:test', 'searchable_type' => 'education_subject',
        'category' => 'subjects', 'visibility' => SearchDocument::VISIBILITY_PUBLIC,
        'status' => 'active', 'title' => 'Fizika', 'url' => '/uz/games',
    ]);
    SearchDocument::query()->create([
        'document_key' => 'content:test', 'searchable_type' => 'tests',
        'category' => 'games', 'visibility' => SearchDocument::VISIBILITY_PUBLIC,
        'status' => 'active', 'title' => 'Fizika mashqi', 'url' => '/uz/games/fizika',
    ]);

    getJson('/api/search?q=fizika&type=subjects')->assertOk()
        ->assertJsonPath('type', 'all')->assertJsonPath('count', 1)
        ->assertJsonPath('results.0.type', 'games');
    expect(SearchDocument::query()->where('category', 'subjects')->exists())->toBeTrue();
});

it('uses the requested interface locale for a pricing result', function (): void {
    SearchDocument::query()->create([
        'document_key' => 'plan:test', 'searchable_type' => 'plan', 'category' => 'pricing',
        'visibility' => SearchDocument::VISIBILITY_PUBLIC, 'status' => 'active',
        'title' => 'Individual Premium', 'url' => '/uz/pricing#plan-premium',
    ]);

    getJson('/api/search?q=Individual&locale=ru')->assertOk()
        ->assertJsonPath('results.0.url', '/ru/pricing#plan-premium');
});

it('does not turn a query made only of folded apostrophes into a match-all search', function (): void {
    config(['search.blob_reads_enabled' => true]);
    SearchDocument::query()->create([
        'document_key' => 'fold:test', 'searchable_type' => 'tests', 'category' => 'games',
        'visibility' => SearchDocument::VISIBILITY_PUBLIC, 'status' => 'active',
        'title' => 'Fizika', 'search_blob' => 'fizika', 'url' => '/uz/games/fizika',
    ]);

    getJson('/api/search?'.http_build_query(['q' => "''"]))->assertOk()
        ->assertJsonPath('count', 0)->assertJsonPath('total', 0);
});

it('partitions guest cache when normalized readers are enabled after backfill', function (): void {
    SearchDocument::query()->create([
        'document_key' => 'reader-toggle:test', 'searchable_type' => 'tests', 'category' => 'games',
        'visibility' => SearchDocument::VISIBILITY_PUBLIC, 'status' => 'active',
        'title' => 'Oʻzbek tili', 'search_blob' => 'ozbek tili', 'url' => '/uz/games/uzbek',
    ]);
    config(['search.blob_reads_enabled' => false]);
    getJson('/api/search?q=ozbek')->assertOk()->assertJsonPath('count', 0);
    config(['search.blob_reads_enabled' => true]);
    getJson('/api/search?q=ozbek')->assertOk()->assertJsonPath('count', 1);
});
