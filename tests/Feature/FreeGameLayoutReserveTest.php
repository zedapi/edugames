<?php

/**
 * Both assertions guard a one-token markup state whose only symptom is a layout
 * shift. Measured on 2026-09-07 under the 4x CPU / Slow-4G mobile profile:
 * CLS 0.4477 before, 0.000 after, on `/uz/games/colors` and `/uz/games/memory`.
 */
it('ships the setup shown and the stage hidden, as the module leaves them on load', function (string $game): void {
    $html = $this->get('/uz/games/'.$game)->assertOk()->getContent();

    expect($html)->toContain('data-game="'.$game.'" data-screen="settings"')
        ->and($html)->toContain('<div class="game-stage" id="'.$game.'-stage" hidden>')
        ->and($html)->not->toMatch('/id="'.$game.'-setup"[^>]*\shidden/');
})->with(['colors', 'memory']);

it('reserves the leaderboard loading line in a slot the script never toggles', function (string $game): void {
    $html = $this->get('/uz/games/'.$game)->assertOk()->getContent();

    // The status itself cannot hold the space: each game scopes
    // `.hidden { display: none !important }`, so the wrapper is the only anchor.
    expect($html)->toContain('leaderboard-status-slot');
})->with(['colors', 'memory', 'flags', 'mental-arithmetic']);

it('keeps the background music out of the page load', function (): void {
    $html = $this->get('/uz/games/tug-of-war/chemistry')->assertOk()->getContent();

    preg_match('/<audio[^>]*id="backgroundMusic"[^>]*>/', $html, $match);

    expect($match)->not->toBeEmpty()
        ->and($match[0])->toContain('preload="none"');
});
