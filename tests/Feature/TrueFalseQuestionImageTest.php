<?php

use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\MediaAssetUrl;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function tfqiAsset(User $owner, string $kind = GameContentService::TEMP_QUESTION_IMAGE_KIND, array $attributes = []): MediaAsset
{
    $uuid = (string) Str::uuid();
    $path = 'content/questions/'.$uuid.'.webp';
    Storage::disk('local')->put($path, 'question-image-bytes');

    return MediaAsset::query()->create(array_replace([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => 'buzoq.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 20,
        'kind' => $kind,
    ], $attributes));
}

/**
 * @param  array<string, mixed>  $question
 */
function tfqiSetSavedThroughTheForm(User $owner, string $gameKey, MediaAsset $asset, array $question = []): ContentSet
{
    $payload = GameSetFactory::payload($gameKey);
    $payload['questions'][0] = array_replace($payload['questions'][0], ['temp_image_uuid' => $asset->uuid], $question);

    return GameSetFactory::create($owner, $gameKey, ['questions' => $payload['questions']]);
}

/**
 * @return array<string, mixed>
 */
function tfqiFirstPlayed(User $owner, ContentSet $set): array
{
    $response = test()->actingAs($owner)->get('/uz/games/true-false/'.$set->uuid)->assertOk();

    return $response->viewData('questions')[0];
}

it('plays the picture of a yes or no question saved through the form', function (): void {
    $owner = User::factory()->create();
    $asset = tfqiAsset($owner);
    $set = tfqiSetSavedThroughTheForm($owner, GameContentService::GAME_TRUE_FALSE, $asset);

    $question = tfqiFirstPlayed($owner, $set);

    expect($question)->toMatchArray([
        'type' => 'image',
        'content' => MediaAssetUrl::image($asset->fresh(), 'uz'),
        'image_unavailable' => false,
        'caption' => 'QA-STATEMENT-01',
    ])->and($question)->toHaveKeys(['content_srcset', 'content_width', 'content_height'])
        ->and($question)->not->toHaveKey('answer');
});

it('keeps a question without a picture as text', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TRUE_FALSE);

    expect(tfqiFirstPlayed($owner, $set))
        ->toMatchArray(['type' => 'text', 'content' => 'QA-STATEMENT-01', 'caption' => null]);
});

it('keeps the picture of an older set after the form saves it again', function (): void {
    $owner = User::factory()->create();
    $asset = tfqiAsset($owner, GameContentService::QUESTION_IMAGE_KIND);
    $set = GameSetFactory::create($owner, GameContentService::GAME_TRUE_FALSE);
    $item = $set->items->sortBy('sort_order')->first();
    $item->forceFill([
        'media_id' => $asset->getKey(),
        'answer_payload' => [...$item->answer_payload, 'content_type' => 'image'],
    ])->save();

    expect(tfqiFirstPlayed($owner, $set)['type'])->toBe('image');

    $payload = GameSetFactory::payload(GameContentService::GAME_TRUE_FALSE);
    $payload['questions'][0] += ['existing_media_uuid' => $asset->uuid];

    $this->actingAs($owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(tfqiFirstPlayed($owner, $set))
        ->toMatchArray(['type' => 'image', 'caption' => 'QA-STATEMENT-01']);
});

it('returns to text once the picture is removed in the form', function (): void {
    $owner = User::factory()->create();
    $asset = tfqiAsset($owner);
    $set = tfqiSetSavedThroughTheForm($owner, GameContentService::GAME_TRUE_FALSE, $asset);

    $payload = GameSetFactory::payload(GameContentService::GAME_TRUE_FALSE);
    $payload['questions'][0] += ['remove_image' => '1'];

    $this->actingAs($owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(tfqiFirstPlayed($owner, $set))
        ->toMatchArray(['type' => 'text', 'content' => 'QA-STATEMENT-01']);
});

it('says so when the picture of a yes or no question can never be served', function (): void {
    $owner = User::factory()->create();
    $asset = tfqiAsset($owner);
    $set = tfqiSetSavedThroughTheForm($owner, GameContentService::GAME_TRUE_FALSE, $asset);
    $asset->fresh()->forceFill([
        'disk' => 'cdn',
        'metadata' => ['cdn' => ['uuid' => (string) Str::uuid(), 'status' => 'failed']],
    ])->save();

    expect(tfqiFirstPlayed($owner, $set))
        ->toMatchArray(['image_unavailable' => true, 'content' => '', 'caption' => 'QA-STATEMENT-01']);
});

it('plays the picture saved through the form in the other question games', function (string $gameKey, string $path, array $question): void {
    $owner = User::factory()->create();
    $asset = tfqiAsset($owner);
    $set = tfqiSetSavedThroughTheForm($owner, $gameKey, $asset, $question);

    $response = $this->actingAs($owner)->get(str_replace('{set}', $set->uuid, $path))->assertOk();

    expect($response->getContent())->toContain($asset->uuid);
})->with([
    'tug of war, options' => [GameContentService::GAME_TUG_OF_WAR, '/uz/games/tug-of-war/{set}/questions', []],
    'tug of war, yes or no' => [GameContentService::GAME_TUG_OF_WAR, '/uz/games/tug-of-war/{set}/questions', ['type' => 'yes_no', 'correct_bool' => true]],
    'wheel, options' => [GameContentService::GAME_BARABAN, '/uz/games/baraban/{set}/questions', []],
    'wheel, yes or no' => [GameContentService::GAME_BARABAN, '/uz/games/baraban/{set}/questions', ['type' => 'yes_no', 'correct_bool' => true]],
    'jeopardy' => [GameContentService::GAME_JEOPARDY, '/uz/games/jeopardy/{set}/board', ['content_type' => 'image', 'caption' => 'Bu kim?']],
    'tickets' => [GameContentService::GAME_TICKETS, '/uz/games/tickets/{set}', []],
]);
