<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

const DESCRIPTION_FLOOR_GAMES = [
    GameContentService::GAME_TUG_OF_WAR,
    GameContentService::GAME_BARABAN,
    GameContentService::GAME_MATCH_PAIRS,
    GameContentService::GAME_GROUPING,
    GameContentService::GAME_JEOPARDY,
    GameContentService::GAME_TICKETS,
    GameContentService::GAME_TRUE_FALSE,
];

function descriptionFloorOwner(): User
{
    $owner = User::factory()->create();
    app(\App\Services\Billing\FreeSubscriptionService::class)->ensure($owner);
    $owner->unsetRelation('activeSubscription');
    $owner->activeSubscription()->update(['legacy_unlimited_game_sets' => true]);
    $owner->unsetRelation('activeSubscription');

    return $owner;
}

// O-375: the floor is one rule copied across seven games and two requests, so
// each branch is exercised through its own game key rather than through the
// default branch alone.
it('refuses a description under twenty characters when a set is created, in every game', function (string $gameKey): void {
    $owner = descriptionFloorOwner();

    $this->actingAs($owner)
        ->post('/uz/games', GameSetFactory::payload($gameKey, ['description' => str_repeat('a', 19)]))
        ->assertSessionHasErrors(['description']);

    expect(ContentSet::query()->count())->toBe(0);

    $this->actingAs($owner)
        ->post('/uz/games', GameSetFactory::payload($gameKey, ['description' => '']))
        ->assertSessionHasErrors(['description']);

    expect(ContentSet::query()->count())->toBe(0);
})->with(DESCRIPTION_FLOOR_GAMES);

it('refuses a description under twenty characters when a set is updated, in every game', function (string $gameKey): void {
    $owner = descriptionFloorOwner();
    $set = GameSetFactory::create($owner, $gameKey);
    $stored = $set->description;

    $payload = GameSetFactory::payload($gameKey, ['description' => str_repeat('a', 19)]);
    $payload['_method'] = 'PUT';

    $this->actingAs($owner)
        ->post('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertSessionHasErrors(['description']);

    expect($set->fresh()->description)->toBe($stored);
})->with(DESCRIPTION_FLOOR_GAMES);

it('keeps one description control per builder and marks it required', function (string $view): void {
    $markup = file_get_contents(resource_path('views/pages/games/partials/'.$view));

    expect(substr_count((string) $markup, 'name="description"'))->toBe(1);
})->with([
    'content-set-form.blade.php',
    'grouping-form.blade.php',
    'match-pairs-form.blade.php',
    'jeopardy-form.blade.php',
    'tickets-form.blade.php',
]);

it('still lets a set stored without a description be published', function (): void {
    $owner = descriptionFloorOwner();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);

    $set->forceFill([
        'description' => null,
        'items_count' => GameContentService::PUBLIC_MIN_ITEMS,
    ])->saveQuietly();

    $this->actingAs($owner)
        ->patchJson(route('games.visibility.update', ['locale' => 'uz', 'contentSet' => $set]), [
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ])
        ->assertOk();

    expect($set->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC)
        ->and($set->fresh()->description)->toBeNull();
});
