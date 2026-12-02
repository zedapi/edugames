<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    $this->seed(PlansSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

dataset('game hubs', [
    'tug of war' => [GameContentService::GAME_TUG_OF_WAR, '/uz/games/tug-of-war'],
    'baraban' => [GameContentService::GAME_BARABAN, '/uz/games/baraban'],
    'match pairs' => [GameContentService::GAME_MATCH_PAIRS, '/uz/games/match-pairs'],
    'grouping' => [GameContentService::GAME_GROUPING, '/uz/games/grouping'],
    'jeopardy' => [GameContentService::GAME_JEOPARDY, '/uz/games/jeopardy'],
    'tickets' => [GameContentService::GAME_TICKETS, '/uz/games/tickets'],
    'true false' => [GameContentService::GAME_TRUE_FALSE, '/uz/games/true-false'],
]);

it('opens a game hub on the public tab even for a user who owns sets there', function (string $gameKey, string $url): void {
    $owner = User::factory()->create();
    GameSetFactory::create($owner, $gameKey);

    $this->actingAs($owner)
        ->get($url)
        ->assertOk()
        ->assertSee("initialTab: 'public'", false)
        ->assertDontSee("initialTab: 'me'", false);
})->with('game hubs');

it('still opens the owner\'s own tab when the link asks for it', function (string $gameKey, string $url): void {
    $owner = User::factory()->create();
    GameSetFactory::create($owner, $gameKey);

    $this->actingAs($owner)
        ->get($url.'?tab=me')
        ->assertOk()
        ->assertSee("initialTab: 'me'", false);
})->with('game hubs');
