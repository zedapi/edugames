<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders no section heading before the main content', function (string $path, bool $signedIn): void {
    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $html = (string) $this->get($path)->assertOk()->getContent();
    $main = strpos($html, 'id="main-content"');

    expect($main)->toBeInt()
        ->and(substr_count(substr($html, 0, $main), '<h2'))->toBe(0);

    $groups = sidebarGroupXpath($html)->query('//*[contains(concat(" ", normalize-space(@class), " "), " sidebar-menu-group ")]');

    expect($groups->length)->toBeGreaterThan(0);

    foreach ($groups as $group) {
        expect($group->getAttribute('role'))->toBe('group')
            ->and(trim($group->getAttribute('aria-label')))->not->toBe('');
    }

    $titles = sidebarGroupXpath($html)->query('//*[contains(concat(" ", normalize-space(@class), " "), " sidebar-menu-group-title ")]');

    expect($titles->length)->toBe($groups->length);

    foreach ($titles as $title) {
        expect($title->getAttribute('aria-hidden'))->toBe('true');
    }
})->with(['/uz/games', '/uz'])->with(['guest' => false, 'signed in' => true]);

function sidebarGroupXpath(string $html): DOMXPath
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();

    return new DOMXPath($document);
}
