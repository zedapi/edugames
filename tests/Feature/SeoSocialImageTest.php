<?php

use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('gives a marketing page the configured social image, absolutised to the public origin', function (): void {
    config(['app.public_url' => 'https://edugames.uz']);
    $this->seed(PlansSeeder::class);

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertSee('<meta property="og:image" content="https://edugames.uz/images/social/og-default-20261202.png">', false)
        ->assertSee('<meta name="twitter:image" content="https://edugames.uz/images/social/og-default-20261202.png">', false);
});

it('emits no social image when none is configured', function (): void {
    config(['app.public_url' => 'https://edugames.uz', 'edugames.seo.social_image' => '']);
    $this->seed(PlansSeeder::class);

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertDontSee('og:image', false)
        ->assertDontSee('twitter:image', false);
});

it('keeps a page-provided image ahead of the configured default', function (): void {
    config(['app.public_url' => 'https://edugames.uz']);

    view()->share('seo', ['image' => 'https://cdn.edugames.uz/f/cover.webp']);

    $this->get('/uz/about')
        ->assertOk()
        ->assertSee('<meta property="og:image" content="https://cdn.edugames.uz/f/cover.webp">', false)
        ->assertDontSee('images/social/og-default-20261202.png', false);
});

it('describes the four shared-description pages in their own words, per locale', function (): void {
    $this->seed(PlansSeeder::class);

    $seen = [];

    foreach (['about', 'contact', 'videos', 'materials/public'] as $page) {
        $perLocale = [];

        foreach (['uz', 'en'] as $locale) {
            $description = descriptionOf($this->get("/{$locale}/{$page}")->assertOk()->getContent());
            $default = (string) __('seo.pages.default.description', [], $locale);

            expect($description)->not->toBe('')
                ->and($description)->not->toBe($default)
                ->and($seen)->not->toContain($description);

            $seen[] = $description;
            $perLocale[$locale] = $description;
        }

        expect($perLocale['uz'])->not->toBe($perLocale['en']);
    }
});

function descriptionOf(string $html): string
{
    preg_match('/<meta name="description" content="([^"]*)">/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}
