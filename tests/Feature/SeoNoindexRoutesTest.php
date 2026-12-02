<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\Localization;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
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

it('keeps only the page number in the canonical of a paginated listing', function (): void {
    $this->get('/uz/blog?page=2&sort=popular')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/blog?page=2">', false);

    $this->get('/uz/blog')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/blog">', false);

    $this->get('/uz/videos?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/videos?page=2">', false);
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

it('carries the page number into every hreflang alternate of a paginated listing', function (): void {
    $this->get('/uz/blog?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/blog?page=2">', false)
        ->assertSee('hreflang="ru" href="http://localhost/ru/blog?page=2"', false)
        ->assertSee('hreflang="x-default" href="http://localhost/uz/blog?page=2"', false);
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
