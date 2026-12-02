<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\EducationTopic;
use App\Models\Plan;
use App\Models\SavedItem;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

function flattenMaterialKeys(array $items, string $prefix = ''): array
{
    $keys = [];

    foreach ($items as $key => $value) {
        $full = $prefix === '' ? $key : $prefix.'.'.$key;

        if (is_array($value)) {
            $keys = array_merge($keys, flattenMaterialKeys($value, $full));

            continue;
        }

        $keys[] = $full;
    }

    sort($keys);

    return $keys;
}

function materialBugPlan(User $user, array $features = ['crossword', 'worksheet', 'math_crossword', 'topic']): void
{
    $plan = Plan::query()->create([
        'code' => 'material-bug-test',
        'name' => 'Material bug test',
        'price_minor' => 0,
        'currency' => 'UZS',
        'billing_period' => 'test',
        'duration_months' => 1,
        'is_public' => false,
        'is_active' => true,
        'is_recommended' => false,
        'sort_order' => 1,
    ]);

    foreach ($features as $feature) {
        $plan->features()->create(['feature_key' => $feature, 'limit_value' => 20, 'unlimited' => false, 'period' => 'monthly']);
    }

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
}

function materialTopicCatalog(): array
{
    $grade = EducationGrade::query()->create([
        'source_uuid' => 'grade-bug-5',
        'number' => 5,
        'code' => 'grade-5',
        'name' => '5-sinf',
        'is_active' => true,
        'sort_order' => 5,
    ]);

    $subject = EducationSubject::query()->create([
        'source_uuid' => 'subject-bug-math',
        'grade_id' => $grade->id,
        'code' => 'math-5',
        'name' => 'Matematika',
        'slug' => 'matematika-5',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $topic = EducationTopic::query()->create([
        'source_uuid' => 'topic-bug-coordinate-ray',
        'subject_id' => $subject->id,
        'grade_id' => $grade->id,
        'grade_number' => 5,
        'quarter' => 2,
        'week' => 5,
        'name' => 'Koordinata nuri',
        'slug' => 'koordinata-nuri-5',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    return compact('grade', 'subject', 'topic');
}

it('does not auto-generate worksheets on the create page', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/materials/worksheet/create')
        ->assertOk()
        ->assertSee('Parametrlarni tanlab', false)
        ->assertSee('x-if="hasProblems()"', false)
        ->assertDontSee('<div x-show="hasProblems()" class="material-print-area worksheet-a4-page mx-auto"', false)
        ->assertDontSee('this.generate(false)', false);
});

it('uses distinct generated thumbnails on the material hub', function (): void {
    $user = User::factory()->create();

    $html = $this->actingAs($user)
        ->get('/uz/materials')
        ->assertOk()
        ->getContent();

    preg_match_all('/<article class="material-hub-card.*?<\/article>/s', $html, $matches);

    $mathCard = collect($matches[0])
        ->first(fn (string $card): bool => str_contains($card, (string) __('materials.math_crossword_card_title')));

    expect($mathCard)->not->toBeNull()
        ->and($mathCard)->toContain('images/materials/ede216ee-29dd-5166-8e4a-19b178cca2c7.webp')
        ->and($mathCard)->not->toContain('images/materials/44a7fd34-6158-5c4d-b0c9-f973de214462.webp');
});

it('keeps material print stylesheet from reserving app chrome space', function (): void {
    $css = file_get_contents(resource_path('css/materials.css'));

    expect($css)->toContain('.app-sidebar')
        ->and($css)->toContain('.mobile-bottom-nav')
        ->and($css)->toContain('width: 100% !important;')
        ->and($css)->toContain('margin-inline-start: 0 !important;');
});

it('keeps worksheet and topic view actions out of create pages and shows them on saved views', function (): void {
    $user = User::factory()->create();
    ['grade' => $grade, 'subject' => $subject, 'topic' => $topic] = materialTopicCatalog();

    $this->actingAs($user)
        ->get('/uz/materials/worksheet/create')
        ->assertOk()
        ->assertDontSeeText("Javoblarni ko'rsat")
        ->assertDontSeeText('Javoblari bilan yuklab olish')
        ->assertDontSeeText('PDF yuklab olish')
        ->assertDontSeeText('Chop etish');

    $worksheet = SavedItem::query()->create([
        'user_id' => $user->id,
        'item_type' => 'worksheet',
        'title' => 'Matematika',
        'payload' => [
            'version' => 1,
            'data' => [
                'config' => [
                    'operation' => 'addition',
                    'first_digits' => 2,
                    'second_digits' => 2,
                    'problem_count' => 1,
                ],
                'problems' => [
                    ['number' => 1, 'a' => 12, 'b' => 34, 'operator' => '+', 'answer' => 46],
                ],
                'metadata' => [
                    'topic' => 'Matematika',
                    'operation' => 'addition',
                    'problemCount' => 1,
                    'generatedAt' => now()->toIso8601String(),
                ],
            ],
        ],
        'metadata' => ['topic' => 'Matematika'],
    ]);

    $this->actingAs($user)
        ->get('/uz/materials/worksheet/'.$worksheet->uuid)
        ->assertOk()
        ->assertSee('x-model="showAnswers"', false)
        ->assertSee('worksheet-answer-input', false)
        ->assertSee('x-model="pdfAnswersIncluded" checked', false)
        ->assertDontSeeText("Javoblarni ko'rsat")
        ->assertDontSeeText('Javoblari bilan yuklab olish')
        ->assertSeeText('PDF yuklab olish')
        ->assertSeeText('Chop etish');

    $this->actingAs($user)
        ->get('/uz/materials/topic/create')
        ->assertOk()
        ->assertDontSeeText("Javoblarni ko'rsat")
        ->assertDontSeeText('Javoblari bilan yuklab olish')
        ->assertDontSeeText('PDF yuklab olish')
        ->assertDontSeeText('Chop etish');

    $topicSaved = SavedItem::query()->create([
        'user_id' => $user->id,
        'item_type' => 'topic',
        'title' => $topic->name,
        'payload' => [
            'version' => 1,
            'data' => [
                'config' => [
                    'grade_id' => $grade->id,
                    'grade_label' => $grade->name,
                    'subject_id' => $subject->id,
                    'subject_name' => $subject->name,
                    'topic_id' => $topic->id,
                    'topic_name' => $topic->name,
                    'language' => 'uz',
                    'difficulty' => 'mixed',
                    'task_count' => 1,
                    'task_types' => ['single_choice'],
                    'task_type_counts' => ['single_choice' => 1, 'short_answer' => 0, 'fill_blank' => 0],
                ],
                'tasks' => [
                    [
                        'number' => 1,
                        'type' => 'single_choice',
                        'prompt' => 'Koordinata nurining boshlanish nuqtasi qanday ataladi?',
                        'answer' => 'Sanoq boshi',
                        'options' => ['Sanoq boshi', 'Kesma', 'Radius', 'Perimetr'],
                    ],
                ],
                'metadata' => [
                    'topic' => $topic->name,
                    'subject' => $subject->name,
                    'grade' => $grade->name,
                    'language' => 'uz',
                    'taskCount' => 1,
                    'generatedAt' => now()->toIso8601String(),
                ],
            ],
        ],
        'metadata' => ['topic' => $topic->name],
    ]);

    $this->actingAs($user)
        ->get('/uz/materials/topic/'.$topicSaved->uuid)
        ->assertOk()
        ->assertSeeText("Javoblarni ko'rsat")
        ->assertSeeText('Javoblari bilan yuklab olish')
        ->assertSee('x-model="pdfWithAnswers"', false)
        ->assertSee('openPdfModal()', false)
        ->assertSee('topic-preview-shell', false)
        ->assertSeeText('PDF yuklab olish')
        ->assertSeeText('Chop etish');
});

it('keeps crossword view actions out of the create page and shows them on saved view', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/materials/crossword/create')
        ->assertOk()
        ->assertDontSeeText("Javoblarni ko'rsat")
        ->assertDontSeeText('PDF yuklab olish')
        ->assertDontSeeText('Chop etish');

    $saved = SavedItem::query()->create([
        'user_id' => $user->id,
        'item_type' => 'crossword',
        'title' => 'Biologiya',
        'payload' => [
            'version' => 3,
            'builder' => [
                'topic' => 'Biologiya',
                'word_count' => 5,
                'custom_words' => [],
            ],
            'data' => [
                'grid' => [
                    'width' => 3,
                    'height' => 3,
                    'cells' => [
                        ['G', 'E', 'N'],
                        [null, null, null],
                        [null, null, null],
                    ],
                    'words' => [
                        ['word' => 'GEN', 'clue' => 'Meros birligi', 'x' => 0, 'y' => 0, 'direction' => 'across', 'length' => 3, 'number' => 1],
                    ],
                    'unplacedWords' => [],
                ],
                'clues' => [
                    'across' => [
                        ['number' => 1, 'clue' => 'Meros birligi', 'word' => 'GEN'],
                    ],
                    'down' => [],
                ],
                'metadata' => [
                    'topic' => 'Biologiya',
                    'wordCount' => 5,
                    'placedWordCount' => 1,
                    'generatedAt' => now()->toIso8601String(),
                ],
            ],
        ],
        'metadata' => ['topic' => 'Biologiya'],
    ]);

    $this->actingAs($user)
        ->get('/uz/materials/crossword/'.$saved->uuid)
        ->assertOk()
        ->assertSee('x-model="showAnswers"', false)
        ->assertSee('x-model="pdfAnswersIncluded" checked', false)
        ->assertDontSeeText("Javoblarni ko'rsat")
        ->assertDontSeeText('Javoblari bilan yuklab olish')
        ->assertSeeText('PDF yuklab olish')
        ->assertSeeText('Chop etish');
});

it('keeps math crossword view actions out of the create page and shows them on saved view', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/materials/math-crossword/create')
        ->assertOk()
        ->assertDontSeeText("Javoblarni ko'rsat")
        ->assertDontSeeText('PDF yuklab olish')
        ->assertDontSeeText('Chop etish');

    $saved = SavedItem::query()->create([
        'user_id' => $user->id,
        'item_type' => 'math-crossword',
        'title' => 'Matematik krossvord',
        'payload' => [
            'version' => 1,
            'builder' => [
                'operations' => ['addition'],
                'digits' => 1,
                'question_count' => 15,
                'hide_mode' => 'random',
            ],
            'data' => [
                'grid' => [
                    'width' => 5,
                    'height' => 1,
                    'cells' => [['12', '+', '3', '=', '15']],
                    'words' => [
                        ['word' => '12+3=15', 'clue' => '__ + 3 = __', 'x' => 0, 'y' => 0, 'direction' => 'across', 'length' => 5, 'number' => 1, 'operation' => 'addition'],
                    ],
                    'unplacedWords' => [],
                    'hiddenCells' => ['0:0', '0:4'],
                ],
                'clues' => [
                    'across' => [
                        ['number' => 1, 'clue' => '__ + 3 = __', 'word' => '12+3=15', 'operation' => 'addition'],
                    ],
                    'down' => [],
                ],
                'config' => [
                    'operations' => ['addition'],
                    'digits' => 1,
                    'question_count' => 15,
                    'hide_mode' => 'random',
                ],
                'metadata' => [
                    'topic' => 'Matematik krossvord',
                    'questionCount' => 15,
                    'placedQuestionCount' => 1,
                    'operations' => ['addition'],
                    'digits' => 1,
                    'hideMode' => 'random',
                    'generatedAt' => now()->toIso8601String(),
                ],
            ],
        ],
        'metadata' => ['topic' => 'Matematik krossvord'],
    ]);

    $mapped = app(\App\Services\Materials\SavedMaterialService::class)->map($saved);

    expect(data_get($mapped, 'payload.data.grid.cells.0.0'))->toBe('12')
        ->and(data_get($mapped, 'payload.data.grid.cells.0.4'))->toBe('15');

    $this->actingAs($user)
        ->get('/uz/materials/math-crossword/'.$saved->uuid)
        ->assertOk()
        ->assertSee('x-text="data?.metadata?.topic || labels.title"', false)
        ->assertSee('x-model="showAnswers"', false)
        ->assertSee('x-model="pdfAnswersIncluded" checked', false)
        ->assertSee('crossword-cell-input--math', false)
        ->assertDontSee('crossword-stage-clues', false)
        ->assertDontSee('crossword-cell-number', false)
        ->assertSeeText('PDF yuklab olish')
        ->assertSeeText('Chop etish');
});

it('keeps materials translations aligned across supported locales', function (): void {
    $expected = flattenMaterialKeys(require lang_path('en/materials.php'));

    foreach (['uz', 'ru', 'de', 'es'] as $locale) {
        $actual = flattenMaterialKeys(require lang_path($locale.'/materials.php'));
        expect($actual)->toEqual($expected);
    }
});

it('rejects saving an incomplete crossword payload', function (): void {
    $user = User::factory()->create();
    materialBugPlan($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'crossword',
            'title' => 'Empty crossword',
            'payload' => ['version' => 3, 'data' => ['grid' => ['words' => []]]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payload');
});

it('rejects saving an incomplete math crossword payload', function (): void {
    $user = User::factory()->create();
    materialBugPlan($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'math-crossword',
            'title' => 'Empty math crossword',
            'payload' => [
                'version' => 1,
                'data' => [
                    'grid' => [
                        'words' => [
                            ['word' => '1+2=3', 'clue' => '_ + 2 = 3', 'x' => 0, 'y' => 0, 'direction' => 'across'],
                        ],
                        'hiddenCells' => [],
                    ],
                ],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payload');
});

it('updates an existing crossword instead of duplicating repeated saves', function (): void {
    $user = User::factory()->create();
    materialBugPlan($user);
    $payload = [
        'version' => 3,
        'builder' => [
            'topic' => "O'zbekiston shaharlari",
            'word_count' => 2,
            'custom_words' => [],
        ],
        'data' => [
            'grid' => [
                'width' => 8,
                'height' => 8,
                'cells' => [
                    ['T', null, null, null, null, null, null, null],
                    ['O', null, null, null, null, null, null, null],
                    ['S', null, null, null, null, null, null, null],
                    ['H', null, null, null, null, null, null, null],
                    ['K', null, null, null, null, null, null, null],
                    ['E', null, null, null, null, null, null, null],
                    ['N', null, null, null, null, null, null, null],
                    ['T', null, null, null, null, null, null, null],
                ],
                'words' => [
                    ['word' => 'TOSHKENT', 'clue' => "O'zbekiston poytaxti", 'x' => 0, 'y' => 0, 'direction' => 'down', 'length' => 8, 'number' => 1],
                ],
                'unplacedWords' => [],
            ],
            'clues' => [
                'across' => [],
                'down' => [
                    ['number' => 1, 'clue' => "O'zbekiston poytaxti", 'word' => 'TOSHKENT'],
                ],
            ],
            'metadata' => [
                'topic' => "O'zbekiston shaharlari",
                'wordCount' => 2,
                'placedWordCount' => 1,
                'generatedAt' => now()->toIso8601String(),
            ],
        ],
    ];

    $createResponse = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'crossword',
            'title' => "O'zbekiston shaharlari",
            'payload' => $payload,
        ])
        ->assertOk();

    $created = $createResponse->json('data');

    expect(array_key_exists('payload', $created))->toBeFalse();

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'crossword',
            'saved_uuid' => $created['uuid'],
            'title' => "O'zbekiston shaharlari yangilandi",
            'payload' => $payload,
        ])
        ->assertOk()
        ->assertJsonPath('data.uuid', $created['uuid'])
        ->assertJsonPath('data.title', "O'zbekiston shaharlari yangilandi");

    expect(SavedItem::query()
        ->where('user_id', $user->id)
        ->where('item_type', 'crossword')
        ->count())->toBe(1);
});

it('normalizes legacy bottom-start vertical crossword words before rendering saved views', function (): void {
    $user = User::factory()->create();
    $saved = SavedItem::query()->create([
        'user_id' => $user->id,
        'item_type' => 'crossword',
        'title' => 'Legacy crossword',
        'payload' => [
            'version' => 3,
            'builder' => ['topic' => 'Legacy crossword', 'word_count' => 1, 'custom_words' => []],
            'data' => [
                'grid' => [
                    'width' => 1,
                    'height' => 6,
                    'cells' => [
                        ['X'],
                        ['A'],
                        ['Z'],
                        ['Z'],
                        ['I'],
                        ['J'],
                    ],
                    'words' => [
                        ['word' => 'JIZZAX', 'clue' => 'Markaziy shahar', 'x' => 0, 'y' => 5, 'direction' => 'down', 'length' => 6, 'number' => 1],
                    ],
                    'unplacedWords' => [],
                ],
                'clues' => [
                    'across' => [],
                    'down' => [
                        ['number' => 1, 'clue' => 'Markaziy shahar', 'word' => 'JIZZAX'],
                    ],
                ],
                'metadata' => [
                    'topic' => 'Legacy crossword',
                    'wordCount' => 1,
                    'placedWordCount' => 1,
                    'generatedAt' => now()->toIso8601String(),
                ],
            ],
        ],
        'metadata' => ['topic' => 'Legacy crossword'],
    ]);

    $mapped = app(\App\Services\Materials\SavedMaterialService::class)->map($saved);

    expect(data_get($mapped, 'payload.data.grid.words.0.y'))->toBe(0)
        ->and(collect(data_get($mapped, 'payload.data.grid.cells'))->pluck(0)->all())->toBe(['J', 'I', 'Z', 'Z', 'A', 'X']);

    $this->actingAs($user)
        ->get('/uz/materials/crossword/'.$saved->uuid)
        ->assertOk()
        ->assertSee('JIZZAX', false);
});

it('rewrites reversed vertical crossword cells into top to bottom word order', function (): void {
    $user = User::factory()->create();
    $saved = SavedItem::query()->create([
        'user_id' => $user->id,
        'item_type' => 'crossword',
        'title' => "Farg'ona crossword",
        'payload' => [
            'version' => 3,
            'builder' => ['topic' => "Farg'ona crossword", 'word_count' => 1, 'custom_words' => []],
            'data' => [
                'grid' => [
                    'width' => 1,
                    'height' => 7,
                    'cells' => [
                        ['A'],
                        ['N'],
                        ['O'],
                        ["G'"],
                        ['R'],
                        ['A'],
                        ['F'],
                    ],
                    'words' => [
                        ['word' => "FARG'ONA", 'clue' => "Farg'ona vodiysining markazi", 'x' => 0, 'y' => 6, 'direction' => 'down', 'length' => 7, 'number' => 5],
                    ],
                    'unplacedWords' => [],
                ],
                'clues' => [
                    'across' => [],
                    'down' => [
                        ['number' => 5, 'clue' => "Farg'ona vodiysining markazi", 'word' => "FARG'ONA"],
                    ],
                ],
                'metadata' => [
                    'topic' => "Farg'ona crossword",
                    'wordCount' => 1,
                    'placedWordCount' => 1,
                    'generatedAt' => now()->toIso8601String(),
                ],
            ],
        ],
        'metadata' => ['topic' => "Farg'ona crossword"],
    ]);

    $mapped = app(\App\Services\Materials\SavedMaterialService::class)->map($saved);

    expect(data_get($mapped, 'payload.data.grid.words.0.y'))->toBe(0)
        ->and(collect(data_get($mapped, 'payload.data.grid.cells'))->pluck(0)->all())->toBe(['F', 'A', 'R', "G'", 'O', 'N', 'A']);
});

it('saves topic generation and returns a uuid view url', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = User::factory()->create();
    materialBugPlan($user, ['topic']);
    ['grade' => $grade, 'subject' => $subject, 'topic' => $topic] = materialTopicCatalog();

    $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', [
            'grade_id' => $grade->id,
            'grade_label' => $grade->name,
            'subject_id' => $subject->id,
            'subject_name' => $subject->name,
            'topic_id' => $topic->id,
            'topic_name' => $topic->name,
            'language' => 'uz',
            'difficulty' => 'medium',
            'task_count' => 5,
            'task_types' => ['single_choice', 'short_answer', 'fill_blank'],
            'task_type_counts' => [
                'single_choice' => 3,
                'short_answer' => 1,
                'fill_blank' => 1,
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.metadata.topic', $topic->name)
        ->assertJsonPath('data.metadata.language', 'uz')
        ->assertJsonStructure(['saved' => ['uuid'], 'view_url']);
});

it('returns saved uuids for generated crossword, worksheet, and math crossword materials', function (): void {
    $user = User::factory()->create();
    materialBugPlan($user, ['crossword', 'worksheet', 'math_crossword']);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/crossword/generate', [
            'topic' => 'Matematika',
            'word_count' => 5,
            'save_generated' => true,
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
        ->assertJsonStructure(['saved' => ['uuid'], 'view_url']);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/worksheet/generate', [
            'operation' => 'addition',
            'first_digits' => 2,
            'second_digits' => 2,
            'problem_count' => 12,
            'save_generated' => true,
        ])
        ->assertOk()
        ->assertJsonStructure(['saved' => ['uuid'], 'view_url']);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/math-crossword/generate', [
            'operations' => ['addition', 'subtraction'],
            'digits' => 2,
            'question_count' => 15,
            'hide_mode' => 'random',
            'save_generated' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.config.hide_mode', 'random')
        ->assertJsonPath('data.config.operations', ['addition', 'subtraction'])
        ->assertJsonStructure(['saved' => ['uuid'], 'view_url']);
});

it('stores a new education topic for the material modal flow', function (): void {
    $user = User::factory()->create();
    ['grade' => $grade, 'subject' => $subject] = materialTopicCatalog();

    $this->actingAs($user)
        ->postJson('/api/v1/materials/education-topics', [
            'grade_id' => $grade->id,
            'subject_id' => $subject->id,
            'name' => 'Kasrlarni taqqoslash',
            'quarter' => 3,
            'week' => 9,
            'locale' => 'uz',
        ])
        ->assertOk()
        ->assertJsonPath('data.label', 'Kasrlarni taqqoslash')
        ->assertJsonPath('data.quarter', 3)
        ->assertJsonPath('data.week', 9);

    expect(EducationTopic::query()
        ->where('subject_id', $subject->id)
        ->where('grade_id', $grade->id)
        ->where('name', 'Kasrlarni taqqoslash')
        ->exists())->toBeTrue();
});
