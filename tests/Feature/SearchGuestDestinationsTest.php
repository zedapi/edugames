<?php

use App\Models\SearchDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * A public search surface cannot branch on the viewer: one document and one suggestion list
 * are served to everyone, so the URL they carry is the one an anonymous visitor can open.
 * The games hub's quiz entry declares `guest_route_name` for exactly that reason. Creating a
 * material needs an account, so the material builders are a funnel and are excepted.
 */
uses(RefreshDatabase::class);

function guestReachablePaths(array $urls): array
{
    return collect($urls)
        ->map(fn (string $url): string => (string) parse_url(html_entity_decode($url), PHP_URL_PATH))
        ->filter(fn (string $path): bool => str_starts_with($path, '/uz/'))
        ->unique()
        ->values()
        ->all();
}

it('publishes no public search document that refuses an anonymous visitor', function () {
    app(\App\Services\Search\SearchDocumentIndexer::class)->indexStaticDocuments();

    $urls = SearchDocument::query()
        ->where('visibility', SearchDocument::VISIBILITY_PUBLIC)
        ->where('locale', 'uz')
        ->pluck('url')
        ->all();

    $paths = guestReachablePaths($urls);

    expect($paths)->not->toBeEmpty();

    foreach ($paths as $path) {
        expect($this->get($path)->getStatusCode())
            ->toBe(200, $path.' is a public search document but does not answer 200 to a guest');
    }
});

it('suggests no search destination that refuses an anonymous visitor', function () {
    $payload = $this->getJson('/api/search?locale=uz&q='.str_repeat('z', 24))->assertOk()->json();

    $paths = collect(guestReachablePaths(array_column((array) ($payload['suggestions'] ?? []), 'url')))
        ->reject(fn (string $path): bool => str_starts_with($path, '/uz/materials'))
        ->values()
        ->all();

    expect($paths)->not->toBeEmpty();

    foreach ($paths as $path) {
        expect($this->get($path)->getStatusCode())
            ->toBe(200, $path.' is suggested by search but does not answer 200 to a guest');
    }
});

it('offers the header search the guest route for a game whose own page refuses a guest', function () {
    $html = view('components.header.global-search', ['id' => 'guest-destination-test'])->render();

    $decoded = str_replace('\\', '', str_replace('\u0022', '"', $html));

    preg_match_all('#"url":"([^"]+)"#', $decoded, $matches);

    $paths = collect($matches[1])
        ->filter(fn (string $path): bool => str_contains($path, 'online-quiz'))
        ->values();

    expect($paths)->toHaveCount(1)
        ->and($paths->first())->toEndWith('/games/online-quiz/live');
});
