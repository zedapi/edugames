<?php

use App\Models\User;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

// O-393. The rail's click handler is built by substituting the tab key into an
// expression, so a stray pair of quotes is a `SyntaxError` Alpine reports to the
// console while every tab on the page silently stops switching.
it('renders a click handler Alpine can compile', function (string $url): void {
    $html = $this->actingAs(User::factory()->create())->get($url)->assertOk()->getContent();

    preg_match_all('/x-on:click="([^"]*)"/', $html, $handlers);

    $railHandlers = array_values(array_filter(
        $handlers[1],
        static fn (string $handler): bool => str_contains($handler, 'selectTab('),
    ));

    expect($railHandlers)->not->toBeEmpty();

    foreach ($railHandlers as $handler) {
        expect(html_entity_decode($handler))->toMatch("/^selectTab\('[^']+'\)$/");
    }
})->with([
    // Both rails always render for a signed-in viewer; the my-games, pricing and
    // notifications rails are conditional on content this case does not build.
    '/uz/games/tug-of-war',
    '/uz/materials/public',
]);

// A rail that owns panels takes a roving tabindex, which removes its inactive
// tabs from the tab order: without a key handler the panel behind them cannot be
// reached by keyboard at all.
it('binds the roving key handler to every tab that carries a roving tabindex', function (string $url): void {
    $html = $this->actingAs(User::factory()->create())->get($url)->assertOk()->getContent();

    preg_match_all('/<button[^>]*role="tab"[^>]*>/', $html, $tabs);

    expect($tabs[0])->not->toBeEmpty();

    foreach ($tabs[0] as $tab) {
        expect($tab)->toContain('x-on:keydown=')
            ->and($tab)->toContain('data-tab-key=');
    }
})->with([
    '/uz/games/tug-of-war',
    '/uz/payments',
]);
