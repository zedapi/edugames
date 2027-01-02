<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config(['games.questions.free_max' => 60]);
});

/**
 * @return array<string, mixed>
 */
function identityPayload(ContentSet $set, string $gameKey): array
{
    $payload = GameSetFactory::payload($gameKey, ['visibility' => GameContentService::VISIBILITY_PUBLIC]);
    $items = $set->items()->orderBy('sort_order')->get();

    if ($gameKey === GameContentService::GAME_GROUPING) {
        $groups = $items->where('type', GameContentService::ITEM_GROUPING_GROUP)->values();
        $items = $items->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->values();

        foreach ($payload['groups'] as $index => $group) {
            $payload['groups'][$index]['id'] = $groups[$index]->getKey();
        }
    }

    foreach ($payload['questions'] as $index => $question) {
        $payload['questions'][$index]['id'] = $items->values()[$index]->getKey();
    }

    return $payload;
}

/**
 * @return array<string, mixed>
 */
function identityWithNewRows(array $payload, string $gameKey): array
{
    $last = $payload['questions'][array_key_last($payload['questions'])];
    unset($last['id']);

    if ($gameKey === GameContentService::GAME_JEOPARDY) {
        $payload['board_rows'] = 4;

        foreach ($payload['categories'] as $category) {
            $payload['questions'][] = [...$last, 'id' => null, 'category' => $category, 'points' => 400, 'prompt' => 'QA-NEW-'.$category];
        }

        return $payload;
    }

    foreach ([1, 2] as $number) {
        $row = [...$last, 'id' => null];

        match ($gameKey) {
            GameContentService::GAME_MATCH_PAIRS => $row = [...$row, 'left_text' => 'QA-NEW-L'.$number, 'right_text' => 'QA-NEW-R'.$number],
            GameContentService::GAME_GROUPING => $row['text'] = 'QA-NEW-'.$number,
            GameContentService::GAME_TICKETS => $row = [...$row, 'ticket' => 3, 'question' => 'QA-NEW-'.$number],
            default => $row['prompt'] = 'QA-NEW-'.$number,
        };

        $payload['questions'][] = $row;
    }

    return $payload;
}

/**
 * @return array<string, mixed>
 */
function identitySnapshot(ContentSet $set): array
{
    $set = $set->fresh();

    return [
        'set' => $set->only(['title', 'visibility', 'items_count', 'cover_media_id']),
        'items' => $set->items()->with('options')->orderBy('id')->get()->map(fn (ContentItem $item): array => [
            ...$item->only(['id', 'prompt', 'media_id', 'sort_order', 'answer_payload']),
            'options' => $item->options->sortBy('id')->map->only(['id', 'text', 'media_id', 'is_correct'])->values()->all(),
        ])->all(),
        'media' => MediaAsset::query()->orderBy('id')->get(['id', 'kind', 'path'])->toArray(),
        'files' => Storage::disk('local')->allFiles(),
    ];
}

dataset('item id writers', [
    'tug of war' => GameContentService::GAME_TUG_OF_WAR,
    'baraban' => GameContentService::GAME_BARABAN,
    'true or false' => GameContentService::GAME_TRUE_FALSE,
    'odd one out' => GameContentService::GAME_ODD_ONE_OUT,
    'match pairs' => GameContentService::GAME_MATCH_PAIRS,
    'jeopardy' => GameContentService::GAME_JEOPARDY,
    'tickets' => GameContentService::GAME_TICKETS,
    'grouping' => GameContentService::GAME_GROUPING,
]);

it('refuses a repeated item id on update and leaves the set untouched', function (string $gameKey, Closure $first, Closure $second) {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, $gameKey, ['visibility' => GameContentService::VISIBILITY_PUBLIC]);
    $payload = identityPayload($set, $gameKey);
    $last = array_key_last($payload['questions']);
    $repeated = $payload['questions'][$last - 1]['id'];
    $payload['questions'][$last - 1]['id'] = $first($repeated);
    $payload['questions'][$last]['id'] = $second($repeated);
    $before = identitySnapshot($set);

    expect($before['set']['visibility'])->toBe(GameContentService::VISIBILITY_PUBLIC);

    $this->actingAs($owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertSessionHasErrors(['questions.'.$last.'.id']);

    expect(identitySnapshot($set))->toBe($before);
})->with('item id writers')->with([
    'numeric' => [fn (int $id): int => $id, fn (int $id): int => $id],
    'numeric and string' => [fn (int $id): int => $id, fn (int $id): string => (string) $id],
    'string' => [fn (int $id): string => (string) $id, fn (int $id): string => (string) $id],
]);

it('keeps every row when distinct ids arrive with new ones', function (string $gameKey) {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, $gameKey, ['visibility' => GameContentService::VISIBILITY_PUBLIC]);
    $kept = $set->items()->pluck('id')->all();
    $original = GameSetFactory::payload($gameKey)['questions'];
    $payload = identityWithNewRows(identityPayload($set, $gameKey), $gameKey);

    $this->actingAs($owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $added = count($payload['questions']) - count($original);

    expect($set->items()->pluck('id')->all())->toContain(...$kept)
        ->and($set->items()->count())->toBe(count($kept) + $added)
        ->and($set->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC);
})->with('item id writers');

it('refuses a repeated item id on create', function (string $gameKey) {
    $owner = User::factory()->create();
    $payload = GameSetFactory::payload($gameKey);
    $payload['questions'][0]['id'] = 7;
    $payload['questions'][1]['id'] = '7';

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors(['questions.1.id']);

    expect(ContentSet::query()->count())->toBe(0);
})->with('item id writers');

it('refuses a repeated group id and leaves the set untouched', function () {
    $owner = User::factory()->create();
    $gameKey = GameContentService::GAME_GROUPING;
    $set = GameSetFactory::create($owner, $gameKey, ['visibility' => GameContentService::VISIBILITY_PUBLIC]);
    $payload = identityPayload($set, $gameKey);
    $payload['groups'][1]['id'] = (string) $payload['groups'][0]['id'];
    $before = identitySnapshot($set);

    $this->actingAs($owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertSessionHasErrors(['groups.1.id']);

    expect(identitySnapshot($set))->toBe($before);
});

it('keeps the pictures of a set whose update repeats an item id', function () {
    $owner = User::factory()->create();
    $gameKey = GameContentService::GAME_TUG_OF_WAR;
    $upload = fn (): string => (string) test()->actingAs($owner)->post('/uz/games/questions/image/upload', [
        'image' => UploadedFile::fake()->image('rasm.png', 800, 600),
    ])->assertOk()->json('data.media_uuid');
    $questions = GameSetFactory::payload($gameKey)['questions'];
    $questions[9]['temp_image_uuid'] = $upload();
    $set = GameSetFactory::create($owner, $gameKey, ['questions' => $questions, 'visibility' => GameContentService::VISIBILITY_PUBLIC]);
    $payload = identityPayload($set, $gameKey);
    $payload['questions'][9]['id'] = $payload['questions'][8]['id'];
    $payload['questions'][0]['temp_image_uuid'] = $upload();
    $before = identitySnapshot($set);

    expect($before['files'])->not->toBeEmpty()
        ->and($before['items'][9]['media_id'])->not->toBeNull();

    $this->actingAs($owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertSessionHasErrors(['questions.9.id']);

    expect(identitySnapshot($set))->toBe($before);
});
