<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Models\VideoLesson;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('includes free games and public dynamic content in the sitemap', function () {
    $owner = User::factory()->create();
    $uuid = (string) Str::uuid();

    ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => $uuid,
        'owner_id' => $owner->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Public set',
        'slug' => 'public-set',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'items_count' => 0,
    ]);

    VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'creator_id' => $owner->getKey(),
        'locale' => 'uz',
        'title' => 'Flags basics',
        'slug' => 'flags-basics',
        'description' => 'Flags lesson',
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 1,
        'is_published' => true,
        'published_at' => now()->subMinute(),
    ]);

    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertHeader('content-type', 'application/xml')
        ->assertSee('/uz/games/flags', false)
        ->assertSee('/uz/videos/flags-basics', false)
        ->assertSee('/uz/games/'.$uuid, false);
});

it('builds every loc from the configured origin even under a foreign host header', function () {
    config(['app.public_url' => 'https://edugames.uz']);

    $this->get('http://evil.example/sitemap.xml')
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=1800, public')
        ->assertSee('https://edugames.uz/uz/about', false)
        ->assertSee('https://edugames.uz/uz/contact', false)
        ->assertSee('https://edugames.uz/uz/materials/public', false)
        ->assertDontSee('evil.example', false);
});

// Regression: only sets the play gate will actually serve belong in the sitemap.
// canView() requires status=published, so a draft public set must not be
// advertised to crawlers as a URL that then answers 403.
it('excludes public sets that are not published from the sitemap', function () {
    $owner = User::factory()->create();
    $draftUuid = (string) Str::uuid();

    ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => $draftUuid,
        'owner_id' => $owner->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Draft set',
        'slug' => 'draft-set',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'draft',
        'items_count' => 0,
    ]);

    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertDontSee('/uz/games/'.$draftUuid, false);
});

/*
 * QA-07: the sitemap advertised `/games/online-quiz` in five locales and the hub sends a guest to
 * login — a crawler is a guest. The rule, not the one URL: a `loc` this file publishes is a page an
 * anonymous visitor can actually read.
 */
it('publishes no loc that refuses an anonymous visitor', function () {
    $body = $this->get('/sitemap.xml')->assertOk()->getContent();

    preg_match_all('#<loc>([^<]+)</loc>#', $body, $matches);

    $paths = collect($matches[1])
        ->map(fn (string $loc): string => (string) parse_url(html_entity_decode($loc), PHP_URL_PATH))
        ->filter(fn (string $path): bool => str_starts_with($path, '/uz/'))
        ->unique()
        ->values();

    expect($paths)->not->toBeEmpty();

    foreach ($paths as $path) {
        expect($this->get($path)->getStatusCode())->toBe(200, $path.' is in the sitemap but does not answer 200 to a guest');
    }
});
