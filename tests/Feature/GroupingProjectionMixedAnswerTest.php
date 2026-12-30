<?php

use App\Models\ContentItem;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

it('accepts a complete grouping submission for a match pairs set with an image answer', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_MATCH_PAIRS);

    $asset = MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
        'disk' => 'local',
        'path' => 'games/answer.png',
        'mime_type' => 'image/png',
        'size' => 1024,
        'width' => 64,
        'height' => 64,
    ]);

    // An image answer carries no text: the canonical reader stores '' as the answer
    // label, which is the shape the projector cannot render into a group.
    $item = ContentItem::query()
        ->where('set_id', $set->getKey())
        ->orderBy('id')
        ->firstOrFail();

    $item->forceFill([
        'answer_payload' => ['left' => ['type' => 'text'], 'right' => ['type' => 'image']],
    ])->save();

    $item->options()->first()->forceFill([
        'text' => '',
        'media_id' => $asset->getKey(),
    ])->save();

    Cache::flush();

    $projection = app(GameProjectionService::class);
    $payload = $projection->payloadFor($set->fresh(), GameContentService::GAME_GROUPING, 'uz');

    $placements = collect($payload['elements'])
        ->map(fn (array $element): array => [
            'element_id' => (int) $element['id'],
            'group_key' => (string) $element['group_key'],
        ])
        ->all();

    expect($placements)->not->toBeEmpty();

    $state = $projection->groupingState($set->fresh());
    $result = $state->grade($placements);

    expect($state->isWholeDeck(array_column($placements, 'element_id')))->toBeTrue()
        ->and($result['incorrect_count'])->toBe(0)
        ->and($result['correct_count'])->toBe(count($placements));
});
