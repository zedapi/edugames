<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\Support\ContentHasher;
use App\Services\Games\TugOfWarDemoCatalog;
use App\Support\Localization;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['edugames.seo.index' => true]);
});

/**
 * @return list<array<string, mixed>>
 */
function demoPageJsonLd(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

    return array_map(
        static fn (string $block): array => json_decode($block, true, 512, JSON_THROW_ON_ERROR),
        $matches[1],
    );
}

function demoPageHead(string $html): string
{
    return substr($html, 0, (int) strpos($html, '</head>'));
}

it('names the canonical address in the node, not the request host or its query', function (): void {
    config(['app.public_url' => 'https://edugames.example']);

    $html = (string) $this->get('http://stray-host.example/uz/games/tug-of-war/en?utm_source=x')->assertOk()->getContent();

    expect($html)->toContain('<link rel="canonical" href="https://edugames.example/uz/games/tug-of-war/en">')
        ->and(array_column(demoPageJsonLd($html), 'url'))->toBe(['https://edugames.example/uz/games/tug-of-war/en']);
});

it('describes every demo in every language with one game node', function (string $locale): void {
    $demos = app(TugOfWarDemoCatalog::class)->catalog($locale);

    expect($demos)->not->toBeEmpty();

    foreach ($demos as $demo) {
        $url = url('/'.$locale.'/games/tug-of-war/'.$demo['slug']);
        $html = $this->get($url)->assertOk()->getContent();
        $head = demoPageHead($html);
        $name = __('games.tug_of_war_title', ['title' => $demo['title']], $locale);

        expect(demoPageJsonLd($html))->toBe([[
            '@context' => 'https://schema.org',
            '@type' => 'Game',
            'name' => $name,
            'description' => $demo['description'],
            'url' => $url,
            'publisher' => ['@type' => 'Organization', 'name' => 'EduGames.uz'],
            'inLanguage' => strtolower($demo['language']),
        ]], $url)
            ->and(substr_count($head, '<title'))->toBe(1)
            ->and($head)->toContain('>'.e($name).' - EduGames.uz</title>')
            ->and(substr_count($head, 'rel="canonical"'))->toBe(1)
            ->and($head)->toContain('<link rel="canonical" href="'.$url.'">')
            ->and(substr_count($head, 'hreflang="'))->toBe(count(Localization::enabledLocales()) + 1);

        if (preg_match('/<ol class="demo-about__list" lang="([^"]+)">/', $html, $list) === 1) {
            expect($list[1])->toBe(strtolower($demo['language']), $url);
        }
    }
})->with(['uz', 'ru', 'en', 'de', 'es']);

it('names the language of the questions, not of the page around them', function (string $path, string $name, string $language): void {
    $nodes = demoPageJsonLd($this->get($path)->assertOk()->getContent());

    expect($nodes)->toHaveCount(1)
        ->and($nodes[0]['name'])->toBe($name)
        ->and($nodes[0]['url'])->toBe(url($path))
        ->and($nodes[0]['inLanguage'])->toBe($language);
})->with([
    ['/uz/games/tug-of-war/en', 'Arqon tortish: Ingliz tili', 'en'],
    ['/en/games/tug-of-war/uz', 'Tug of War: Uzbek Language', 'uz'],
    ['/uz/games/tug-of-war/uz', 'Arqon tortish: Ona tili', 'uz'],
    ['/uz/games/tug-of-war/math', 'Arqon tortish: Matematika', 'uz'],
    ['/de/games/tug-of-war/math', 'Tauziehen: Mathematik', 'de'],
]);

it('stays one parseable node when the texts carry quotes and markup', function (): void {
    $title = 'A "b" \'c\' </script><script>alert(1)</script> & d';
    $description = '<!-- "e" --> </title> \\ f';

    $this->app->instance(TugOfWarDemoCatalog::class, new class(app(ContentHasher::class), $title, $description) extends TugOfWarDemoCatalog
    {
        public function __construct(ContentHasher $hasher, private readonly string $title, private readonly string $description)
        {
            parent::__construct($hasher);
        }

        public function demo(string $slug, ?string $locale = null): ?array
        {
            return ['title' => $this->title, 'description' => $this->description] + (array) parent::demo($slug, $locale);
        }
    });

    $html = $this->get('/uz/games/tug-of-war/en')->assertOk()->getContent();
    $nodes = demoPageJsonLd($html);

    expect($nodes)->toHaveCount(1)
        ->and($nodes[0]['name'])->toBe('Arqon tortish: '.$title)
        ->and($nodes[0]['description'])->toBe($description)
        ->and($html)->not->toContain('<script>alert(1)');
});

it('answers an alias with 301 and no node', function (): void {
    foreach (app(TugOfWarDemoCatalog::class)->catalog('uz') as $demo) {
        foreach (array_diff($demo['aliases'], [$demo['slug']]) as $alias) {
            $response = $this->get('/uz/games/tug-of-war/'.$alias);

            $response->assertStatus(301)->assertRedirect('/uz/games/tug-of-war/'.$demo['slug']);
            expect($response->getContent())->not->toContain('ld+json');
        }
    }

    $this->get('/uz/games/tug-of-war/ingliz-tili')->assertStatus(301)->assertRedirect('/uz/games/tug-of-war/en');
});

it('prints no node on a host that is not indexed', function (): void {
    config(['edugames.seo.index' => false]);

    $response = $this->get('/uz/games/tug-of-war/en')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

    expect(demoPageJsonLd($response->getContent()))->toBe([]);
});

it('adds nothing to a set page, to a set on the same board, or to a free game', function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');

    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR, ['title' => 'Kasrlar']);
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC, 'status' => 'published'])->save();
    auth()->logout();

    $types = fn (string $path): array => array_column(demoPageJsonLd($this->get($path)->assertOk()->getContent()), '@type');

    expect($types('/uz/games/'.$set->uuid))->toBe(['Game', 'BreadcrumbList'])
        ->and($types('/uz/games/tug-of-war/'.$set->uuid))->toBe([]);

    foreach (['colors', 'flags', 'memory', 'mental-arithmetic'] as $game) {
        expect($types('/uz/games/'.$game))->toBe(['Game', 'BreadcrumbList'], $game);
    }
});
