<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\OnlineQuizSubject;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(EducationSeeder::class);
});

/**
 * The free ceiling for one surface. Every surface takes games.questions.free_max
 * except jeopardy, whose items exist only as categories x rows: its smallest
 * board at or above the public minimum is 3 x 4.
 */
function ceilingSurfaceMax(string $gameKey): int
{
    return $gameKey === GameContentService::GAME_JEOPARDY ? 12 : 10;
}

/**
 * The smallest step that still leaves a legal set one question over the cap.
 * A jeopardy board only grows a whole column or row at a time.
 */
function ceilingSurfaceStep(string $gameKey): int
{
    return $gameKey === GameContentService::GAME_JEOPARDY ? 3 : 1;
}

function ceilingQuestionRow(string $gameKey, array $template, int $index): array
{
    $suffix = sprintf('%03d', $index);

    return match ($gameKey) {
        GameContentService::GAME_MATCH_PAIRS => array_replace($template, [
            'left_text' => 'CAP-LEFT-'.$suffix,
            'right_text' => 'CAP-RIGHT-'.$suffix,
        ]),
        GameContentService::GAME_GROUPING => array_replace($template, [
            'text' => 'CAP-ELEMENT-'.$suffix,
        ]),
        GameContentService::GAME_TICKETS => array_replace($template, [
            'ticket' => intdiv($index - 1, 5) + 1,
            'question' => 'CAP-QUESTION-'.$suffix,
            'answer' => 'CAP-ANSWER-'.$suffix,
        ]),
        GameContentService::GAME_TRUE_FALSE => array_replace($template, [
            'prompt' => 'CAP-STATEMENT-'.$suffix,
            'correct_bool' => $index % 2 === 0,
        ]),
        default => array_replace($template, [
            'prompt' => 'CAP-PROMPT-'.$suffix,
            'correct_option' => 0,
            'options' => [
                ['text' => 'CAP-CORRECT-'.$suffix],
                ['text' => 'CAP-WRONG-A-'.$suffix],
                ['text' => 'CAP-WRONG-B-'.$suffix],
                ['text' => 'CAP-WRONG-C-'.$suffix],
            ],
        ]),
    };
}

/**
 * A validation-passing payload for any game holding exactly $count questions.
 * Jeopardy is rebuilt as a three-category board so the count stays a legal shape.
 */
function ceilingPayload(string $gameKey, int $count): array
{
    $payload = GameSetFactory::payload($gameKey);

    if ($gameKey === GameContentService::GAME_JEOPARDY) {
        $categories = ['Tarix', 'Geografiya', 'Matematika'];
        $rows = intdiv($count, count($categories));
        $questions = [];

        foreach ($categories as $category) {
            foreach (range(1, $rows) as $level) {
                $questions[] = [
                    'category' => $category,
                    'points' => $level * 100,
                    'content_type' => 'text',
                    'prompt' => 'CAP-PROMPT-'.$category.'-'.$level,
                    'answer' => 'CAP-ANSWER-'.$category.'-'.$level,
                ];
            }
        }

        return array_replace($payload, [
            'board_rows' => $rows,
            'point_step' => 100,
            'categories' => $categories,
            'questions' => $questions,
        ]);
    }

    $template = $payload['questions'][0];

    return array_replace($payload, [
        'questions' => array_map(
            fn (int $index): array => ceilingQuestionRow($gameKey, $template, $index),
            range(1, $count),
        ),
    ]);
}

function ceilingQuizPayload(int $count, array $overrides = []): array
{
    $gradeId = EducationGrade::query()->value('id');

    return array_replace([
        'name' => 'Ceiling viktorinasi',
        'description' => 'Savol shifti uchun',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'grade_ids' => [$gradeId],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => array_map(fn (int $index): array => [
            'question_text' => 'CAP-QUIZ-'.$index,
            'option_a' => 'A'.$index,
            'option_b' => 'B'.$index,
            'option_c' => 'C'.$index,
            'option_d' => 'D'.$index,
            'correct_option' => 1,
            'time_limit_sec' => 20,
            'points' => 1000,
        ], range(1, $count)),
    ], $overrides);
}

function ceilingPaidPlan(User $user, string $planCode = 'premium'): Subscription
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $now = now();

    $subscription = Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths((int) $plan->duration_months)->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    $user->unsetRelation('activeSubscription');

    return $subscription;
}

it('refuses a free plan set above the ceiling on every game surface', function () {
    foreach (array_keys((array) config('games.supported_games')) as $gameKey) {
        $owner = User::factory()->create();
        $over = ceilingSurfaceMax($gameKey) + ceilingSurfaceStep($gameKey);

        $this->actingAs($owner)
            ->post('/uz/games', ceilingPayload($gameKey, $over))
            ->assertSessionHasErrors('questions');
    }

    expect(ContentSet::query()->count())->toBe(0);
});

it('accepts a free plan set at the ceiling on every game surface', function () {
    foreach (array_keys((array) config('games.supported_games')) as $gameKey) {
        $owner = User::factory()->create();
        $cap = ceilingSurfaceMax($gameKey);

        $this->actingAs($owner)
            ->post('/uz/games', ceilingPayload($gameKey, $cap))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        expect((int) ContentSet::query()->where('owner_id', $owner->id)->value('items_count'))->toBe($cap);
    }
});

it('raises the jeopardy ceiling to the smallest board a free plan can publish', function () {
    // A flat ten would leave 3 x 3 = 9 as the only legal free board, one short of
    // the public minimum, so no free board could ever be published.
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', ceilingPayload(GameContentService::GAME_JEOPARDY, 12))
        ->assertSessionHasNoErrors();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    expect($set->items_count)->toBe(12)
        ->and($set->items_count)->toBeGreaterThanOrEqual(GameContentService::PUBLIC_MIN_ITEMS);
});

it('caps an online quiz subject like every other surface', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games/online-quiz/subjects', ceilingQuizPayload(11))
        ->assertSessionHasErrors('questions');

    expect(OnlineQuizSubject::query()->count())->toBe(0);

    $this->actingAs($owner)
        ->post('/uz/games/online-quiz/subjects', ceilingQuizPayload(10))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(OnlineQuizSubject::query()->firstOrFail()->questions()->count())->toBe(10);
});

it('refuses an eleventh online quiz question added one at a time but still saves an edit', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games/online-quiz/subjects', ceilingQuizPayload(10))
        ->assertSessionHasNoErrors();

    $subject = OnlineQuizSubject::query()->firstOrFail();
    $existing = $subject->questions()->orderBy('id')->firstOrFail();
    $url = '/uz/games/online-quiz/subjects/'.$subject->getKey().'/questions';

    $this->actingAs($owner)
        ->post($url, [
            'question_text' => 'Bittalab qo\'shilgan savol',
            'option_a' => 'A',
            'option_b' => 'B',
            'correct_option' => 0,
            'time_limit_sec' => 20,
            'points' => 1000,
        ])
        ->assertSessionHasErrors('questions');

    expect($subject->questions()->count())->toBe(10);

    $this->actingAs($owner)
        ->post($url, [
            'question_id' => $existing->getKey(),
            'question_text' => 'Tahrirlangan savol',
            'option_a' => 'A',
            'option_b' => 'B',
            'correct_option' => 0,
            'time_limit_sec' => 20,
            'points' => 1000,
        ])
        ->assertSessionHasNoErrors();

    expect($subject->questions()->count())->toBe(10)
        ->and($existing->fresh()->question_text)->toBe('Tahrirlangan savol');
});

it('lifts the ceiling to sixty on a paid plan for a game other than tug of war', function () {
    $owner = User::factory()->create();
    ceilingPaidPlan($owner);

    $this->actingAs($owner)
        ->post('/uz/games', ceilingPayload(GameContentService::GAME_BARABAN, 61))
        ->assertSessionHasErrors('questions');

    expect(ContentSet::query()->count())->toBe(0);

    $this->actingAs($owner)
        ->post('/uz/games', ceilingPayload(GameContentService::GAME_BARABAN, 60))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect((int) ContentSet::query()->latest('id')->value('items_count'))->toBe(60);
});

it('keeps an oversized set editable after the plan lapses but refuses to grow it', function () {
    $owner = User::factory()->create();
    ceilingPaidPlan($owner);

    $this->actingAs($owner)
        ->post('/uz/games', ceilingPayload(GameContentService::GAME_TRUE_FALSE, 20))
        ->assertSessionHasNoErrors();

    $set = ContentSet::query()->latest('id')->firstOrFail();
    expect($set->items_count)->toBe(20);

    Subscription::query()->where('user_id', $owner->id)->delete();
    $owner->unsetRelation('activeSubscription');

    $this->actingAs($owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, ceilingPayload(GameContentService::GAME_TRUE_FALSE, 20)))
        ->assertSessionHasNoErrors();

    $this->actingAs($owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, ceilingPayload(GameContentService::GAME_TRUE_FALSE, 21)))
        ->assertSessionHasErrors('questions');

    expect($set->fresh()->items_count)->toBe(20);
});

it('advertises the same ceiling to every builder that the form request enforces', function () {
    // Each builder states its ceiling in its own boot key; a builder left on the
    // global 100 would invite a set the server then refuses.
    $expected = [
        GameContentService::GAME_TUG_OF_WAR => 'max: 10',
        GameContentService::GAME_BARABAN => 'max: 10',
        GameContentService::GAME_TRUE_FALSE => 'max: 10',
        GameContentService::GAME_ODD_ONE_OUT => 'max: 10',
        GameContentService::GAME_MATCH_PAIRS => 'max: 10',
        GameContentService::GAME_GROUPING => '\u0022max_elements\u0022:10',
        GameContentService::GAME_JEOPARDY => '\u0022maxCells\u0022:12',
        GameContentService::GAME_TICKETS => '\u0022maxQuestions\u0022:10',
    ];

    $surfaces = array_keys((array) config('games.supported_games'));
    $covered = array_keys($expected);
    sort($surfaces);
    sort($covered);
    expect($covered)->toBe($surfaces);

    $owner = User::factory()->create();

    foreach ($expected as $gameKey => $needle) {
        $this->actingAs($owner)
            ->get('/uz/games/create?game='.str_replace('_', '-', $gameKey))
            ->assertOk()
            ->assertSee($needle, false);
    }
});

it('seeds a jeopardy board that already fits the free ceiling', function () {
    // Three default categories at the default five rows is a 15-cell board the
    // free plan could never save, so the create page opens on 3 x 4.
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->get('/uz/games/create?game=jeopardy')
        ->assertOk()
        ->assertSee('\u0022rows\u0022:4', false);

    ceilingPaidPlan($owner);

    $this->actingAs($owner)
        ->get('/uz/games/create?game=jeopardy')
        ->assertOk()
        ->assertSee('\u0022rows\u0022:5', false);
});
