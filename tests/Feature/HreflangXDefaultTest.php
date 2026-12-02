<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

it('keeps x-default on the site default locale whatever locale renders the page', function (string $locale): void {
    $this->get("/{$locale}/about")
        ->assertOk()
        ->assertSee('hreflang="x-default" href="http://localhost/uz/about"', false);
})->with(['uz', 'ru', 'en', 'de', 'es']);

it('keeps the game-page x-default on the site default locale too', function (string $locale): void {
    $request = Request::create("http://localhost/{$locale}/about");
    $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
    app()->instance('request', $request);
    app('url')->setRequest($request);
    app()->setLocale($locale);

    expect(view('partials.seo-alternates')->render())
        ->toContain('hreflang="x-default" href="http://localhost/uz/about"');
})->with(['uz', 'ru', 'en', 'de', 'es']);
