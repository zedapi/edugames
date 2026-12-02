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
