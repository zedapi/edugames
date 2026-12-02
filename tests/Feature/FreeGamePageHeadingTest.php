<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// The heading is `sr-only` and carries no CSS or JS dependency, so nothing else
// fails when it is deleted. The browser spec covers it too, but only under the
// free-games config, which CI does not run.
it('names each free-game document with exactly one heading', function (string $game): void {
    $html = $this->get('/uz/games/'.$game)->assertOk()->getContent();

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('<h1 class="sr-only">');
})->with(['colors', 'memory', 'flags', 'mental-arithmetic']);
