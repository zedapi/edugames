<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

function publishFloorSet(User $owner, string $gameKey, int $questionCount): ContentSet
{
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Floor '.$gameKey,
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => $gameKey],
    ]);

    for ($index = 0; $index < $questionCount; $index++) {
        ContentItem::query()->create([
            'set_id' => $set->getKey(),
            'type' => GameContentService::ITEM_TEST,
            'prompt' => 'Savol '.($index + 1),
            'sort_order' => $index,
        ]);
    }

    return $set;
}

it('keeps a five-question odd one out set public and makes any other game private', function (): void {
    $owner = User::factory()->create();

    $oddOneOut = GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT, ['visibility' => 'public']);
    $oddOneOut['questions'] = array_slice($oddOneOut['questions'], 0, 5);

    $trueFalse = GameSetFactory::payload(GameContentService::GAME_TRUE_FALSE, ['visibility' => 'public']);
    $trueFalse['questions'] = array_slice($trueFalse['questions'], 0, 5);

    $oddSet = GameSetFactory::create($owner, GameContentService::GAME_ODD_ONE_OUT, $oddOneOut);
    $tfSet = GameSetFactory::create($owner, GameContentService::GAME_TRUE_FALSE, $trueFalse);

    expect($oddSet->items_count)->toBe(5)
        ->and($oddSet->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC)
        ->and($tfSet->items_count)->toBe(5)
        ->and($tfSet->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
});

it('sweeps each public set against its own game floor and lets an explicit threshold override', function (): void {
    $owner = User::factory()->create();
    $odd = publishFloorSet($owner, GameContentService::GAME_ODD_ONE_OUT, 5);
    $other = publishFloorSet($owner, GameContentService::GAME_TRUE_FALSE, 5);

    Queue::fake();

    $this->artisan('games:apply-visibility-rule --apply')->assertExitCode(0);

    expect($odd->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC)
        ->and($other->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);

    $this->artisan('games:apply-visibility-rule --apply --threshold=10')->assertExitCode(0);

    expect($odd->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
});
