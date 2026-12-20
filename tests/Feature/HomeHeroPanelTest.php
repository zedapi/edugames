<?php

use App\Models\EducationSubject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');
});

it('opens the demo of the subject the chip row has selected', function (): void {
    $chemistry = EducationSubject::query()->where('slug', 'kimyo')->firstOrFail();

    $html = (string) $this->get('/uz?subject='.$chemistry->getKey())->assertOk()->getContent();

    $hero = heroMarkup($html);

    expect($hero)->toContain(route('games.tug-of-war.demo.play', ['locale' => 'uz', 'slug' => 'chemistry']))
        ->and($hero)->not->toContain(route('games.tug-of-war.demo.play', ['locale' => 'uz', 'slug' => 'math']));
});

it('opens a fixed demo when no subject is selected', function (): void {
    $hero = heroMarkup((string) $this->get('/uz')->assertOk()->getContent());

    expect($hero)->toContain(route('games.tug-of-war.demo.play', ['locale' => 'uz', 'slug' => 'math']));
});

it('offers a guest a panel a guest can open', function (): void {
    $html = (string) $this->get('/uz')->assertOk()->getContent();

    preg_match_all('/href="([^"]+)"/', heroMarkup($html), $matches);

    $paths = collect($matches[1])
        ->map(fn (string $url): string => (string) parse_url(html_entity_decode($url), PHP_URL_PATH))
        ->filter(fn (string $path): bool => str_contains($path, '/games/'))
        ->unique()
        ->values();

    expect($paths)->not->toBeEmpty();

    foreach ($paths as $path) {
        $this->get($path)->assertOk();
    }
});

it('preloads the panel image it makes the largest paint, with its intrinsic box', function (): void {
    $html = (string) $this->get('/uz')->assertOk()->getContent();

    preg_match('/<link rel="preload" as="image"[^>]*>/', $html, $preload);

    expect($preload)->not->toBeEmpty()
        ->and($preload[0])->toContain('fetchpriority="high"');

    preg_match('/href="([^"]+)"/', $preload[0], $href);

    expect($href)->not->toBeEmpty();

    $hero = heroMarkup($html);

    preg_match('/<img[^>]*fetchpriority="high"[^>]*>/', $hero, $img);

    expect($img)->not->toBeEmpty()
        ->and($img[0])->toContain('src="'.$href[1].'"')
        ->and($img[0])->toMatch('/width="\d+"/')
        ->and($img[0])->toMatch('/height="\d+"/');
});

function heroMarkup(string $html): string
{
    preg_match('/<section aria-labelledby="home-hero-title".*?<\/section>/s', $html, $matches);

    expect($matches)->not->toBeEmpty();

    return $matches[0];
}
