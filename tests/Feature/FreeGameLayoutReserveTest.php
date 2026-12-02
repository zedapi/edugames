<?php

/**
 * Both assertions guard a one-token markup state whose only symptom is a layout
 * shift. Measured on 2026-09-07 under the 4x CPU / Slow-4G mobile profile:
 * CLS 0.4477 before, 0.000 after, on `/uz/games/colors` and `/uz/games/memory`.
 */
it('renders the play area unhidden so the board reserves its square', function (string $game): void {
    $html = $this->get('/uz/games/'.$game)->assertOk()->getContent();

    // showStartState() removes this class on load anyway, so shipping it hidden
    // only delays the board's box until the module runs — 320px of shift.
    expect($html)->toContain('<div class="game-play" id="game-play">')
        ->and($html)->not->toContain('<div class="game-play hidden" id="game-play">');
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
