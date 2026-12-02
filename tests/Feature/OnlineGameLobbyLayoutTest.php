<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the lobby as a two-card dashboard section with real action buttons', function (): void {
    $html = $this->get('/uz/games/online')
        ->assertOk()
        ->getContent();

    expect($html)->toContain('material-hub-grid');
    expect($html)->toContain('material-hub-card-link');
    expect($html)->not->toContain('online-lobby-grid');
    expect($html)->not->toContain('online-lobby-card__');
    expect(substr_count($html, 'id="openCreateModal"'))->toBe(1);
    expect(substr_count($html, 'id="openJoinModal"'))->toBe(1);

    $createCardPos = strpos($html, 'data-online-lobby-card="create"');
    $createButtonPos = strpos($html, 'id="openCreateModal"');
    $joinCardPos = strpos($html, 'data-online-lobby-card="join"');
    $joinButtonPos = strpos($html, 'id="openJoinModal"');

    expect($createCardPos)->not->toBeFalse();
    expect($createButtonPos)->not->toBeFalse();
    expect($joinCardPos)->not->toBeFalse();
    expect($joinButtonPos)->not->toBeFalse();
    expect($createCardPos)->toBeLessThan($createButtonPos);
    expect($joinCardPos)->toBeLessThan($joinButtonPos);
});
