<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('passes the localized round start failure copy to each free game', function (string $game, string $locale): void {
    $html = $this->get('/'.$locale.'/games/'.$game)->assertOk()->getContent();

    expect(preg_match('/^\s*i18n: (\{.*\}),$/m', $html, $match))->toBe(1);

    $i18n = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    $expected = __('games.free_games.flags.start_failed', [], $locale);

    expect($expected)->not->toBe(__('games.free_games.flags.start_failed', [], 'en'))
        ->and($i18n)->toHaveKey('roundBlocked')
        ->and($i18n['roundBlocked'])->toBe($expected);
})->with(['colors', 'memory', 'mental-arithmetic'])->with(['uz', 'ru']);
