<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('explains each free game underneath the board', function (string $game, string $key): void {
    $html = $this->get('/uz/games/'.$game)->assertOk()->getContent();

    $heading = strpos($html, e(__('games.free_game_about.'.$key.'.title')));
    $board = strpos($html, 'data-free-game-page');

    expect($html)->toContain(e(__('games.free_game_about.'.$key.'.what')))
        ->and($html)->toContain(e(__('games.free_game_about.'.$key.'.who')))
        ->and($board)->toBeInt()
        ->and($heading)->toBeInt()
        ->and($heading)->toBeGreaterThan($board);
})->with([
    ['colors', 'colors'],
    ['memory', 'memory'],
    ['flags', 'flags'],
    ['mental-arithmetic', 'mental_arithmetic'],
]);

it('carries the free-game explainer in every supported locale', function (string $locale): void {
    $html = $this->get('/'.$locale.'/games/colors')->assertOk()->getContent();

    expect($html)->toContain(e(trans('games.free_game_about.colors.what', [], $locale)));
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('places the games hub explainer after the card grid', function (): void {
    $html = $this->get('/uz/games')->assertOk()->getContent();

    $grid = strpos($html, 'grid-template-columns:repeat(auto-fit');
    $intro = strpos($html, e(__('games.hub_intro.title')));

    expect($grid)->toBeInt()
        ->and($intro)->toBeInt()
        ->and($intro)->toBeGreaterThan($grid);
});
