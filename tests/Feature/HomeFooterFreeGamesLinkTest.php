<?php

use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PlansSeeder::class);
});

function footerXpath(string $html): DOMXPath
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

it('links the games hub from the home footer with a free-games anchor in every locale', function (string $locale): void {
    $html = (string) $this->get("/{$locale}")->assertOk()->getContent();
    $anchor = trans('home.footer.columns.platform.links.free_games', [], $locale);

    if ($locale !== 'en') {
        $this->assertNotSame(
            trans('home.footer.columns.platform.links.free_games', [], 'en'),
            $anchor,
            "locale {$locale} inherits the English free-games footer anchor instead of its own wording",
        );
    }

    $xpath = footerXpath($html);
    $hubPath = $locale === 'uz' ? '/uz/games' : "/{$locale}/games";
    $links = $xpath->query("//footer[@id='footer']//a[@href='{$hubPath}']");

    expect($links->length)->toBe(1, "the home footer must carry exactly one link to {$hubPath} in {$locale}");
    expect(trim($links->item(0)->textContent))->toBe($anchor);
})->with(['uz', 'ru', 'en', 'de', 'es']);
