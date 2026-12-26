<?php

it('serves the setup window in the page and the play area out of its way', function (string $game): void {
    $html = $this->get('/uz/games/'.$game)->assertOk()->getContent();

    expect($html)->toMatch('/<div[^>]*class="[^"]*setup-steps[^"]*"[^>]*id="'.$game.'-setup"/')
        ->and($html)->toMatch('/name="mp-mode"[^>]*value="solo"[^>]*checked/')
        ->and($html)->toMatch('/<div class="game-stage" id="'.$game.'-stage" hidden>/')
        ->and($html)->toMatch('/<div class="match-stage" id="mp-stage" hidden>/');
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
