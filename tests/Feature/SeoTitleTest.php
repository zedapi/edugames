<?php

use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\get;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PlansSeeder::class);
});

/*
 * Regression: the SEO partial must fall back to the page-provided $title when a
 * route has no curated seo.pages entry. Previously the generic default entry
 * shadowed $title, so notifications/materials/videos/etc. all rendered the same
 * "EduGames.uz - Ta'limiy o'yinlar platformasi" title.
 */

it('uses the page-provided title when a route has no curated seo entry', function () {
    get('/uz/contact')
        ->assertOk()
        ->assertSee('<title>'.e(__('contact.title')).' - EduGames.uz</title>', false);
});

it('keeps the curated seo entry when one exists', function () {
    // The home route sets $title => navigation.home but a curated seo.pages.home
    // entry exists and must still win over the generic fallback.
    get('/uz')
        ->assertOk()
        ->assertSee('<title>'.e(trans('seo.pages.home.title')).'</title>', false);
});

it('renders the curated keywords on the home page in every locale and none where no page curates them', function (string $locale) {
    app()->setLocale($locale);

    $html = get('/'.$locale)
        ->assertOk()
        ->assertSee('<meta name="keywords" content="'.e(trans('seo.pages.home.keywords', [], $locale)).'">', false)
        ->getContent();

    // WebSite and Organization each carry the alternate names.
    expect(substr_count($html, '"alternateName":["EduGames","Edu Games","EduGames UZ"]'))->toBe(2);

    get('/'.$locale.'/contact')
        ->assertOk()
        ->assertDontSee('<meta name="keywords"', false);
})->with(['uz', 'ru', 'en', 'de', 'es']);
