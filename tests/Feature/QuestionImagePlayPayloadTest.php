<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

dataset('question image games', [
    GameContentService::GAME_TUG_OF_WAR,
    GameContentService::GAME_BARABAN,
    GameContentService::GAME_MATCH_PAIRS,
    GameContentService::GAME_GROUPING,
    GameContentService::GAME_JEOPARDY,
    GameContentService::GAME_TICKETS,
    GameContentService::GAME_TRUE_FALSE,
    GameContentService::GAME_ODD_ONE_OUT,
]);

function questionImageAsset(User $owner): MediaAsset
{
    $uuid = (string) Str::uuid();
    $path = 'content/questions/'.$uuid.'.webp';
    Storage::disk('local')->put($path, 'question-image-bytes');

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => 'kasb.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 20,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);
}

/**
 * @return array{0: ContentSet, 1: MediaAsset}
 */
function setWithQuestionImage(User $owner, string $gameKey): array
{
    $set = GameSetFactory::create($owner, $gameKey);
    $asset = questionImageAsset($owner);

    $itemType = match ($gameKey) {
        GameContentService::GAME_MATCH_PAIRS => GameContentService::ITEM_MATCH_PAIR,
        GameContentService::GAME_GROUPING => GameContentService::ITEM_GROUPING_ELEMENT,
        GameContentService::GAME_JEOPARDY => GameContentService::ITEM_JEOPARDY,
        GameContentService::GAME_TICKETS => GameContentService::ITEM_TICKETS,
        GameContentService::GAME_TRUE_FALSE => GameContentService::ITEM_TRUE_FALSE,
        default => null,
    };

    /** @var ContentItem $item */
    $item = $set->items()
        ->when($itemType !== null, fn ($query) => $query->where('type', $itemType))
        ->orderBy('sort_order')
        ->firstOrFail();

    $payload = is_array($item->answer_payload) ? $item->answer_payload : [];

    match ($gameKey) {
        GameContentService::GAME_MATCH_PAIRS => data_set($payload, 'left.type', 'image'),
        GameContentService::GAME_GROUPING,
        GameContentService::GAME_JEOPARDY => $payload = array_replace($payload, [
            'content_type' => 'image',
            'caption' => 'Rasmda qaysi kasb egasi berilgan?',
        ]),
        GameContentService::GAME_TRUE_FALSE => $payload['content_type'] = 'image',
        default => null,
    };

    $item->forceFill(['media_id' => $asset->getKey(), 'answer_payload' => $payload])->save();

    return [$set->fresh(), $asset];
}

function playPayloadResponse(string $gameKey, ContentSet $set): TestResponse
{
    $uuid = $set->uuid;

    $path = match ($gameKey) {
        GameContentService::GAME_TUG_OF_WAR => "/uz/games/tug-of-war/{$uuid}/questions",
        GameContentService::GAME_BARABAN => "/uz/games/baraban/{$uuid}/questions",
        GameContentService::GAME_MATCH_PAIRS => "/uz/games/match-pairs/{$uuid}",
        GameContentService::GAME_GROUPING => "/uz/games/grouping/{$uuid}",
        GameContentService::GAME_JEOPARDY => "/uz/games/jeopardy/{$uuid}/board",
        GameContentService::GAME_TICKETS => "/uz/games/tickets/{$uuid}",
        GameContentService::GAME_TRUE_FALSE => "/uz/games/true-false/{$uuid}",
        GameContentService::GAME_ODD_ONE_OUT => "/uz/games/odd-one-out/{$uuid}",
    };

    return test()->get($path);
}

it('ships the question image in the native play payload', function (string $gameKey): void {
    $owner = User::factory()->create();
    [$set, $asset] = setWithQuestionImage($owner, $gameKey);

    $response = playPayloadResponse($gameKey, $set);

    $response->assertOk();
    expect($response->getContent())->toContain($asset->uuid);
})->with('question image games');

it('never plays a set with a question image as another game without that image', function (string $source): void {
    $owner = User::factory()->create();
    [$set, $asset] = setWithQuestionImage($owner, $source);
    $projection = app(GameProjectionService::class);

    foreach (array_keys((array) config('games.supported_games')) as $target) {
        if ($target === $source) {
            continue;
        }

        $this->actingAs($owner);
        $response = playPayloadResponse($target, $set);

        if (! $projection->canPlayAs($set, $target, $owner)) {
            $response->assertNotFound();

            continue;
        }

        $response->assertOk();
        $this->assertStringContainsString(
            $asset->uuid,
            (string) $response->getContent(),
            "{$source} played as {$target} dropped the question image",
        );
    }
})->with('question image games');

it('shows a ticket question image when the set is played as tug-of-war', function (): void {
    $owner = User::factory()->create();
    [$set, $asset] = setWithQuestionImage($owner, GameContentService::GAME_TICKETS);

    $questions = $this->actingAs($owner)
        ->getJson("/uz/games/tug-of-war/{$set->uuid}/questions")
        ->assertOk()
        ->json();

    $withImage = array_values(array_filter($questions, fn (array $q): bool => isset($q['imageUrl'])));

    expect($withImage)->toHaveCount(1)
        ->and($withImage[0]['question'])->toBe('QA-QUESTION-01')
        ->and($withImage[0]['imageUrl'])->toContain($asset->uuid);
});

it('plays a tickets set that carries a question image as match pairs and jeopardy with the image', function (string $target): void {
    $owner = User::factory()->create();
    [$set, $asset] = setWithQuestionImage($owner, GameContentService::GAME_TICKETS);

    expect(app(GameProjectionService::class)->eligibility($set, $target, $owner)->allowed)->toBeTrue();

    $this->actingAs($owner);
    $response = playPayloadResponse($target, $set);

    $response->assertOk();
    $this->assertStringContainsString($asset->uuid, (string) $response->getContent());
})->with([
    GameContentService::GAME_MATCH_PAIRS,
    GameContentService::GAME_JEOPARDY,
]);
