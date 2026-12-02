<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

it('redirects a legacy game play url to the canonical one', function (string $gameKey, string $gamePath): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, $gameKey);

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid.'/'.$gamePath)
        ->assertStatus(301)
        ->assertRedirect('/uz/games/'.$gamePath.'/'.$set->uuid);
})->with([
    [GameContentService::GAME_TUG_OF_WAR, 'tug-of-war'],
    [GameContentService::GAME_BARABAN, 'baraban'],
    [GameContentService::GAME_MATCH_PAIRS, 'match-pairs'],
    [GameContentService::GAME_GROUPING, 'grouping'],
    [GameContentService::GAME_JEOPARDY, 'jeopardy'],
    [GameContentService::GAME_TICKETS, 'tickets'],
    [GameContentService::GAME_TRUE_FALSE, 'true-false'],
]);

it('lands a legacy game play url on the set language through permanent hops only', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['language' => 'ru'])->save();

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid.'/tug-of-war')
        ->assertStatus(301)
        ->assertRedirect('/uz/games/tug-of-war/'.$set->uuid);

    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war/'.$set->uuid)
        ->assertStatus(301)
        ->assertRedirect('http://localhost/ru/games/tug-of-war/'.$set->uuid);

    $this->actingAs($owner)
        ->get('/ru/games/tug-of-war/'.$set->uuid)
        ->assertOk();
});

it('keeps the canonical play url reachable without a redirect hop', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);

    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war/'.$set->uuid)
        ->assertOk();
});

it('links the tug of war hub cards straight to the canonical play url', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);

    $html = $this->actingAs($owner)
        ->get('/uz/games/tug-of-war')
        ->assertOk()
        ->getContent();

    expect($html)
        ->toContain('/uz/games/tug-of-war/'.$set->uuid)
        ->not->toContain('/uz/games/'.$set->uuid.'/tug-of-war');
});
