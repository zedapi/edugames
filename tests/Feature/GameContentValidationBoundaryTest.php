<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

if (! function_exists('qaGamePayload')) {
    function qaManyQuestions(int $count = 10): array
    {
        return array_map(fn (int $i): array => [
            'type' => 'test',
            'prompt' => 'Savol '.($i + 1),
            'correct_option' => 1,
            'options' => [
                ['text' => 'A'.$i],
                ['text' => 'B'.$i],
                ['text' => 'C'.$i],
                ['text' => 'D'.$i],
            ],
        ], range(0, $count - 1));
    }

    function qaGamePayload(array $overrides = []): array
    {
        $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
        $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');
        $subjectId = $subject?->getKey() ?? EducationSubject::query()->value('id');

        return array_replace_recursive([
            'title' => 'Arqon tortish to\'plami',
            'description' => 'QA test to\'plami: sinov uchun tayyorlangan savollar.',
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'language' => 'uz',
            'grade_id' => $gradeId,
            'subject_id' => $subjectId,
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
            'questions' => qaManyQuestions(10),
        ], $overrides);
    }
}

it('rejects a question that carries more than the four allowed options', function (): void {
    $user = User::factory()->create();
    $payload = qaGamePayload(['subject_id' => 'other']);
    $payload['questions'][0]['options'][] = ['text' => 'Fifth option'];

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('questions.0.options');

    expect(ContentSet::query()->count())->toBe(0);
});

it('rejects an unsupported game key', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', qaGamePayload([
            'game_key' => 'not_a_real_game',
            'subject_id' => 'other',
        ]))
        ->assertSessionHasErrors('game_key');

    expect(ContentSet::query()->count())->toBe(0);
});

it('rejects a set that selects no grade', function (): void {
    $user = User::factory()->create();
    $payload = qaGamePayload(['subject_id' => 'other']);
    unset($payload['grade_id']);

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('grade_ids');

    expect(ContentSet::query()->count())->toBe(0);
});

it('rejects a question whose type is not an allowed enum value', function (): void {
    $user = User::factory()->create();
    $payload = qaGamePayload(['subject_id' => 'other']);
    $payload['questions'][0]['type'] = 'multiple_guess';

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('questions.0.type');

    expect(ContentSet::query()->count())->toBe(0);
});

it('accepts a content set authored in an ISO 639-1 language that is not a UI locale', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', qaGamePayload([
            'language' => 'sw',
            'subject_id' => 'other',
        ]))
        ->assertSessionHasNoErrors();

    expect(ContentSet::query()->value('language'))->toBe('sw');
});

it('normalizes a regional content-set language to its ISO 639-1 base code', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', qaGamePayload([
            'language' => 'ZH_cn',
            'subject_id' => 'other',
        ]))
        ->assertSessionHasNoErrors();

    expect(ContentSet::query()->value('language'))->toBe('zh');
});

it('rejects a content-set language that is not a real ISO 639-1 code', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', qaGamePayload([
            'language' => 'zz',
            'subject_id' => 'other',
        ]))
        ->assertSessionHasErrors('language');

    expect(ContentSet::query()->count())->toBe(0);
});

it('accepts a title at the length the builder allows the author to type', function (string $gameKey): void {
    $user = User::factory()->create();

    // A true/false set only accepts boolean statements, so its questions are
    // authored as such rather than as the shared multiple-choice fixture.
    $questions = $gameKey === GameContentService::GAME_TRUE_FALSE
        ? array_map(fn (int $i): array => [
            'type' => 'yes_no',
            'prompt' => 'Savol '.($i + 1),
            'correct_bool' => $i % 2,
        ], range(0, 9))
        : qaManyQuestions(10);

    $this->actingAs($user)
        ->post('/uz/games', qaGamePayload([
            'game_key' => $gameKey,
            'title' => str_repeat('a', 150),
            'description' => str_repeat('b', 300),
            'subject_id' => 'other',
            'questions' => $questions,
        ]))
        ->assertSessionHasNoErrors();

    expect(ContentSet::query()->count())->toBe(1);
})->with([
    GameContentService::GAME_TUG_OF_WAR,
    GameContentService::GAME_BARABAN,
    GameContentService::GAME_TRUE_FALSE,
]);

it('rejects a title longer than the shared 150 character ceiling', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', qaGamePayload([
            'title' => str_repeat('a', 151),
            'subject_id' => 'other',
        ]))
        ->assertSessionHasErrors('title');

    expect(ContentSet::query()->count())->toBe(0);
});

it('rejects a description longer than the shared 300 character ceiling', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', qaGamePayload([
            'description' => str_repeat('b', 301),
            'subject_id' => 'other',
        ]))
        ->assertSessionHasErrors('description');

    expect(ContentSet::query()->count())->toBe(0);
});

it('keeps a set updatable at the same title and description ceilings it was created with', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->post('/uz/games', qaGamePayload([
        'title' => str_repeat('a', 150),
        'description' => str_repeat('b', 300),
        'subject_id' => 'other',
    ]));

    $set = ContentSet::query()->firstOrFail();

    $this->actingAs($user)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, qaGamePayload([
            'title' => str_repeat('c', 150),
            'description' => str_repeat('d', 300),
            'subject_id' => 'other',
        ])))
        ->assertSessionHasNoErrors();

    expect($set->fresh()->title)->toBe(str_repeat('c', 150));
});

it('accepts editing a content set into a non-UI ISO 639-1 language', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->post('/uz/games', qaGamePayload(['subject_id' => 'other']));

    $set = ContentSet::query()->firstOrFail();

    $this->actingAs($user)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, qaGamePayload([
            'language' => 'sw',
            'subject_id' => 'other',
        ])))
        ->assertSessionHasNoErrors();

    expect($set->fresh()->language)->toBe('sw');
});

it('rejects a multiple-choice question inside a true/false set', function (): void {
    $user = User::factory()->create();

    $payload = qaGamePayload([
        'game_key' => GameContentService::GAME_TRUE_FALSE,
        'questions' => [
            ['type' => 'yes_no', 'prompt' => 'Yer yumaloq.', 'correct_bool' => 1],
            [
                'type' => 'test',
                'prompt' => 'Poytaxt qayer?',
                'correct_option' => 0,
                'options' => [['text' => 'Toshkent'], ['text' => 'Samarqand']],
            ],
        ],
    ]);

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('questions.1.type');

    expect(ContentSet::query()->count())->toBe(0);
});

it('keeps accepting multiple-choice questions for other game keys', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', qaGamePayload(['subject_id' => 'other']))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(ContentSet::query()->count())->toBe(1);
});
