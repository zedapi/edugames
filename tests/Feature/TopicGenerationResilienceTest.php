<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

// OpenAiResponseService extends the PHP execution time limit; restore the CLI
// default so the rest of the suite is not killed by a leaked 70s limit.
afterEach(function (): void {
    set_time_limit(0);
});

function topicResilienceUser(int $limit = 5): User
{
    $user = User::factory()->create();
    $plan = Plan::query()->create([
        'code' => 'topic-resilience',
        'name' => 'Topic Resilience',
        'price_minor' => 0,
        'currency' => 'UZS',
        'billing_period' => 'test',
        'duration_months' => 1,
        'is_public' => false,
        'is_active' => true,
        'is_recommended' => false,
        'sort_order' => 1,
    ]);
    $plan->features()->create(['feature_key' => 'topic', 'limit_value' => $limit, 'unlimited' => false, 'period' => 'monthly']);
    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    return $user;
}

function topicResilienceCatalog(): array
{
    $grade = EducationGrade::query()->create([
        'source_uuid' => 'grade-resilience-5',
        'number' => 5,
        'code' => 'grade-5',
        'name' => 'Grade 5',
        'is_active' => true,
        'sort_order' => 5,
    ]);

    $subject = EducationSubject::query()->create([
        'source_uuid' => 'subject-resilience-science',
        'grade_id' => $grade->id,
        'code' => 'science-5',
        'name' => 'Science',
        'slug' => 'science-5',
        'name_en' => 'Science',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    return compact('grade', 'subject');
}

function topicResiliencePayload(array $overrides = []): array
{
    return array_merge([
        'topic_name' => 'Water cycle',
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 3,
        'task_types' => ['single_choice'],
        'task_type_counts' => [
            'single_choice' => 3,
            'short_answer' => 0,
            'fill_blank' => 0,
        ],
    ], $overrides);
}

function topicUsedCount(User $user): ?int
{
    return FeatureUsage::query()
        ->where('user_id', $user->id)
        ->where('feature_key', 'topic')
        ->value('used_count');
}

it('refunds the topic attempt when a billed ai response fails local task validation (O-271)', function (): void {
    config(['edugames.openai.topic_key' => 'sk-topic-test']);

    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'output_text' => json_encode([
                'tasks' => [
                    'single_choice__easy' => [['prompt' => 'Q1', 'answer' => 'A1', 'options' => ['A1', 'B', 'C', 'D']]],
                    'single_choice__medium' => [['prompt' => 'Q2', 'answer' => 'A2', 'options' => ['A2', 'B', 'C', 'D']]],
                ],
            ]),
        ]),
    ]);

    $user = topicResilienceUser();
    ['grade' => $grade, 'subject' => $subject] = topicResilienceCatalog();

    completedAttempt($user, $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', topicResiliencePayload([
            'grade_id' => $grade->id,
            'subject_id' => $subject->id,
        ])))
        ->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('message', __('materials.errors.ai_failed'));

    expect(topicUsedCount($user))->toBe(0);
});

it('refunds the topic attempt when the billed ai response was truncated by the output ceiling', function (): void {
    config(['edugames.openai.topic_key' => 'sk-topic-test']);

    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output_text' => '{"tasks":{"single_choice__easy":[{"prompt":"Q1","answer":"A1","options":["A1","B","C"',
            'usage' => ['input_tokens' => 120, 'output_tokens' => 600, 'total_tokens' => 720],
        ]),
    ]);

    $user = topicResilienceUser();
    ['grade' => $grade, 'subject' => $subject] = topicResilienceCatalog();

    completedAttempt($user, $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', topicResiliencePayload([
            'grade_id' => $grade->id,
            'subject_id' => $subject->id,
        ])))
        ->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('message', __('materials.errors.ai_failed'));

    expect(topicUsedCount($user))->toBe(0);
});

it('rolls back topic usage when the ai rejects the api key', function (): void {
    config(['edugames.openai.topic_key' => 'sk-topic-test']);

    Http::fake([
        'https://api.openai.com/*' => Http::response(['error' => ['message' => 'invalid key']], 401),
    ]);

    $user = topicResilienceUser();
    ['grade' => $grade, 'subject' => $subject] = topicResilienceCatalog();

    completedAttempt($user, $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', topicResiliencePayload([
            'grade_id' => $grade->id,
            'subject_id' => $subject->id,
        ])))
        ->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('message', __('materials.errors.ai_not_configured'));

    expect(topicUsedCount($user))->toBe(0);
});

it('logs why the ai output and the ai request were rejected', function (): void {
    config(['edugames.openai.topic_key' => 'sk-topic-test']);
    Log::spy();

    Http::fakeSequence('https://api.openai.com/*')
        ->push([
            'output_text' => json_encode([
                'tasks' => [
                    'single_choice__easy' => [['prompt' => 'Q1', 'answer' => 'A1', 'options' => ['A1', 'B', 'C', 'D']]],
                    'single_choice__medium' => [['prompt' => 'Q2', 'answer' => 'A2', 'options' => ['A2', 'B', 'C', 'D']]],
                ],
            ]),
        ])
        ->push(['error' => ['code' => 'rate_limit_exceeded', 'type' => 'requests']], 429);

    $user = topicResilienceUser();
    ['grade' => $grade, 'subject' => $subject] = topicResilienceCatalog();
    $payload = topicResiliencePayload(['grade_id' => $grade->id, 'subject_id' => $subject->id]);

    completedAttempt($user, $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', $payload))
        ->assertJsonPath('status', 'failed');
    completedAttempt($user, $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', $payload))
        ->assertJsonPath('status', 'failed');

    Log::shouldHaveReceived('warning')
        ->with('materials.topic.ai_output_rejected', Mockery::on(fn (array $context): bool => $context['reason'] === 'task_count'
            && $context['expected'] === 3
            && $context['actual'] === 2))
        ->once();

    Log::shouldHaveReceived('warning')
        ->with('materials.ai.request_rejected', Mockery::on(fn (array $context): bool => $context['status'] === 429
            && $context['error_code'] === 'rate_limit_exceeded'))
        ->once();

    expect(topicUsedCount($user))->toBe(0);
});

it('blocks topic generation once the monthly limit is exhausted without over-counting usage', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicResilienceUser(limit: 1);
    ['grade' => $grade, 'subject' => $subject] = topicResilienceCatalog();

    $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', topicResiliencePayload([
            'grade_id' => $grade->id,
            'subject_id' => $subject->id,
        ]))
        ->assertOk()
        ->assertJsonPath('usage.used', 1)
        ->assertJsonPath('usage.remaining', 0);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', topicResiliencePayload([
            'grade_id' => $grade->id,
            'subject_id' => $subject->id,
        ]))
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', __('materials.errors.limit_reached'));

    expect(topicUsedCount($user))->toBe(1);
});

it('puts the correct answer into single_choice options when the ai omits it', function (): void {
    config(['edugames.openai.topic_key' => 'sk-topic-test']);

    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'output_text' => json_encode([
                'tasks' => [
                    'single_choice__easy' => [['prompt' => 'Closest planet to the Sun?', 'answer' => 'Mercury', 'options' => ['Venus', 'Mars', 'Earth', 'Jupiter']]],
                    'single_choice__medium' => [['prompt' => 'Q2', 'answer' => 'A2', 'options' => ['A2', 'B', 'C', 'D']]],
                    'single_choice__hard' => [['prompt' => 'Q3', 'answer' => 'A3', 'options' => ['A3', 'B', 'C', 'D']]],
                ],
            ]),
        ]),
    ]);

    $user = topicResilienceUser();
    ['grade' => $grade, 'subject' => $subject] = topicResilienceCatalog();

    $response = completedAttempt($user, $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', topicResiliencePayload([
            'grade_id' => $grade->id,
            'subject_id' => $subject->id,
        ])))
        ->assertOk()
        ->assertJsonCount(3, 'data.tasks');

    expect($response->json('data.tasks.0.options'))->toHaveCount(4)
        ->toContain('Mercury');
});

it('pins every task bucket to its exact count so the model cannot drift from the requested mix', function (): void {
    config(['edugames.openai.topic_key' => 'sk-topic-test']);

    $task = fn (string $prompt, bool $choice): array => [
        'prompt' => $prompt,
        'answer' => 'A',
        'options' => $choice ? ['A', 'B', 'C', 'D'] : [],
    ];

    Http::fake([
        'https://api.openai.com/*' => Http::response([
            'output_text' => json_encode([
                'tasks' => [
                    'single_choice__easy' => [$task('c1', true), $task('c2', true), $task('c3', true), $task('c4', true)],
                    'single_choice__medium' => [$task('c5', true), $task('c6', true), $task('c7', true)],
                    'single_choice__hard' => [$task('c8', true), $task('c9', true), $task('c10', true)],
                    'short_answer__easy' => [$task('s1', false)],
                    'short_answer__medium' => [$task('s2', false), $task('s3', false)],
                    'short_answer__hard' => [$task('s4', false), $task('s5', false)],
                    'fill_blank__easy' => [$task('f1 ____', false), $task('f2 ____', false)],
                    'fill_blank__medium' => [$task('f3 ____', false), $task('f4 ____', false)],
                    'fill_blank__hard' => [$task('f5 ____', false)],
                ],
            ]),
        ]),
    ]);

    $user = topicResilienceUser();
    ['grade' => $grade, 'subject' => $subject] = topicResilienceCatalog();

    $response = completedAttempt($user, $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', topicResiliencePayload([
            'grade_id' => $grade->id,
            'subject_id' => $subject->id,
            'task_count' => 20,
            'task_types' => ['single_choice', 'short_answer', 'fill_blank'],
            'task_type_counts' => ['single_choice' => 10, 'short_answer' => 5, 'fill_blank' => 5],
        ])))
        ->assertOk()
        ->assertJsonCount(20, 'data.tasks');

    expect(array_count_values(array_column($response->json('data.tasks'), 'type')))
        ->toBe(['single_choice' => 10, 'short_answer' => 5, 'fill_blank' => 5]);

    Http::assertSent(function ($request): bool {
        $buckets = data_get(json_decode($request->body(), true), 'text.format.schema.properties.tasks');
        $expected = [
            'single_choice__easy' => 4, 'single_choice__medium' => 3, 'single_choice__hard' => 3,
            'short_answer__easy' => 1, 'short_answer__medium' => 2, 'short_answer__hard' => 2,
            'fill_blank__easy' => 2, 'fill_blank__medium' => 2, 'fill_blank__hard' => 1,
        ];

        if (data_get($buckets, 'required') !== array_keys($expected) || data_get($buckets, 'additionalProperties') !== false) {
            return false;
        }

        foreach ($expected as $key => $count) {
            if (data_get($buckets, "properties.{$key}.minItems") !== $count || data_get($buckets, "properties.{$key}.maxItems") !== $count) {
                return false;
            }
        }

        return data_get($buckets, 'properties.single_choice__easy.items.properties.options.minItems') === 4
            && data_get($buckets, 'properties.short_answer__easy.items.properties.options.maxItems') === 0;
    });

    expect(topicUsedCount($user))->toBe(1);
});

it('rejects a topic request whose grade does not exist', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicResilienceUser();
    ['subject' => $subject] = topicResilienceCatalog();

    $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', topicResiliencePayload([
            'grade_id' => 999999,
            'subject_id' => $subject->id,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('grade_id');
});

it('rejects a subject that does not belong to the selected grade', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicResilienceUser();
    ['grade' => $grade, 'subject' => $subject] = topicResilienceCatalog();

    $otherGrade = EducationGrade::query()->create([
        'source_uuid' => 'grade-resilience-6',
        'number' => 6,
        'code' => 'grade-6',
        'name' => 'Grade 6',
        'is_active' => true,
        'sort_order' => 6,
    ]);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', topicResiliencePayload([
            'grade_id' => $otherGrade->id,
            'subject_id' => $subject->id,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('subject_id');
});

it('rejects a task-type count assigned to an unselected task type', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicResilienceUser();
    ['grade' => $grade, 'subject' => $subject] = topicResilienceCatalog();

    $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', topicResiliencePayload([
            'grade_id' => $grade->id,
            'subject_id' => $subject->id,
            'task_count' => 4,
            'task_types' => ['single_choice'],
            'task_type_counts' => [
                'single_choice' => 3,
                'short_answer' => 1,
                'fill_blank' => 0,
            ],
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('task_types');
});
