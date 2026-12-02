<?php

use App\Services\Games\TugOfWarDemoCatalog;
use App\Support\DemoImage;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function demoImageTags(string $html): array
{
    preg_match_all('/<img\b[^>]*tug-of-war-demo[^>]*>/i', $html, $matches);

    return $matches[0];
}

it('resolves every demo thumbnail to a resized local WebP when no CDN map is configured', function (): void {
    config(['edugames.games.tug_of_war.demo_images' => []]);

    $catalog = app(TugOfWarDemoCatalog::class)->catalog('uz');

    expect($catalog)->not->toBeEmpty();

    foreach ($catalog as $entry) {
        $image = DemoImage::for($entry);
        $path = (string) parse_url((string) $image['src'], PHP_URL_PATH);

        expect($image['src'])->toEndWith('.webp')
            ->and(is_file(public_path(ltrim($path, '/'))))->toBeTrue()
            ->and($image['srcset'])->toContain(' 800w')
            ->and($image['srcset'])->toContain('-1280.webp 1280w')
            ->and($image['width'])->toBe(1280)
            ->and($image['height'])->toBe(720);
    }
});

it('serves the CDN variants only when both stored URLs pass the CDN sanitizer', function (): void {
    $entry = app(TugOfWarDemoCatalog::class)->catalog('uz')[0];
    $small = 'https://cdn.edugames.uz/f/00000000-0000-4000-8000-000000000001_small.webp';
    $medium = 'https://cdn.edugames.uz/f/00000000-0000-4000-8000-000000000001.webp';

    config(['edugames.games.tug_of_war.demo_images' => [$entry['slug'] => ['small' => $small, 'medium' => $medium]]]);

    expect(DemoImage::for($entry))
        ->src->toBe($small)
        ->srcset->toBe($small.' 640w, '.$medium.' 1280w');

    foreach ([
        'off-host small' => ['small' => 'https://evil.example/f/x.webp', 'medium' => $medium],
        'off-host medium' => ['small' => $small, 'medium' => 'https://evil.example/f/x.webp'],
        'injected candidate' => ['small' => $small, 'medium' => $medium.', https://cdn.edugames.uz/f/other.webp 9999w'],
    ] as $case => $urls) {
        config(['edugames.games.tug_of_war.demo_images' => [$entry['slug'] => $urls]]);

        expect(DemoImage::for($entry)['src'], $case)->toEndWith('.webp')
            ->not->toContain('evil.example')
            ->not->toStartWith('https://cdn.edugames.uz');
    }
});

it('gives each view the sizes hint of its own grid', function (): void {
    $entry = app(TugOfWarDemoCatalog::class)->catalog('uz')[0];

    expect(DemoImage::for($entry, DemoImage::HOME_SIZES)['sizes'])->toBe(DemoImage::HOME_SIZES)
        ->and(DemoImage::for($entry)['sizes'])->toBe(DemoImage::HUB_SIZES);
});

it('falls back to the original file when no WebP sits next to it', function (): void {
    expect(DemoImage::for(['slug' => 'missing', 'image' => 'images/games/tug-of-war-demo/no-such-file.png']))
        ->src->toEndWith('images/games/tug-of-war-demo/no-such-file.png')
        ->srcset->toBe('');

    expect(DemoImage::for(['slug' => 'blank', 'image' => '']))->toBeNull();
});

it('renders no full-size PNG thumbnail on the home page and the tug hub', function (string $url): void {
    config(['edugames.games.tug_of_war.demo_images' => []]);

    $html = $this->get($url)->assertOk()->getContent();
    $tags = demoImageTags($html);

    expect($html)->not->toContain('-textless.png')
        ->and($tags)->not->toBeEmpty();

    foreach ($tags as $tag) {
        expect($tag)->toContain('srcset="')
            ->toContain('width="1280"')
            ->toContain('height="720"');
    }
})->with([
    'home uz' => '/uz',
    'home ru' => '/ru',
    'home en' => '/en',
    'tug hub' => '/uz/games/tug-of-war',
]);
