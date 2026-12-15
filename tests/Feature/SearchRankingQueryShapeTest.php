<?php

use App\Models\SearchDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['edugames.library.enabled' => true, 'search.blob_reads_enabled' => true]);
});

function shapeSearchDocument(string $category, int $number): void
{
    SearchDocument::query()->create([
        'document_key' => $category.':shape:'.$number,
        'searchable_type' => 'tests', 'category' => $category,
        'visibility' => SearchDocument::VISIBILITY_PUBLIC,
        'status' => 'active', 'title' => 'Kimyo '.$category.' '.$number,
        'description' => 'A description long enough to be worth keeping out of a temporary table.',
        'image_url' => '/img/'.$category.'/'.$number.'.webp',
        'search_blob' => 'kimyo '.$category.' '.$number,
        'url' => '/uz/'.$category.'/'.$number, 'weight' => 700,
    ]);
}

/**
 * On 2026-12-15 every search on production pinned a core for minutes: the ranking pipeline
 * carried the display payload through three window layers, and a temporary table holding a
 * TEXT column is built on disk, so each layer paid for `description`, `url` and `image_url`
 * again. The payload is now joined back by primary key once the ranking is done.
 */
it('keeps the display payload out of the ranked subquery', function (): void {
    foreach (range(1, 4) as $number) {
        shapeSearchDocument('games', $number);
    }

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->getJson('/api/search?q=kimyo')->assertOk();

    $ranking = collect($statements)->first(fn (string $sql): bool => str_contains($sql, 'category_rank'));
    expect($ranking)->not->toBeNull();

    // `description` and `image_url` still read inside the score expression, so the fingerprint
    // is the projection list the window layers carry, not the mention of a column anywhere.
    $bare = str_replace(['"', '`'], '', (string) $ranking);
    expect($bare)->toContain('select id, category, visibility, owner_id, weight, popularity, source_updated_at,')
        ->and($bare)->not->toContain('select id, category, title, description, url, icon, image_url,');
});

/**
 * `category_head`, `category_top` and `category_weight` hold one value per category, so a
 * window function over the whole match set pays for a sort of every matching row per layer
 * where a GROUP BY pays for one row per category.
 */
it('derives the per-category head values from a grouped subquery, not a window over every row', function (): void {
    foreach (range(1, 4) as $number) {
        shapeSearchDocument('games', $number);
    }

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->getJson('/api/search?q=kimyo')->assertOk();

    $ranking = collect($statements)->first(fn (string $sql): bool => str_contains($sql, 'category_head'));
    expect($ranking)->not->toBeNull();

    $bare = str_replace(['"', '`'], '', (string) $ranking);
    expect($bare)->toContain('group by category')
        ->and($bare)->not->toContain('OVER (PARTITION BY category) AS category_head')
        ->and($bare)->not->toContain('OVER (PARTITION BY category) AS category_top')
        ->and($bare)->not->toContain('OVER (PARTITION BY category) AS category_weight');
});
