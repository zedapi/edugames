<?php

it('returns online-game translations for an enabled locale', function (): void {
    $response = $this->getJson('/api/game-online/translations/en')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('locale', 'en');

    foreach (['errors', 'reasons', 'closed', 'screens'] as $group) {
        expect($response->json('messages.'.$group))->toBe(__('online-game.'.$group, [], 'en'));
    }

    expect($response->json('messages.shell'))->toBe(__('game_shell', [], 'en'));
});

it('rejects an unknown locale with 404', function (): void {
    $this->getJson('/api/game-online/translations/xx')->assertNotFound();
});
