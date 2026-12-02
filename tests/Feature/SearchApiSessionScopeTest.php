<?php

use App\Models\SavedItem;
use App\Models\SearchDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function ownerVisibleMaterial(User $owner, string $title): SavedItem
{
    return SavedItem::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'item_type' => 'topic',
        'title' => $title,
        'visibility' => SavedItem::VISIBILITY_PRIVATE,
        'status' => SavedItem::STATUS_PUBLISHED,
        'payload' => ['data' => ['tasks' => [['text' => 'Bir misol']]]],
        'metadata' => [],
        'published_at' => now(),
    ]);
}

// The defect this pins is invisible to actingAs(): the test client sets the guard
// directly, so only the middleware stack shows whether a real browser session would
// have been read at all.
it('serves the header search endpoint from the session-backed stack', function (): void {
    $route = Route::getRoutes()->getByName('api.search');

    $middleware = collect($route->gatherMiddleware())
        ->flatMap(fn (string $entry): array => Route::getMiddlewareGroups()[$entry] ?? [$entry])
        ->all();

    expect($route)->not->toBeNull()
        ->and($middleware)->toContain(StartSession::class);
});

it('returns the caller their own private material through the header search endpoint', function (): void {
    $owner = User::factory()->create();
    $item = ownerVisibleMaterial($owner, 'Maxfiy geometriya mashqi');

    expect(SearchDocument::query()
        ->where('searchable_type', 'saved_item')
        ->where('searchable_id', $item->getKey())
        ->value('visibility'))->toBe('owner');

    $titles = collect($this->actingAs($owner)
        ->getJson('/api/search?q=geometriya')
        ->assertOk()
        ->json('results'))
        ->pluck('title');

    expect($titles)->toContain('Maxfiy geometriya mashqi');
});

it('withholds the same material from a guest', function (): void {
    $owner = User::factory()->create();
    ownerVisibleMaterial($owner, 'Maxfiy geometriya mashqi');

    $titles = collect($this->getJson('/api/search?q=geometriya')
        ->assertOk()
        ->json('results'))
        ->pluck('title');

    expect($titles)->not->toContain('Maxfiy geometriya mashqi');
});
