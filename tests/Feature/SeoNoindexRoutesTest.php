<?php

use App\Models\BlogPost;
use App\Models\SavedItem;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use App\Services\Materials\SavedMaterialService;
use App\Support\Localization;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

it('marks the per-set tug-of-war question feed noindex for a guest when indexing is on', function (): void {
    config(['edugames.seo.index' => true]);
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();

    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
    ])->save();
    auth()->logout();

    $this->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
});

it('marks the baraban question feed and the jeopardy board noindex for a guest when indexing is on', function (): void {
    config(['edugames.seo.index' => true]);
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();

    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_BARABAN);
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
    ])->save();
    auth()->logout();

    $this->getJson('/uz/games/baraban/'.$set->uuid.'/questions')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

    $this->getJson('/uz/games/jeopardy/'.$set->uuid.'/board')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
});

it('answers one robots value on a set page and on every game the set opens as', function (string $gameKey, array $playableAs, bool $indexed, string $ownTag, string $layoutTag): void {
    config(['edugames.seo.index' => true, 'edugames.seo.robots' => 'index, follow, max-snippet:160']);
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();

    $set = GameSetFactory::create(User::factory()->create(), $gameKey, ['visibility' => GameContentService::VISIBILITY_PUBLIC]);

    if (! $indexed) {
        $set->forceFill(['config' => [...(array) $set->config, 'official_indexed' => false]])->save();
        $set->refresh();
    }

    auth()->logout();

    expect(array_column(app(GameProjectionService::class)->playableGames($set), 'game_key'))->toEqualCanonicalizing($playableAs);

    $expected = ['/uz/games/'.$set->uuid => [$layoutTag]];

    foreach ($playableAs as $game) {
        $expected['/uz/games/'.str_replace('_', '-', $game).'/'.$set->uuid] = [in_array($game, ['grouping', 'tickets'], true) ? $layoutTag : $ownTag];
    }

    $served = [];

    foreach (array_keys($expected) as $path) {
        $html = $this->get($path)->assertOk()->getContent();
        preg_match_all('/<meta name="robots" content="([^"]*)">/', $html, $tags);
        $served[$path] = $tags[1];
    }

    expect($served)->toBe($expected);
})->with([
    'true or false' => ['true_false', ['true_false', 'tug_of_war', 'baraban', 'jeopardy', 'grouping', 'tickets']],
    'jeopardy' => ['jeopardy', ['jeopardy', 'tug_of_war', 'baraban', 'match_pairs', 'true_false', 'grouping', 'tickets']],
    'odd one out' => ['odd_one_out', ['odd_one_out']],
])->with([
    'not indexed' => [false, 'noindex, nofollow', 'noindex, nofollow'],
    'ordinary' => [true, 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1', 'index, follow, max-snippet:160'],
]);

it('answers noindex to the owner who opens a private set', function (string $gameKey, array $games): void {
    config(['edugames.seo.index' => true]);
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();

    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, $gameKey, ['visibility' => GameContentService::VISIBILITY_PRIVATE]);

    expect($set->visibility)->toBe('private')
        ->and($set->config)->not->toHaveKey('official_indexed');

    $served = [];

    foreach ($games as $game) {
        $html = $this->actingAs($owner)->get('/uz/games/'.$game.'/'.$set->uuid)->assertOk()->getContent();
        preg_match_all('/<meta name="robots" content="([^"]*)">/', $html, $tags);
        $served[$game] = $tags[1];
    }

    expect($served)->toBe(array_fill_keys($games, ['noindex, nofollow']));
})->with([
    'jeopardy' => ['jeopardy', ['jeopardy', 'tug-of-war', 'baraban', 'match-pairs', 'true-false']],
    'odd one out' => ['odd_one_out', ['odd-one-out']],
]);

it('keeps a tug-of-war demo page indexable', function (): void {
    config(['edugames.seo.index' => true]);

    $html = $this->get('/uz/games/tug-of-war/chemistry')->assertOk()->getContent();
    preg_match_all('/<meta name="robots" content="([^"]*)">/', $html, $tags);

    expect($tags[1])->toHaveCount(1)
        ->and($tags[1][0])->toStartWith('index, follow');
});

it('marks a refused or missing page noindex even when indexing is on', function (): void {
    config(['edugames.seo.index' => true]);

    $this->get('/uz/no-such-page-for-this-case')
        ->assertNotFound()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
});

it('marks the public materials panel fragment noindex', function (): void {
    config(['edugames.seo.index' => true]);

    $this->get('/uz/materials/public?panel=1')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

    $response = $this->get('/uz/materials/public')->assertOk();

    expect($response->headers->has('X-Robots-Tag'))->toBeFalse();
});

it('keeps only the page number in the canonical of a paginated listing', function (): void {
    seedBlogPosts(12);

    $this->get('/uz/blog?page=2&sort=popular')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/blog?page=2">', false);

    $this->get('/uz/blog')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/blog">', false);
});

it('keeps a page number out of the canonical of a route that does not paginate', function (): void {
    $this->get('/uz/about?page=7')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/about">', false)
        ->assertSee('hreflang="ru" href="http://localhost/ru/about"', false)
        ->assertSee('hreflang="x-default" href="http://localhost/uz/about"', false);
});

it('redirects a listing page past the last page instead of serving an indexable empty one', function (): void {
    seedBlogPosts(12);

    $this->get('/uz/blog?page=99')
        ->assertRedirect('http://localhost/uz/blog?page=2');
});

it('gives a paginated game hub its own canonical instead of page one', function (): void {
    config(['edugames.seo.index' => true, 'games.hub_per_page' => 1]);
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();

    $owner = User::factory()->create();

    foreach (range(1, 2) as $index) {
        GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR)
            ->forceFill([
                'visibility' => GameContentService::VISIBILITY_PUBLIC,
                'status' => 'published',
            ])->save();
    }

    auth()->logout();

    $this->get('/uz/games/tug-of-war?tab=public&public_page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/games/tug-of-war?public_page=2">', false);
});

it('redirects a game hub past the last page on both paginator names', function (string $pageName): void {
    config(['edugames.seo.index' => true, 'games.hub_per_page' => 1]);
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();

    $owner = User::factory()->create();

    foreach (range(1, 2) as $index) {
        GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR)
            ->forceFill([
                'visibility' => GameContentService::VISIBILITY_PUBLIC,
                'status' => 'published',
            ])->save();
    }

    $tab = $pageName === 'me_page' ? 'me' : 'public';

    $location = (string) $this->actingAs($owner)
        ->get("/uz/games/tug-of-war?tab={$tab}&grade=&{$pageName}=99")
        ->assertStatus(302)
        ->assertRedirectContains($pageName.'=2')
        ->headers->get('Location');

    expect(str_contains($location, 'tab=me'))->toBe($tab === 'me')
        ->and($location)->not->toContain('tab=public');
})->with(['public_page', 'me_page']);

it('keeps an empty video index out of the sitemap and out of the index', function (): void {
    config(['edugames.seo.index' => true]);
    Cache::flush();

    $this->get('/uz/videos')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex, follow">', false);

    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertDontSee('<loc>http://localhost/uz/videos</loc>', false);
});

it('advertises an og locale alternate only for a locale the page is translated in', function (): void {
    $this->get('/uz/about')
        ->assertOk()
        ->assertSee('<meta property="og:locale:alternate" content="ru_RU">', false);

    seedBlogPosts(1);
    $post = \App\Models\BlogPost::query()->firstOrFail();

    $response = $this->get('/uz/blog/'.$post->slug)->assertOk();

    expect(substr_count($response->getContent(), 'og:locale:alternate'))->toBe(0);
});

it('publishes the enabled locale codes as the WebSite inLanguage list', function (): void {
    $this->seed(PlansSeeder::class);

    $this->get('/uz')
        ->assertOk()
        ->assertSee('"inLanguage":'.json_encode(Localization::enabledLocales()), false);
});

it('marks the legal archive pages noindex while the live documents stay indexable', function (): void {
    config(['edugames.seo.index' => true]);
    publishLegalArchive();
    $version = \App\Support\LegalDocuments::version('cookies');

    $this->get('/uz/legal/cookies/archive')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

    $this->get('/uz/legal/cookies/archive/'.$version)
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

    $this->get('/uz/cookies')
        ->assertOk()
        ->assertHeaderMissing('X-Robots-Tag');
});

it('carries the page number into every hreflang alternate of a listing that is the same in every language', function (): void {
    $author = User::factory()->create();

    foreach (range(1, SavedMaterialService::PAGE_SIZE + 1) as $number) {
        SavedItem::query()->create([
            'user_id' => $author->getKey(),
            'item_type' => 'crossword',
            'visibility' => 'public',
            'status' => 'published',
            'title' => 'Krossvord '.$number,
            'payload' => ['version' => 3, 'data' => ['grid' => ['width' => 1, 'height' => 1, 'cells' => [['A']], 'words' => []], 'metadata' => ['topic' => 'Cars']]],
            'metadata' => ['topic' => 'Cars'],
        ]);
    }

    $this->get('/uz/materials/public?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/materials/public?page=2">', false)
        ->assertSee('hreflang="ru" href="http://localhost/ru/materials/public?page=2"', false)
        ->assertSee('hreflang="x-default" href="http://localhost/uz/materials/public?page=2"', false);

    $this->get('/ru/materials/public?page=2')->assertOk();
});

it('pins the canonical and the alternates to the configured origin under a foreign host header', function (): void {
    config(['app.public_url' => 'https://edugames.uz']);
    $this->seed(PlansSeeder::class);

    $this->get('http://evil.example/uz/pricing')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="https://edugames.uz/uz/pricing">', false)
        ->assertSee('hreflang="en" href="https://edugames.uz/en/pricing"', false)
        ->assertSee('hreflang="x-default" href="https://edugames.uz/uz/pricing"', false)
        ->assertDontSee('rel="canonical" href="http://evil.example', false)
        ->assertDontSee('hreflang="en" href="http://evil.example', false);
});

function seedBlogPosts(int $count): void
{
    $author = User::factory()->create();

    foreach (range(1, $count) as $index) {
        BlogPost::query()->create([
            'public_id' => (string) Str::ulid(),
            'translation_key' => (string) Str::ulid(),
            'author_id' => $author->getKey(),
            'category_id' => null,
            'locale' => 'uz',
            'title' => 'Seed post '.$index,
            'slug' => 'seed-post-'.$index.'-'.Str::lower((string) Str::ulid()),
            'excerpt' => 'Seed excerpt',
            'content' => '<p>Seed content</p>',
            'cover_image_media_id' => null,
            'views_count' => 0,
            'is_featured' => false,
            'is_published' => true,
            'published_at' => now()->subMinutes($index),
            'meta_title' => null,
            'meta_description' => null,
            'reading_time_minutes' => 1,
        ]);
    }
}
