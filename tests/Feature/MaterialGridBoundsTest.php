<?php

use App\Models\Plan;
use App\Models\SavedItem;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
});

function grantGridBoundsAccess(User $user): Subscription
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $now = now();

    return Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths((int) $plan->duration_months)->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);
}

function gridBoundsCrosswordPayload(int $width, int $height): array
{
    return [
        'version' => 1,
        'builder' => [
            'topic' => 'Ona tili',
            'word_count' => 5,
            'custom_words' => [],
        ],
        'data' => [
            'grid' => [
                'width' => $width,
                'height' => $height,
                'cells' => [['G', 'A', 'P']],
                'words' => [
                    ['number' => 1, 'direction' => 'across', 'word' => 'GAP', 'clue' => 'Sozlar birikmasi', 'x' => 0, 'y' => 0],
                ],
                'unplacedWords' => [],
            ],
            'clues' => ['across' => [], 'down' => []],
            'metadata' => [
                'topic' => 'Ona tili',
                'wordCount' => 1,
                'placedWordCount' => 1,
                'generatedAt' => now()->toIso8601String(),
            ],
        ],
        'answers' => [],
    ];
}

it('bounds a hostile crossword grid instead of allocating from the payload', function () {
    $user = User::factory()->create();
    grantGridBoundsAccess($user);

    $response = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'crossword',
            'title' => 'Katta setka',
            'payload' => gridBoundsCrosswordPayload(100000, 100000),
        ])
        ->assertOk();

    $saved = SavedItem::query()->where('uuid', $response->json('data.uuid'))->firstOrFail();
    $grid = $saved->payload['data']['grid'];

    expect($grid['width'])->toBeLessThanOrEqual(100)
        ->and($grid['height'])->toBeLessThanOrEqual(100)
        ->and(count($grid['cells']))->toBe((int) $grid['height'])
        ->and(count($grid['cells'][0]))->toBe((int) $grid['width']);
});

it('keeps a legitimate generator sized grid untouched', function () {
    $user = User::factory()->create();
    grantGridBoundsAccess($user);

    $response = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'crossword',
            'title' => 'Oddiy setka',
            'payload' => gridBoundsCrosswordPayload(30, 30),
        ])
        ->assertOk();

    $grid = SavedItem::query()->where('uuid', $response->json('data.uuid'))->firstOrFail()->payload['data']['grid'];

    expect($grid['width'])->toBe(30)
        ->and($grid['height'])->toBe(30);
});
