<?php

use App\Models\SearchDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * A catalogue game the indexer's path map does not name is indexed at the games hub, so
 * every search hit for it opens the list instead of the game. Two games shipped that way
 * before this case existed: grouping and the reading marathon.
 */
uses(RefreshDatabase::class);

it('indexes every catalogue game at its own page', function (): void {
    app(\App\Services\Search\SearchDocumentIndexer::class)->indexStaticDocuments();

    $documents = SearchDocument::query()
        ->where('searchable_type', 'static_game')
        ->where('locale', 'uz')
        ->pluck('url', 'document_key');

    expect($documents)->not->toBeEmpty();

    foreach (array_keys((array) config('games.catalog')) as $key) {
        $url = $documents['static_game:uz:'.$key] ?? null;

        expect($url)->not->toBeNull("the catalogue game [{$key}] is not indexed");
        // the hub's own path is what an unmapped route falls back to
        expect($url)->not->toBe('/uz/games', "the catalogue game [{$key}] is indexed at the hub, not at itself")
            ->and($url)->toStartWith('/uz/games/');
    }
});
