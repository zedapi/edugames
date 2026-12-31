<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Models\VideoLesson;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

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
        // a listed, guest-playable game belongs in the sitemap like the others
        ->assertSee('/uz/games/speed-reading', false)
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

it('leaves a set that is not indexed out of the sitemap and keeps every other public set', function () {
    $owner = User::factory()->create();
    $configs = [
        'hidden' => ['game_key' => GameContentService::GAME_TRUE_FALSE, 'official_indexed' => false],
        'indexed' => ['game_key' => GameContentService::GAME_TRUE_FALSE, 'official_indexed' => true],
        'unflagged' => ['game_key' => GameContentService::GAME_JEOPARDY],
        'unconfigured' => null,
    ];
    $uuids = [];

    foreach ($configs as $name => $config) {
        $uuids[$name] = (string) Str::uuid();

        ContentSet::query()->create([
            'public_id' => (string) Str::ulid(),
            'uuid' => $uuids[$name],
            'owner_id' => $owner->getKey(),
            'type' => GameContentService::SET_TYPE,
            'title' => 'Set '.$name,
            'slug' => 'set-'.$name,
            'language' => 'uz',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'status' => 'published',
            'items_count' => 0,
            'config' => $config,
        ]);
    }

    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertDontSee($uuids['hidden'], false)
        ->assertSee('/uz/games/'.$uuids['indexed'], false)
        ->assertSee('/uz/games/'.$uuids['unflagged'], false)
        ->assertSee('/uz/games/'.$uuids['unconfigured'], false);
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

it('dates a legal page from its published version and a game hub from its newest public set', function () {
    config(['app.public_url' => 'https://edugames.uz', 'legal.versions.offer' => '2026-10-12']);

    $owner = User::factory()->create();

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Hub set',
        'slug' => 'hub-set',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'items_count' => 0,
        'config' => ['game_key' => GameContentService::GAME_JEOPARDY],
    ]);

    ContentSet::query()->whereKey($set->getKey())->toBase()->update(['updated_at' => '2026-11-20 10:00:00']);

    $xml = $this->get('/sitemap.xml')->assertOk()->getContent();

    $lastmodOf = function (string $loc) use ($xml): string {
        preg_match('#<url><loc>'.preg_quote($loc, '#').'</loc><lastmod>([^<]+)</lastmod></url>#', $xml, $matches);

        return $matches[1] ?? '';
    };

    expect($lastmodOf('https://edugames.uz/uz/public-offer'))->toStartWith('2026-10-12')
        ->and($lastmodOf('https://edugames.uz/en/public-offer'))->toStartWith('2026-10-12')
        ->and($lastmodOf('https://edugames.uz/uz/games/jeopardy'))->toStartWith('2026-11-20')
        ->and($lastmodOf('https://edugames.uz/uz/games/baraban'))->toBe('')
        ->and($lastmodOf('https://edugames.uz/uz/about'))->toBe('');
});

it('dates a hub from a set that only lists the game among its supported ones', function () {
    config(['app.public_url' => 'https://edugames.uz']);

    $owner = User::factory()->create();

    $supported = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Supported set',
        'slug' => 'supported-set',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'items_count' => 0,
        'config' => ['game_key' => GameContentService::GAME_BARABAN, 'supported_games' => [GameContentService::GAME_TICKETS]],
    ]);

    $legacy = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Legacy set',
        'slug' => 'legacy-set',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'items_count' => 0,
        'config' => ['subject_fallback' => 'other'],
    ]);

    ContentSet::query()->whereKey($supported->getKey())->toBase()->update(['updated_at' => '2026-11-18 09:00:00']);
    ContentSet::query()->whereKey($legacy->getKey())->toBase()->update(['updated_at' => '2026-11-19 09:00:00']);

    $xml = $this->get('/sitemap.xml')->assertOk()->getContent();

    expect($xml)->toContain('<loc>https://edugames.uz/uz/games/tickets</loc><lastmod>2026-11-18')
        ->and($xml)->toContain('<loc>https://edugames.uz/uz/games/tug-of-war</loc><lastmod>2026-11-19');
});

it('keeps the sitemap answering when a legal version is not a date', function (string $version) {
    config(['app.public_url' => 'https://edugames.uz', 'legal.versions.offer' => $version]);

    $xml = $this->get('/sitemap.xml')->assertOk()->getContent();

    expect($xml)->toContain('<loc>https://edugames.uz/uz/public-offer</loc></url>')
        ->and($xml)->not->toContain('https://edugames.uz/uz/public-offer</loc><lastmod>');
})->with(['draft', '2026-13-45']);

it('keeps the sitemap answering when a legal version is not even a string', function () {
    // A config value is edited by hand; a list or a null there must not take the sitemap down.
    config(['app.public_url' => 'https://edugames.uz', 'legal.versions.offer' => ['2026-10-12']]);

    $xml = $this->get('/sitemap.xml')->assertOk()->getContent();

    expect($xml)->toContain('<loc>https://edugames.uz/uz/public-offer</loc></url>')
        ->and($xml)->not->toContain('https://edugames.uz/uz/public-offer</loc><lastmod>');
});

it('lists the entry page of the online tug of war and none of its room addresses', function () {
    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertSee('/uz/games/online</loc>', false)
        ->assertDontSee('/games/online/new', false)
        ->assertDontSee('/games/online/invite', false)
        ->assertDontSee('/games/online/watch', false);
});

it('follows a publication change at once instead of waiting out the cached sitemap', function (): void {
    Storage::fake('local');
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    $toggle = fn (string $visibility) => $this->actingAs($owner)
        ->patchJson(route('games.visibility.update', ['locale' => 'uz', 'contentSet' => $set]), ['visibility' => $visibility])
        ->assertOk();

    $this->get('/sitemap.xml')->assertOk()->assertSee('/uz/games/'.$set->uuid, false);

    $toggle(GameContentService::VISIBILITY_PRIVATE);
    $this->get('/sitemap.xml')->assertOk()->assertDontSee('/uz/games/'.$set->uuid, false);

    $toggle(GameContentService::VISIBILITY_PUBLIC);
    $this->get('/sitemap.xml')->assertOk()->assertSee('/uz/games/'.$set->uuid, false);
});

it('keeps the cached sitemap while only a private set changes', function (): void {
    Storage::fake('local');
    $owner = User::factory()->create();
    $public = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);

    $this->get('/sitemap.xml')->assertOk()->assertSee('/uz/games/'.$public->uuid, false);

    ContentSet::query()->whereKey($public->getKey())->update(['visibility' => GameContentService::VISIBILITY_PRIVATE]);
    $private = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $this->actingAs($owner)->delete('/uz/games/'.$private->uuid)->assertRedirect();

    $this->get('/sitemap.xml')->assertOk()->assertSee('/uz/games/'.$public->uuid, false);
});
