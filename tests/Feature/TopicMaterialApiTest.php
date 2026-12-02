<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

function topicApiCatalog(): array
{
    $grade = EducationGrade::query()->create([
        'source_uuid' => 'grade-topic-api-5',
        'number' => 5,
        'code' => 'grade-5',
        'name' => 'Grade 5',
        'is_active' => true,
        'sort_order' => 5,
    ]);

    $subject = EducationSubject::query()->create([
        'source_uuid' => 'subject-topic-api-science',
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

function topicApiUser(): User
{
    $user = User::factory()->create();
    $plan = Plan::query()->create([
        'code' => 'topic-test',
        'name' => 'Topic Test',
        'price_minor' => 0,
        'currency' => 'UZS',
        'billing_period' => 'test',
        'duration_months' => 1,
        'is_public' => false,
        'is_active' => true,
        'is_recommended' => false,
        'sort_order' => 1,
    ]);
    $plan->features()->create(['feature_key' => 'topic', 'limit_value' => 100, 'unlimited' => false, 'period' => 'monthly']);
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

it('generates topic tasks with the safe fallback when ai key is missing', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicApiUser();
    ['grade' => $grade, 'subject' => $subject] = topicApiCatalog();

    $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_name' => 'Cars',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 4,
        'task_types' => ['single_choice', 'short_answer'],
        'task_type_counts' => [
            'single_choice' => 3,
            'short_answer' => 1,
            'fill_blank' => 0,
        ],
    ])->assertOk()
        ->assertJsonCount(4, 'data.tasks')
        ->assertJsonPath('data.metadata.topic', 'Cars')
        ->assertJsonPath('data.metadata.language', 'en')
        ->assertJsonPath('data.tasks.0.options.1', 'Not related');
});

it('accepts a generation language outside the interface locales', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicApiUser();
    ['grade' => $grade, 'subject' => $subject] = topicApiCatalog();

    $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_name' => 'Cars',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'fr',
        'difficulty' => 'mixed',
        'task_count' => 3,
        'task_types' => ['single_choice'],
        'task_type_counts' => [
            'single_choice' => 3,
            'short_answer' => 0,
            'fill_blank' => 0,
        ],
    ])->assertOk()
        ->assertJsonPath('data.metadata.language', 'fr')
        ->assertJsonCount(3, 'data.tasks');
});

it('rejects an unsupported generation language', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicApiUser();
    ['grade' => $grade, 'subject' => $subject] = topicApiCatalog();

    $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_name' => 'Cars',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'xx',
        'difficulty' => 'mixed',
        'task_count' => 3,
        'task_types' => ['single_choice'],
        'task_type_counts' => [
            'single_choice' => 3,
            'short_answer' => 0,
            'fill_blank' => 0,
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('language');
});

it('rejects fewer than three single choice tasks', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicApiUser();
    ['grade' => $grade, 'subject' => $subject] = topicApiCatalog();

    $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_name' => 'Cars',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 2,
        'task_types' => ['single_choice'],
        'task_type_counts' => [
            'single_choice' => 2,
            'short_answer' => 0,
            'fill_blank' => 0,
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('task_type_counts.single_choice');
});

it('rejects more single choice tasks than the per-type maximum', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicApiUser();
    ['grade' => $grade, 'subject' => $subject] = topicApiCatalog();

    $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_name' => 'Cars',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 51,
        'task_types' => ['single_choice'],
        'task_type_counts' => [
            'single_choice' => 51,
            'short_answer' => 0,
            'fill_blank' => 0,
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('task_type_counts.single_choice');
});

it('accepts the full one hundred task ceiling', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicApiUser();
    ['grade' => $grade, 'subject' => $subject] = topicApiCatalog();

    $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_name' => 'Cars',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 100,
        'task_types' => ['single_choice', 'short_answer', 'fill_blank'],
        'task_type_counts' => [
            'single_choice' => 50,
            'short_answer' => 25,
            'fill_blank' => 25,
        ],
    ])->assertOk()
        ->assertJsonCount(100, 'data.tasks');
});

it('sends compact task counts and explicit difficulty rules to the ai request', function (): void {
    config(['edugames.openai.topic_key' => 'test-topic-key']);

    Http::fake([
        'https://api.openai.com/v1/responses' => Http::response([
            'output_text' => json_encode([
                'tasks' => [
                    'single_choice__easy' => [
                        [
                            'prompt' => 'Which of these is a liquid?',
                            'answer' => 'Water.',
                            'options' => [
                                'Water.',
                                'Stone.',
                                'Wood.',
                                'Iron.',
                            ],
                        ],
                    ],
                    'single_choice__medium' => [
                        [
                            'prompt' => 'Which statement best explains evaporation?',
                            'answer' => 'Liquid turns into gas because heat increases particle motion.',
                            'options' => [
                                'Liquid turns into gas because heat increases particle motion.',
                                'Gas always turns into solid in warm air.',
                                'Water disappears without changing state.',
                                'Cold air creates new liquid from nothing.',
                            ],
                        ],
                    ],
                    'single_choice__hard' => [
                        [
                            'prompt' => 'Why do clothes dry faster in wind?',
                            'answer' => 'Wind moves moist air away, so evaporation continues faster.',
                            'options' => [
                                'Wind moves moist air away, so evaporation continues faster.',
                                'Wind changes water into ice first.',
                                'Wind removes color from the fabric.',
                                'Wind makes the cloth heavier.',
                            ],
                        ],
                    ],
                    'short_answer__easy' => [
                        [
                            'prompt' => 'Name one source of heat energy.',
                            'answer' => 'The Sun.',
                            'options' => [],
                        ],
                    ],
                    'fill_blank__medium' => [
                        [
                            'prompt' => 'In the water cycle, water vapor cools and forms clouds by ________.',
                            'answer' => 'condensation',
                            'options' => [],
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]),
    ]);

    $user = topicApiUser();
    ['grade' => $grade, 'subject' => $subject] = topicApiCatalog();

    $response = $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_name' => 'Water cycle',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 5,
        'task_types' => ['single_choice', 'short_answer', 'fill_blank'],
        'task_type_counts' => [
            'single_choice' => 3,
            'short_answer' => 1,
            'fill_blank' => 1,
        ],
    ]);

    completedAttempt($user, $response)
        ->assertOk()
        ->assertJsonPath('status', 'completed')
        ->assertJsonCount(5, 'data.tasks')
        ->assertJsonPath('data.config.task_type_counts.single_choice', 3)
        ->assertJsonPath('data.config.task_type_counts.short_answer', 1)
        ->assertJsonPath('data.config.task_type_counts.fill_blank', 1);

    Http::assertSent(function (Request $request): bool {
        if ($request->url() !== 'https://api.openai.com/v1/responses') {
            return false;
        }

        $payload = json_decode($request->body(), true);
        $userContent = json_decode(data_get($payload, 'input.1.content', '{}'), true);

        return str_contains((string) data_get($payload, 'input.0.content'), 'Difficulty sets how much thinking each task demands')
            && data_get($payload, 'model') === config('edugames.openai.model', 'gpt-4o-mini')
            && data_get($userContent, 'output_language') === 'English'
            && data_get($userContent, 'task_type_counts.single_choice') === 3
            && data_get($userContent, 'task_type_counts.short_answer') === 1
            && data_get($userContent, 'task_type_counts.fill_blank') === 1
            && data_get($userContent, 'difficulty_policy.mode') === 'mixed'
            && str_contains((string) data_get($userContent, 'difficulty_policy.directive'), 'distribution')
            && data_get($userContent, 'difficulty_policy.distribution.easy') === 2
            && data_get($userContent, 'difficulty_policy.distribution.medium') === 2
            && data_get($userContent, 'difficulty_policy.distribution.hard') === 1
            && ! array_key_exists('task_types', $userContent)
            && data_get($userContent, 'task_buckets') === [
                'single_choice__easy' => 1,
                'single_choice__medium' => 1,
                'single_choice__hard' => 1,
                'short_answer__easy' => 1,
                'fill_blank__medium' => 1,
            ]
            && str_contains((string) data_get($userContent, 'task_rules.single_choice'), 'Exactly 4 unique options');
    });
});

it('rejects topic generation when task count does not match task type totals', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicApiUser();
    ['grade' => $grade, 'subject' => $subject] = topicApiCatalog();

    $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_name' => 'Cars',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 5,
        'task_types' => ['single_choice', 'short_answer'],
        'task_type_counts' => [
            'single_choice' => 3,
            'short_answer' => 1,
            'fill_blank' => 0,
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('task_type_counts');
});

it('ignores a stale topic id and still generates tasks from the provided topic name', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = topicApiUser();
    ['grade' => $grade, 'subject' => $subject] = topicApiCatalog();

    $this->actingAs($user)->postJson('/api/v1/materials/topic/generate', [
        'topic_id' => 999999,
        'topic_name' => 'Cars',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 3,
        'task_types' => ['single_choice'],
        'task_type_counts' => [
            'single_choice' => 3,
            'short_answer' => 0,
            'fill_blank' => 0,
        ],
    ])->assertOk()
        ->assertJsonPath('data.config.topic_id', null)
        ->assertJsonPath('data.metadata.topic', 'Cars')
        ->assertJsonCount(3, 'data.tasks');
});
