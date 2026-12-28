<?php

it('returns online-game translations for an enabled locale', function (): void {
    $response = $this->getJson('/api/game-online/translations/en')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('locale', 'en');

    // The `js` map is what the client feeds into translateText(); it must survive
    // the round trip as a non-empty object so in-place switching has strings to use.
    expect($response->json('messages.js'))->toBeArray()->not->toBeEmpty();

    // A representative static label the room UI re-applies after a live switch.
    $pin = $response->json('messages.room.pin');
    expect($pin)->toBeString();
    expect(trim((string) $pin))->not->toBe('');

    foreach (['errors', 'reasons', 'closed', 'screens'] as $group) {
        expect($response->json('messages.'.$group))->toBe(__('online-game.'.$group, [], 'en'));
    }

    expect($response->json('messages.shell'))->toBe(__('game_shell', [], 'en'));
});

it('rejects an unknown locale with 404', function (): void {
    $this->getJson('/api/game-online/translations/xx')->assertNotFound();
});
