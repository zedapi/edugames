<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\FreeGameRanking;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSessionState;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    $this->sessionId = Str::random(40);
    keepBrowserSession($this, $this->sessionId);
});

function oddOneOutSet(int $questions = 12): ContentSet
{
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_ODD_ONE_OUT, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'questions' => array_map(fn (int $i): array => [
            'type' => 'test',
            'prompt' => sprintf('Qaysi biri ortiqcha %02d?', $i),
            'correct_option' => $i % 4,
            'options' => [
                ['text' => sprintf('Alpha %02d', $i)],
                ['text' => sprintf('Bravo %02d', $i)],
                ['text' => sprintf('Charlie %02d', $i)],
                ['text' => sprintf('Delta %02d', $i)],
            ],
        ], range(1, min($questions, 10))),
    ]);

    foreach ($set->items->take(max($questions - 10, 0)) as $source) {
        $copy = $source->replicate();
        $copy->sort_order = $source->sort_order + 100;
        $copy->save();

        foreach ($source->options as $option) {
            $copy->options()->save($option->replicate());
        }
    }

    Auth::logout();

    return $set->refresh();
}

function oddOneOutSession(string $sessionId): Store
{
    return new Store('odd-one-out-test', new ArraySessionHandler(120), $sessionId);
}

function oddOneOutOpenRound(ContentSet $set, string $sessionId): array
{
    $questions = app(GameContentService::class)->oddOneOutQuestions($set, 'uz');
    app(GameContentService::class)->resetOddOneOutPass($set, oddOneOutSession($sessionId), array_column($questions, 'id'));

    return $questions;
}

function oddOneOutCorrectOptionId(int $questionId): int
{
    return (int) ContentItem::query()->findOrFail($questionId)->options()->where('is_correct', true)->value('id');
}

function oddOneOutBrowserHeaders(): array
{
    return [
        'X-Requested-With' => 'XMLHttpRequest',
        'User-Agent' => 'Mozilla/5.0 Feature Test',
        'Origin' => 'http://localhost',
        'Sec-Fetch-Site' => 'same-origin',
    ];
}

function oddOneOutCheck(object $test, ContentSet $set, int $questionId, int $optionId)
{
    return $test->withHeaders(oddOneOutBrowserHeaders())->postJson('/uz/games/odd-one-out/'.$set->uuid.'/check', [
        'question_id' => $questionId,
        'option_id' => $optionId,
    ]);
}

it('serves ten questions of four options from a twelve-question set without naming the answer', function (): void {
    $set = oddOneOutSet(12);

    $questions = app(GameContentService::class)->oddOneOutQuestions($set, 'uz');
    $json = json_encode($questions, JSON_THROW_ON_ERROR);

    expect($questions)->toHaveCount(10);

    foreach ($questions as $question) {
        expect($question['options'])->toHaveCount(4);
    }

    expect($json)->not->toContain('is_correct')
        ->and($json)->not->toContain('"h"')
        ->and($json)->not->toContain('correct');
});

it('serves every question of a set smaller than the round', function (): void {
    expect(app(GameContentService::class)->oddOneOutQuestions(oddOneOutSet(5), 'uz'))->toHaveCount(5);
});

it('shuffles the options between two builds of the same set', function (): void {
    $set = oddOneOutSet(12);
    $service = app(GameContentService::class);

    $orders = fn (array $questions): array => collect($questions)
        ->mapWithKeys(fn (array $question): array => [$question['id'] => array_column($question['options'], 'id')])
        ->all();

    $first = $orders($service->oddOneOutQuestions($set, 'uz'));
    $second = $orders($service->oddOneOutQuestions($set, 'uz'));
    $shared = array_intersect_key($first, $second);

    expect($shared)->not->toBeEmpty()
        ->and(collect($shared)->contains(fn (array $order, int $id): bool => $order !== $second[$id]))->toBeTrue();
});

it('grades a correct pick and returns the correct option id', function (): void {
    $set = oddOneOutSet();
    $question = oddOneOutOpenRound($set, $this->sessionId)[0];
    $correctId = oddOneOutCorrectOptionId($question['id']);

    oddOneOutCheck($this, $set, $question['id'], $correctId)
        ->assertOk()
        ->assertJsonPath('data.correct', true)
        ->assertJsonPath('data.correct_option_id', $correctId)
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
});

it('refuses a check request that is not from the game page and grades nothing', function (): void {
    $set = oddOneOutSet();
    $questions = oddOneOutOpenRound($set, $this->sessionId);
    $question = $questions[0];

    $this->postJson('/uz/games/odd-one-out/'.$set->uuid.'/check', [
        'question_id' => $question['id'],
        'option_id' => $question['options'][0]['id'],
    ])->assertForbidden()->assertJsonPath('code', 'browser_context_required');

    $this->withHeaders(oddOneOutBrowserHeaders())->postJson('/uz/games/odd-one-out/'.$set->uuid.'/check', [
        'question_id' => $question['id'],
        'option_id' => $question['options'][0]['id'],
    ])->assertOk();
});

it('grades a wrong pick and still returns the correct option id', function (): void {
    $set = oddOneOutSet();
    $question = oddOneOutOpenRound($set, $this->sessionId)[0];
    $correctId = oddOneOutCorrectOptionId($question['id']);
    $wrongId = collect($question['options'])->firstWhere(fn (array $option): bool => $option['id'] !== $correctId)['id'];

    oddOneOutCheck($this, $set, $question['id'], $wrongId)
        ->assertOk()
        ->assertJsonPath('data.correct', false)
        ->assertJsonPath('data.correct_option_id', $correctId);
});

it('refuses a second check for the same question and does not reveal again', function (): void {
    $set = oddOneOutSet();
    $question = oddOneOutOpenRound($set, $this->sessionId)[0];
    $correctId = oddOneOutCorrectOptionId($question['id']);
    $wrongId = collect($question['options'])->firstWhere(fn (array $option): bool => $option['id'] !== $correctId)['id'];

    oddOneOutCheck($this, $set, $question['id'], $wrongId)->assertOk();

    oddOneOutCheck($this, $set, $question['id'], $correctId)
        ->assertStatus(409)
        ->assertJsonMissingPath('data.correct_option_id');
});

it('keeps a finished pass so a repeat after the last answer is still refused', function (): void {
    $set = oddOneOutSet(12);
    $questions = oddOneOutOpenRound($set, $this->sessionId);

    foreach ($questions as $question) {
        oddOneOutCheck($this, $set, $question['id'], $question['options'][0]['id'])->assertOk();
    }

    oddOneOutCheck($this, $set, $questions[0]['id'], $questions[0]['options'][0]['id'])->assertStatus(409);
});

it('refuses an option that belongs to another question', function (): void {
    $set = oddOneOutSet();
    $questions = oddOneOutOpenRound($set, $this->sessionId);

    oddOneOutCheck($this, $set, $questions[0]['id'], $questions[1]['options'][0]['id'])->assertStatus(422);
});

it('refuses a question that was not served in the open pass', function (): void {
    $set = oddOneOutSet(12);
    $served = oddOneOutOpenRound($set, $this->sessionId);
    $notServed = $set->items()->whereNotIn('id', array_column($served, 'id'))->firstOrFail();

    oddOneOutCheck($this, $set, $notServed->getKey(), (int) $notServed->options()->value('id'))->assertStatus(422);
});

it('leaves a malformed question out of the payload', function (): void {
    $set = oddOneOutSet(12);
    $items = $set->items()->orderBy('sort_order')->get();
    $threeOptions = $items[0];
    $twoCorrect = $items[1];

    $threeOptions->options()->orderByDesc('sort_order')->firstOrFail()->delete();
    $twoCorrect->options()->where('is_correct', false)->firstOrFail()->update(['is_correct' => true]);

    $ids = array_column(app(GameContentService::class)->oddOneOutQuestions($set->refresh(), 'uz'), 'id');

    expect($ids)->toHaveCount(10)
        ->and($ids)->not->toContain($threeOptions->getKey())
        ->and($ids)->not->toContain($twoCorrect->getKey());
});

it('refuses a check that names no question and one that names no option', function (): void {
    $set = oddOneOutSet();
    $questions = oddOneOutOpenRound($set, $this->sessionId);
    $questionId = (int) $questions[0]['id'];

    $this->withHeaders(oddOneOutBrowserHeaders())
        ->postJson('/uz/games/odd-one-out/'.$set->uuid.'/check', ['option_id' => oddOneOutCorrectOptionId($questionId)])
        ->assertStatus(422)
        ->assertJsonValidationErrors('question_id');

    $this->withHeaders(oddOneOutBrowserHeaders())
        ->postJson('/uz/games/odd-one-out/'.$set->uuid.'/check', ['question_id' => $questionId])
        ->assertStatus(422)
        ->assertJsonValidationErrors('option_id');
});

it('refuses all three odd-one-out endpoints for a set the visitor may not see', function (): void {
    $set = oddOneOutSet();
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PRIVATE, 'status' => 'draft'])->save();
    $question = $set->items()->with('options')->firstOrFail();

    $this->get('/uz/games/odd-one-out/'.$set->uuid)->assertForbidden();

    oddOneOutCheck($this, $set, (int) $question->getKey(), oddOneOutCorrectOptionId((int) $question->getKey()))
        ->assertForbidden();

    $this->withHeaders(oddOneOutBrowserHeaders())
        ->postJson('/uz/games/odd-one-out/'.$set->uuid.'/result', ['username' => 'Guest Player'])
        ->assertForbidden();

    expect(app(GameSessionState::class)->get(oddOneOutSession($this->sessionId), 'odd-one-out:'.$set->getKey().':pass'))->toBeNull()
        ->and(FreeGameRanking::query()->count())->toBe(0);
});

it('refuses all three odd-one-out endpoints for a public set of another game', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    Auth::logout();
    $question = $set->items()->with('options')->firstOrFail();

    $this->get('/uz/games/odd-one-out/'.$set->uuid)->assertNotFound();

    oddOneOutCheck($this, $set, (int) $question->getKey(), (int) $question->options->firstOrFail()->getKey())
        ->assertNotFound();

    $this->withHeaders(oddOneOutBrowserHeaders())
        ->postJson('/uz/games/odd-one-out/'.$set->uuid.'/result', ['username' => 'Guest Player'])
        ->assertNotFound();

    expect(FreeGameRanking::query()->count())->toBe(0);
});

it('does not normalize the odd-one-out key to tug of war', function (): void {
    $games = app(GameContentService::class);

    expect($games->normalizeGameKey('odd-one-out'))->toBe(GameContentService::GAME_ODD_ONE_OUT)
        ->and($games->normalizeGameKey('odd_one_out'))->toBe(GameContentService::GAME_ODD_ONE_OUT)
        ->and($games->normalizeGameKey('odd-one-out'))->not->toBe(GameContentService::GAME_TUG_OF_WAR);
});

function oddOneOutStorePayload(array $question): array
{
    return GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT, ['questions' => [$question]]);
}

function oddOneOutQuestion(array $overrides = []): array
{
    return array_replace([
        'type' => 'test',
        'prompt' => 'Qaysi biri ortiqcha?',
        'correct_option' => 0,
        'options' => [
            ['text' => 'Olma'],
            ['text' => 'Nok'],
            ['text' => 'Anor'],
            ['text' => 'Stol'],
        ],
    ], $overrides);
}

it('refuses an odd-one-out question that carries three filled options', function (): void {
    $this->actingAs(User::factory()->create())
        ->post('/uz/games', oddOneOutStorePayload(oddOneOutQuestion([
            'options' => [['text' => 'Olma'], ['text' => 'Nok'], ['text' => 'Stol'], ['text' => '']],
        ])))
        ->assertSessionHasErrors('questions.0.options');

    expect(ContentSet::query()->count())->toBe(0);
});

it('refuses a yes/no question inside an odd-one-out set', function (): void {
    $this->actingAs(User::factory()->create())
        ->post('/uz/games', oddOneOutStorePayload([
            'type' => 'yes_no',
            'prompt' => 'Olma mevami?',
            'correct_bool' => true,
        ]))
        ->assertSessionHasErrors('questions.0.type');

    expect(ContentSet::query()->count())->toBe(0);
});

it('refuses an odd-one-out question whose items repeat after trimming and case folding', function (): void {
    $this->actingAs(User::factory()->create())
        ->post('/uz/games', oddOneOutStorePayload(oddOneOutQuestion([
            'options' => [['text' => 'Olma'], ['text' => ' olma '], ['text' => 'Anor'], ['text' => 'Stol']],
        ])))
        ->assertSessionHasErrors('questions.0.options');

    expect(ContentSet::query()->count())->toBe(0);
});

it('stores a well-formed four-item odd-one-out question', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_ODD_ONE_OUT, [
        'questions' => array_map(fn (int $i): array => oddOneOutQuestion(['prompt' => 'Qaysi biri ortiqcha '.$i.'?']), range(1, 5)),
    ]);

    expect(data_get($set->config, 'game_key'))->toBe(GameContentService::GAME_ODD_ONE_OUT)
        ->and($set->items)->toHaveCount(5)
        ->and($set->items->first()->options)->toHaveCount(4);
});

it('opens the hub for a guest and lists a public set of this game', function (): void {
    $set = oddOneOutSet(10);

    $this->get('/uz/games/odd-one-out')
        ->assertOk()
        ->assertSee($set->title);
});
