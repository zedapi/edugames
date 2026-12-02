<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

it('pins tug-of-war to the light theme whatever the saved or system theme is', function (string $path): void {
    $path = $path === 'set'
        ? '/uz/games/tug-of-war/'.GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR, ['visibility' => 'public'])->uuid
        : $path;

    $this->get($path)
        ->assertOk()
        ->assertSee('<meta name="color-scheme" content="light">', false)
        ->assertSee('var forced = "light";', false)
        ->assertDontSee('<meta name="color-scheme" content="light dark">', false);
})->with([
    'own set' => ['set'],
    'demo' => ['/uz/games/tug-of-war/biology'],
]);

it('leaves every other game on the reader\'s theme', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), 'baraban', ['visibility' => 'public']);

    $this->get('/uz/games/baraban/'.$set->uuid)
        ->assertOk()
        ->assertSee('var forced = null;', false);
});
