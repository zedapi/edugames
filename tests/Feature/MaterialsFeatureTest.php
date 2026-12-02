<?php

use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\SavedItem;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

beforeEach(function () {
    $this->seed(PlansSeeder::class);
});

function grantCrosswordAccess(User $user, string $planCode = 'premium'): Subscription
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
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

it('generates a crossword with custom words and consumes feature usage', function () {
    $user = User::factory()->create();
    $subscription = grantCrosswordAccess($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/crossword/generate', [
            'topic' => 'Matematika',
            'word_count' => 5,
            'custom_words' => [
                ['word' => 'son', 'clue' => 'Hisoblash birligi'],
                ['word' => 'raqam', 'clue' => 'Yozuv belgisi'],
                ['word' => 'misol', 'clue' => 'Yechim talab qiladigan savol'],
                ['word' => 'amal', 'clue' => 'Hisoblash harakati'],
                ['word' => 'shakl', 'clue' => "Geometrik ko'rinish"],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.metadata.topic', 'Matematika')
        ->assertJsonPath('data.metadata.wordCount', 5)
        ->assertJsonPath('data.metadata.customWordCount', 5)
        ->assertJsonPath('usage.used', 1)
        // usage.subscription is a compact summary, not the full model with plan.features.
        ->assertJsonPath('usage.subscription.status', 'active')
        ->assertJsonPath('usage.subscription.plan.code', 'premium')
        ->assertJsonMissingPath('usage.subscription.plan.features')
        ->assertJsonMissingPath('usage.subscription.auto_renew');

    expect(
        FeatureUsage::query()
            ->where('subscription_id', $subscription->id)
            ->where('feature_key', 'crossword')
            ->value('used_count')
    )->toBe(1);
});

it('generates a math crossword with its own feature usage bucket', function () {
    $user = User::factory()->create();
    $subscription = grantCrosswordAccess($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/math-crossword/generate', [
            'operations' => ['addition', 'subtraction'],
            'digits' => 2,
            'question_count' => 15,
            'hide_mode' => 'random',
        ])
        ->assertOk()
        ->assertJsonPath('usage.feature', 'math_crossword')
        ->assertJsonPath('usage.used', 1);

    expect(
        FeatureUsage::query()
            ->where('subscription_id', $subscription->id)
            ->where('feature_key', 'math_crossword')
            ->value('used_count')
    )->toBe(1)
        ->and(
            FeatureUsage::query()
                ->where('subscription_id', $subscription->id)
                ->where('feature_key', 'crossword')
                ->value('used_count')
        )->toBeNull();
});

it('generates fraction worksheets through the api', function (): void {
    $user = User::factory()->create();
    grantCrosswordAccess($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/worksheet/generate', [
            'operations' => ['fraction'],
            'first_digits' => 2,
            'second_digits' => 2,
            'problem_count' => 12,
        ])
        ->assertOk()
        ->assertJsonPath('data.config.operations', ['fraction', 'addition', 'subtraction'])
        ->assertJsonPath('data.problems.0.operation', 'fraction');
});

it('accepts the complete worksheet operation set including fractions', function (): void {
    $user = User::factory()->create();
    grantCrosswordAccess($user);

    $response = $this->actingAs($user)
        ->postJson('/api/v1/materials/worksheet/generate', [
            'operations' => ['addition', 'subtraction', 'multiplication', 'division', 'compare', 'fraction'],
            'first_digits' => 2,
            'second_digits' => 2,
            'problem_count' => 12,
        ])
        ->assertOk()
        ->assertJsonPath('data.config.operations', ['fraction', 'addition', 'subtraction', 'multiplication', 'division']);

    expect(array_column($response->json('data.problems'), 'operation'))
        ->toBe(array_fill(0, 12, 'fraction'));
});

it('keeps the whole-number operation set intact without fractions', function (): void {
    $user = User::factory()->create();
    grantCrosswordAccess($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/worksheet/generate', [
            'operations' => ['addition', 'subtraction', 'multiplication', 'division', 'compare'],
            'first_digits' => 2,
            'second_digits' => 2,
            'problem_count' => 12,
        ])
        ->assertOk()
        ->assertJsonPath('data.config.operations', ['addition', 'subtraction', 'multiplication', 'division', 'compare']);
});

it('rejects impossible worksheet operation lists', function (): void {
    $user = User::factory()->create();
    grantCrosswordAccess($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/worksheet/generate', [
            'operations' => ['addition', 'addition', 'fraction'],
            'first_digits' => 2,
            'second_digits' => 2,
            'problem_count' => 12,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('operations.1');

    $this->actingAs($user)
        ->postJson('/api/v1/materials/worksheet/generate', [
            'operations' => ['fraction', 'decimal'],
            'first_digits' => 2,
            'second_digits' => 2,
            'problem_count' => 12,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('operations.1');
});

it('validates crossword word count range', function () {
    $user = User::factory()->create();
    grantCrosswordAccess($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/crossword/generate', [
            'topic' => 'Matematika',
            'word_count' => 4,
            'custom_words' => [],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('word_count');

    $this->actingAs($user)
        ->postJson('/api/v1/materials/crossword/generate', [
            'topic' => 'Matematika',
            'word_count' => 16,
            'custom_words' => [],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('word_count');
});

it('saves and lists crossword materials for the authenticated user', function () {
    $user = User::factory()->create();
    grantCrosswordAccess($user);

    $payload = [
        'version' => 1,
        'builder' => [
            'topic' => 'Ona tili',
            'word_count' => 5,
            'custom_words' => [
                ['word' => 'gap', 'clue' => 'Sozlar birikmasi'],
            ],
        ],
        'data' => [
            'grid' => [
                'width' => 3,
                'height' => 3,
                'cells' => [
                    ['G', 'A', 'P'],
                ],
                'words' => [],
                'unplacedWords' => [],
            ],
            'clues' => [
                'across' => [],
                'down' => [],
            ],
            'metadata' => [
                'topic' => 'Ona tili',
                'wordCount' => 5,
                'placedWordCount' => 1,
                'generatedAt' => now()->toIso8601String(),
            ],
        ],
        'answers' => [],
    ];

    $response = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'crossword',
            'title' => 'Ona tili mashqi',
            'payload' => $payload,
        ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Ona tili mashqi');

    $savedUuid = $response->json('data.uuid');

    $this->actingAs($user)
        ->getJson('/api/v1/materials/saved-items', browserApiHeaders())
        ->assertOk()
        ->assertJsonMissingPath('data.0.id')
        ->assertJsonPath('data.0.uuid', $savedUuid)
        ->assertJsonPath('data.0.type', 'crossword');

    expect(SavedItem::query()->where('uuid', $savedUuid)->where('user_id', $user->id)->exists())->toBeTrue();
});

it('opens crossword page without crashing when saved query points to a deleted material', function () {
    $user = User::factory()->create();
    grantCrosswordAccess($user);

    $this->actingAs($user)
        ->get('/uz/materials/crossword?saved=99999')
        ->assertRedirect('/uz/materials/crossword');
});

it('creates a new saved crossword when stale saved_id is submitted', function () {
    $user = User::factory()->create();
    grantCrosswordAccess($user);

    $payload = [
        'version' => 2,
        'builder' => [
            'topic' => 'Tarix',
            'word_count' => 5,
            'custom_words' => [],
        ],
        'data' => [
            'grid' => [
                'width' => 1,
                'height' => 5,
                'cells' => [['T'], ['A'], ['R'], ['I'], ['X']],
                'words' => [
                    ['word' => 'TARIX', 'clue' => 'Fan nomi', 'x' => 0, 'y' => 0, 'direction' => 'down', 'length' => 5, 'number' => 1],
                ],
                'unplacedWords' => [],
            ],
            'clues' => [
                'across' => [],
                'down' => [
                    ['number' => 1, 'clue' => 'Fan nomi', 'word' => 'TARIX'],
                ],
            ],
            'metadata' => [
                'topic' => 'Tarix',
                'wordCount' => 5,
                'placedWordCount' => 1,
                'generatedAt' => now()->toIso8601String(),
            ],
        ],
    ];

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'crossword',
            'saved_id' => 99999,
            'title' => 'Tarix',
            'payload' => $payload,
        ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Tarix');

    expect(SavedItem::query()->where('user_id', $user->id)->where('title', 'Tarix')->count())->toBe(1);
});

it('refuses a worksheet request above the three digit ceiling', function (): void {
    $user = User::factory()->create();
    grantCrosswordAccess($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/worksheet/generate', [
            'operations' => ['addition'],
            'first_digits' => 4,
            'second_digits' => 2,
            'problem_count' => 12,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['first_digits']);
});
