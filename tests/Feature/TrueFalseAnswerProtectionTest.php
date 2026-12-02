<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Cache::flush();
    Storage::fake('local');
    keepBrowserSession($this);
});

function trueFalsePayload(array $overrides = []): array
{
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
    $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');

    $statements = [
        ['prompt' => 'Yer Quyosh atrofida aylanadi', 'correct_bool' => true],
        ['prompt' => 'Suv 200 darajada qaynaydi', 'correct_bool' => false],
        ['prompt' => 'Toshkent O\'zbekiston poytaxti', 'correct_bool' => true],
        ['prompt' => 'Baliqlar o\'pka bilan nafas oladi', 'correct_bool' => false],
        ['prompt' => 'Bir yilda 12 oy bor', 'correct_bool' => true],
    ];

    return array_replace([
        'game_key' => GameContentService::GAME_TRUE_FALSE,
        'title' => 'To\'g\'ri yoki noto\'g\'ri',
        'description' => 'Oddiy tasdiqlar to\'plami.',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'grade_ids' => [$gradeId],
        'subject_id' => (string) ($subject?->getKey() ?? 'other'),
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => array_map(fn (array $s): array => [
            'type' => 'yes_no',
            'prompt' => $s['prompt'],
            'correct_bool' => $s['correct_bool'],
        ], $statements),
    ], $overrides);
}

function createTrueFalseSet(User $owner, array $overrides = []): ContentSet
{
    test()->actingAs($owner)->post('/uz/games', trueFalsePayload($overrides));

    return ContentSet::query()->with('items')->firstOrFail();
}

it('never ships the correct answer to the true/false play screen', function (): void {
    $owner = User::factory()->create();
    $set = createTrueFalseSet($owner);

    $response = $this->actingAs($owner)
        ->get('/uz/games/true-false/'.$set->uuid)
        ->assertOk();

    $questions = app(GameContentService::class)->trueFalseQuestions($set, 'uz');

    expect($questions)->not->toBeEmpty();

    foreach ($questions as $question) {
        expect($question)->not->toHaveKey('answer')
            ->and($question)->toHaveKey('id');
    }

    expect($response->getContent())->not->toContain('"answer":');
});

it('grades a true/false answer on the server', function (): void {
    $owner = User::factory()->create();
    $set = createTrueFalseSet($owner);

    // Two different statements: one statement may only be graded once per pass.
    $trueItem = $set->items
        ->first(fn (ContentItem $i): bool => (bool) data_get($i->answer_payload, 'correct') === true);
    $falseItem = $set->items
        ->first(fn (ContentItem $i): bool => (bool) data_get($i->answer_payload, 'correct') === false);

    $this->actingAs($owner)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', [
            'question_id' => $trueItem->getKey(),
            'answer' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.correct', true);

    $this->actingAs($owner)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', [
            'question_id' => $falseItem->getKey(),
            'answer' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.correct', false);
});

it('refuses to grade the same statement twice, so the check is not an answer oracle', function (): void {
    $owner = User::factory()->create();
    $set = createTrueFalseSet($owner);
    $item = $set->items->first();

    // A guest on a public set is the worst case: without a one-attempt rule it
    // could send both values and read the answer off the second response.
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    $this->post('/uz/games/true-false/'.$set->uuid.'/check', [
        'question_id' => $item->getKey(),
        'answer' => true,
    ])->assertOk();

    $this->post('/uz/games/true-false/'.$set->uuid.'/check', [
        'question_id' => $item->getKey(),
        'answer' => false,
    ])->assertStatus(409);
});

it('starts a fresh pass when the play screen is loaded again', function (): void {
    $owner = User::factory()->create();
    $set = createTrueFalseSet($owner);
    $item = $set->items->first();

    $this->actingAs($owner)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', [
            'question_id' => $item->getKey(),
            'answer' => true,
        ])->assertOk();

    $this->actingAs($owner)->get('/uz/games/true-false/'.$set->uuid)->assertOk();

    $this->actingAs($owner)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', [
            'question_id' => $item->getKey(),
            'answer' => true,
        ])->assertOk();
});

it('reports an unknown question id as incorrect instead of leaking its existence', function (): void {
    $owner = User::factory()->create();
    $set = createTrueFalseSet($owner);

    $this->actingAs($owner)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', [
            'question_id' => 999999,
            'answer' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.correct', false);
});

it('refuses the true/false check on a private set for a non-owner', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = createTrueFalseSet($owner);
    $item = $set->items->first();

    $this->actingAs($stranger)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', [
            'question_id' => $item->getKey(),
            'answer' => true,
        ])
        ->assertForbidden();
});

it('rejects a true/false check payload that is not a boolean answer', function (): void {
    $owner = User::factory()->create();
    $set = createTrueFalseSet($owner);
    $item = $set->items->first();

    $this->actingAs($owner)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', [
            'question_id' => $item->getKey(),
            'answer' => 'maybe',
        ])
        ->assertJsonValidationErrors('answer');
});

it('starts a fresh pass on an in-page replay without a page load', function (): void {
    $owner = User::factory()->create();
    $set = createTrueFalseSet($owner);
    $item = $set->items->first();

    $this->actingAs($owner)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', [
            'question_id' => $item->getKey(),
            'answer' => true,
        ])->assertOk();

    // Same pass: the one-attempt rule still holds.
    $this->actingAs($owner)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', [
            'question_id' => $item->getKey(),
            'answer' => false,
        ])->assertStatus(409);

    $this->actingAs($owner)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/restart')
        ->assertOk()
        ->assertJsonPath('data.restarted', true);

    $this->actingAs($owner)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', [
            'question_id' => $item->getKey(),
            'answer' => true,
        ])->assertOk();
});

it('refuses a pass restart for a set the player cannot open', function (): void {
    $owner = User::factory()->create();
    $set = createTrueFalseSet($owner);

    $this->actingAs(User::factory()->create())
        ->postJson('/uz/games/true-false/'.$set->uuid.'/restart')
        ->assertForbidden();
});
