<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\FreeGameRanking;
use App\Models\User;
use App\Services\Games\FreeGameLeaderboardService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSessionState;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    // The boards are read from Redis first and that database outlives each case, so drop the three keys.
    foreach (['easy', 'medium', 'hard'] as $level) {
        rescue(fn () => Redis::del('free-games:odd-one-out-'.$level.':leaders'), null, false);
    }
    $this->sessionId = Str::random(40);
    keepBrowserSession($this, $this->sessionId);
});

function ooorSet(?string $level = 'easy', ?string $source = 'test-source'): ContentSet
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
        ], range(1, 10)),
    ]);

    $config = (array) $set->config;

    if ($source !== null) {
        $config['official_source'] = $source;
    }

    if ($level !== null) {
        $config['official_level'] = $level;
    }

    $set->forceFill(['config' => $config])->save();
    Auth::logout();

    return $set->refresh();
}

function ooorBrowserHeaders(): array
{
    return [
        'X-Requested-With' => 'XMLHttpRequest',
        'User-Agent' => 'Mozilla/5.0 Feature Test',
        'Origin' => 'http://localhost',
        'Sec-Fetch-Site' => 'same-origin',
    ];
}

function ooorSession(string $sessionId): Store
{
    return new Store('odd-one-out-result-test', new ArraySessionHandler(120), $sessionId);
}

function ooorOpen(ContentSet $set, string $sessionId): array
{
    $questions = app(GameContentService::class)->oddOneOutQuestions($set, 'uz');
    app(GameContentService::class)->resetOddOneOutPass($set, ooorSession($sessionId), array_column($questions, 'id'));

    return $questions;
}

function ooorCorrectOptionId(int $questionId): int
{
    return (int) ContentItem::query()->findOrFail($questionId)->options()->where('is_correct', true)->value('id');
}

function ooorWrongOptionId(array $question): int
{
    $correctId = ooorCorrectOptionId($question['id']);

    return collect($question['options'])->firstWhere(fn (array $option): bool => $option['id'] !== $correctId)['id'];
}

function ooorAnswer(object $test, ContentSet $set, array $question, bool $correct)
{
    return $test->withHeaders(ooorBrowserHeaders())->postJson('/uz/games/odd-one-out/'.$set->uuid.'/check', [
        'question_id' => $question['id'],
        'option_id' => $correct ? ooorCorrectOptionId($question['id']) : ooorWrongOptionId($question),
    ]);
}

function ooorPlay(object $test, ContentSet $set, array $questions, int $correctCount): void
{
    foreach ($questions as $index => $question) {
        ooorAnswer($test, $set, $question, $index < $correctCount)->assertOk();
    }
}

function ooorPassKey(ContentSet $set): string
{
    return 'odd-one-out:'.$set->getKey().':pass';
}

function ooorRetime(ContentSet $set, string $sessionId, float $openedAgo, callable $gap): void
{
    $state = app(GameSessionState::class);
    $session = ooorSession($sessionId);
    $pass = $state->get($session, ooorPassKey($set));
    $openedAt = microtime(true) - $openedAgo;
    $pass['opened_at'] = $openedAt;
    $offset = 0.0;
    $index = 0;

    foreach (array_keys($pass['answers']) as $questionId) {
        $offset += $gap($index++);
        $pass['answers'][$questionId]['at'] = $openedAt + $offset;
    }

    $state->put($session, ooorPassKey($set), $pass, 600);
}

function ooorHumanRound(object $test, ContentSet $set, string $sessionId, int $correctCount): void
{
    $questions = ooorOpen($set, $sessionId);
    ooorPlay($test, $set, $questions, $correctCount);
    ooorRetime($set, $sessionId, 300.0, fn (int $i): float => 8.0);
}

function ooorSubmit(object $test, ContentSet $set, array $body = ['username' => 'Guest Player'])
{
    return $test->withHeaders(ooorBrowserHeaders())->postJson('/uz/games/odd-one-out/'.$set->uuid.'/result', $body);
}

function ooorRevealedReplay(object $test, ContentSet $set, string $sessionId): void
{
    $uuid = $set->uuid;

    $test->get('/uz/games/odd-one-out/'.$uuid)->assertOk();

    $revealed = [];

    foreach ($set->items as $item) {
        $revealed[$item->getKey()] = ooorCorrectOptionId($item->getKey());
    }

    $test->get('/uz/games/odd-one-out/'.$uuid)->assertOk();

    $state = app(GameSessionState::class);
    $served = $state->get(ooorSession($sessionId), ooorPassKey($set))['served'];

    foreach ($served as $questionId) {
        $test->withHeaders(ooorBrowserHeaders())->postJson('/uz/games/odd-one-out/'.$uuid.'/check', [
            'question_id' => $questionId,
            'option_id' => ContentItem::query()->findOrFail($questionId)->options()->where('is_correct', false)->value('id'),
        ])->assertOk();
    }

    $test->get('/uz/games/odd-one-out/'.$uuid)->assertOk();

    $served = $state->get(ooorSession($sessionId), ooorPassKey($set))['served'];

    foreach ($served as $questionId) {
        $test->withHeaders(ooorBrowserHeaders())->postJson('/uz/games/odd-one-out/'.$uuid.'/check', [
            'question_id' => $questionId,
            'option_id' => $revealed[$questionId],
        ])->assertOk()->assertJsonPath('data.correct', true);
    }
}

function ooorServed(ContentSet $set, string $sessionId): array
{
    return app(GameSessionState::class)->get(ooorSession($sessionId), ooorPassKey($set))['served'];
}

it('writes one row with the score the server counted and answers the board of that level', function (): void {
    $set = ooorSet('medium');
    ooorHumanRound($this, $set, $this->sessionId, 7);

    ooorSubmit($this, $set)
        ->assertOk()
        ->assertJsonPath('data.ranked', true)
        ->assertJsonPath('data.updated', true)
        ->assertJsonPath('data.rankings.0.username', 'Guest Player')
        ->assertJsonPath('data.rankings.0.score', 7)
        ->assertJsonPath('data.personal_best.score', 7);

    $row = FreeGameRanking::query()->sole();

    expect($row->game_slug)->toBe('odd-one-out-medium')
        ->and((int) $row->level)->toBe(2)
        ->and((int) $row->score)->toBe(7)
        ->and((int) $row->duration_seconds)->toBe(80);
});

it('stores the time of the last answer, not the time the result is sent', function (): void {
    $set = ooorSet();
    $questions = ooorOpen($set, $this->sessionId);
    ooorPlay($this, $set, $questions, 10);
    ooorRetime($set, $this->sessionId, 300.0, fn (int $i): float => 8.0);

    ooorSubmit($this, $set)->assertOk()->assertJsonPath('data.ranked', true);

    expect((int) FreeGameRanking::query()->sole()->duration_seconds)->toBe(80);
});

it('answers the last check with the play time, and the result and the board carry that same number', function (): void {
    $set = ooorSet('medium');
    $questions = ooorOpen($set, $this->sessionId);

    foreach (array_slice($questions, 0, 9) as $question) {
        ooorAnswer($this, $set, $question, true)->assertOk();
    }

    ooorRetime($set, $this->sessionId, 300.0, fn (int $i): float => 8.0);

    $shown = (int) ooorAnswer($this, $set, $questions[9], true)->assertOk()->json('data.duration');
    $saved = ooorSubmit($this, $set)->assertOk()->assertJsonPath('data.ranked', true);

    expect($shown)->toBeGreaterThanOrEqual(299)
        ->and((int) $saved->json('data.duration'))->toBe($shown)
        ->and((int) FreeGameRanking::query()->sole()->duration_seconds)->toBe($shown);
});

it('answers a check that is not the last one without a play time', function (): void {
    $set = ooorSet();
    $questions = ooorOpen($set, $this->sessionId);

    ooorAnswer($this, $set, $questions[0], true)->assertOk()->assertJsonMissingPath('data.duration');
});

it('refuses a round answered faster than the floor even when the result is sent much later', function (): void {
    $set = ooorSet('medium');
    $questions = ooorOpen($set, $this->sessionId);
    ooorPlay($this, $set, $questions, 10);
    // Answers paced just above the gap floor, then the submit padded far past the
    // per-answer floor: the floor must read the play time, not the time to submit.
    ooorRetime($set, $this->sessionId, 300.0, fn (int $i): float => 0.6);

    ooorSubmit($this, $set)
        ->assertOk()
        ->assertJsonPath('data.ranked', false)
        ->assertJsonPath('data.reason', 'too_fast');

    expect(FreeGameRanking::query()->count())->toBe(0);
});

it('serves the shipped round size when the configuration block is absent', function (): void {
    $set = ooorSet();
    // A host booting this release against an older configuration cache resolves the
    // whole block to nothing, the way SEC-08's two floors did before PR #77.
    config(['games.odd_one_out' => []]);

    expect(app(GameContentService::class)->oddOneOutQuestions($set, 'uz'))->toHaveCount(10);
});

it('refuses a result request that is not from the game page and writes nothing', function (): void {
    $set = ooorSet();
    ooorHumanRound($this, $set, $this->sessionId, 7);

    $this->flushHeaders()->postJson('/uz/games/odd-one-out/'.$set->uuid.'/result', ['username' => 'Guest Player'])
        ->assertForbidden()
        ->assertJsonPath('code', 'browser_context_required');

    expect(FreeGameRanking::query()->count())->toBe(0);
});

it('ignores a score the client posts', function (): void {
    $set = ooorSet();
    ooorHumanRound($this, $set, $this->sessionId, 4);

    ooorSubmit($this, $set, ['username' => 'Guest Player', 'score' => 10, 'duration' => 1, 'level' => 3])
        ->assertOk()
        ->assertJsonPath('data.ranked', true);

    $row = FreeGameRanking::query()->sole();

    expect((int) $row->score)->toBe(4)
        ->and((int) $row->duration_seconds)->toBeGreaterThan(1)
        ->and((int) $row->level)->toBe(1);
});

it('does not rank a round of a teacher-authored set', function (): void {
    $set = ooorSet(null, null);
    ooorHumanRound($this, $set, $this->sessionId, 10);

    ooorSubmit($this, $set)
        ->assertOk()
        ->assertJsonPath('data.ranked', false)
        ->assertJsonPath('data.reason', 'not_official_set');

    expect(FreeGameRanking::query()->count())->toBe(0);
});

it('does not rank a set that carries a source but no level', function (): void {
    $set = ooorSet(null, 'test-source');
    ooorHumanRound($this, $set, $this->sessionId, 10);

    ooorSubmit($this, $set)->assertOk()->assertJsonPath('data.ranked', false);

    expect(FreeGameRanking::query()->count())->toBe(0);
});

it('ranks an official set with a level only while the set is not marked unranked', function (bool $ranked, ?array $board, int $rows): void {
    $set = ooorSet('easy');
    $set->forceFill(['config' => [...(array) $set->config, 'official_ranked' => $ranked]])->save();
    $set->refresh();

    ooorHumanRound($this, $set, $this->sessionId, 10);

    ooorSubmit($this, $set)->assertOk()->assertJsonPath('data.ranked', $ranked);

    expect(FreeGameRanking::query()->where('game_slug', 'odd-one-out-easy')->count())->toBe($rows)
        ->and(FreeGameRanking::query()->count())->toBe($rows)
        ->and(app(GameContentService::class)->oddOneOutBoard($set))->toBe($board);
})->with([
    'unranked' => [false, null, 0],
    'ranked' => [true, ['slug' => 'odd-one-out-easy', 'level' => 1], 1],
]);

it('refuses a second result for the same pass', function (): void {
    $set = ooorSet();
    ooorHumanRound($this, $set, $this->sessionId, 6);

    ooorSubmit($this, $set)->assertOk();
    ooorSubmit($this, $set)->assertStatus(409);

    expect(FreeGameRanking::query()->count())->toBe(1);
});

it('refuses the result of an unfinished round', function (): void {
    $set = ooorSet();
    $questions = ooorOpen($set, $this->sessionId);

    ooorPlay($this, $set, array_slice($questions, 0, 3), 3);

    ooorSubmit($this, $set)->assertStatus(422);

    expect(FreeGameRanking::query()->count())->toBe(0);
});

it('refuses a banned username with the shared message, writes nothing and ships the localized dialog line', function (): void {
    $set = ooorSet();
    ooorHumanRound($this, $set, $this->sessionId, 6);

    ooorSubmit($this, $set, ['username' => 'Ahmoq'])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Username contains forbidden words');

    expect(FreeGameRanking::query()->count())->toBe(0);

    ooorSubmit($this, $set)->assertOk()->assertJsonPath('data.ranked', true);

    $this->get('/uz/games/odd-one-out/'.$set->uuid)
        ->assertOk()
        ->assertSee(__('odd_one_out.play.name_refused', [], 'uz'), false);
});

it('keeps one board per level for one identity', function (): void {
    $easy = ooorSet('easy');
    $hard = ooorSet('hard');

    ooorHumanRound($this, $easy, $this->sessionId, 9);
    ooorSubmit($this, $easy)->assertOk()->assertJsonPath('data.rankings.0.score', 9);

    $this->travel(10)->seconds();

    ooorHumanRound($this, $hard, $this->sessionId, 5);
    $response = ooorSubmit($this, $hard)->assertOk();

    expect($response->json('data.rankings'))->toHaveCount(1)
        ->and($response->json('data.rankings.0.score'))->toBe(5)
        ->and(FreeGameRanking::query()->orderBy('game_slug')->pluck('game_slug')->all())
        ->toBe(['odd-one-out-easy', 'odd-one-out-hard']);
});

it('keeps the better stored result when a later round is worse', function (): void {
    $set = ooorSet();

    ooorHumanRound($this, $set, $this->sessionId, 9);
    ooorSubmit($this, $set)->assertOk()->assertJsonPath('data.updated', true);

    $this->travel(10)->seconds();

    ooorHumanRound($this, $set, $this->sessionId, 3);
    ooorSubmit($this, $set)
        ->assertOk()
        ->assertJsonPath('data.ranked', true)
        ->assertJsonPath('data.updated', false)
        ->assertJsonPath('data.personal_best.score', 9);

    expect(FreeGameRanking::query()->sole()->score)->toBe(9);
});

it('answers 429 inside the submit cooldown of the same level', function (): void {
    $set = ooorSet();

    ooorHumanRound($this, $set, $this->sessionId, 9);
    ooorSubmit($this, $set)->assertOk();

    ooorHumanRound($this, $set, $this->sessionId, 10);
    ooorSubmit($this, $set)->assertStatus(429);

    expect((int) FreeGameRanking::query()->sole()->score)->toBe(9);
});

it('does not rank a round faster than the per-answer floor', function (): void {
    $set = ooorSet();
    $questions = ooorOpen($set, $this->sessionId);
    ooorPlay($this, $set, $questions, 10);
    ooorRetime($set, $this->sessionId, 6.0, fn (int $i): float => 0.55);

    ooorSubmit($this, $set)
        ->assertOk()
        ->assertJsonPath('data.ranked', false)
        ->assertJsonPath('data.reason', 'too_fast');

    expect(FreeGameRanking::query()->count())->toBe(0);
});

it('does not rank a round with two answers inside the minimum gap', function (): void {
    $set = ooorSet();
    $questions = ooorOpen($set, $this->sessionId);
    ooorPlay($this, $set, $questions, 10);
    ooorRetime($set, $this->sessionId, 300.0, fn (int $i): float => $i === 4 ? 0.2 : 20.0);

    ooorSubmit($this, $set)
        ->assertOk()
        ->assertJsonPath('data.ranked', false)
        ->assertJsonPath('data.reason', 'answers_too_close');

    expect(FreeGameRanking::query()->count())->toBe(0);
});

it('refuses a revealed-answer replay played at machine speed on the rate floor', function (): void {
    $set = ooorSet();
    ooorRevealedReplay($this, $set, $this->sessionId);

    ooorSubmit($this, $set)
        ->assertOk()
        ->assertJsonPath('data.ranked', false)
        ->assertJsonPath('data.reason', 'too_fast');

    expect(FreeGameRanking::query()->count())->toBe(0);
});

it('still refuses a machine-speed replay when both floor keys are absent from the configuration', function (): void {
    $block = config('games.odd_one_out');
    unset($block['min_seconds_per_answer'], $block['min_answer_gap_seconds']);
    config(['games.odd_one_out' => $block]);

    expect(config('games.odd_one_out'))->not->toHaveKeys(['min_seconds_per_answer', 'min_answer_gap_seconds']);

    $set = ooorSet();
    ooorRevealedReplay($this, $set, $this->sessionId);

    ooorSubmit($this, $set)
        ->assertOk()
        ->assertJsonPath('data.ranked', false)
        ->assertJsonPath('data.reason', 'too_fast');

    expect(FreeGameRanking::query()->count())->toBe(0);
});

it('ranks a revealed-answer replay paced above both floors because the floors bound rate and not knowledge', function (): void {
    $set = ooorSet();
    ooorRevealedReplay($this, $set, $this->sessionId);
    ooorRetime($set, $this->sessionId, 12.0, fn (int $i): float => 1.1);

    ooorSubmit($this, $set)
        ->assertOk()
        ->assertJsonPath('data.ranked', true)
        ->assertJsonPath('data.rankings.0.score', 10);

    expect((int) FreeGameRanking::query()->sole()->score)->toBe(10);
});

it('keeps an answered round open across a second load of the play page', function (): void {
    $set = ooorSet();
    $this->get('/uz/games/odd-one-out/'.$set->uuid)->assertOk();

    $state = app(GameSessionState::class);
    $questions = array_slice(ooorServed($set, $this->sessionId), 0, 3);

    foreach ($questions as $questionId) {
        $this->withHeaders(ooorBrowserHeaders())->postJson('/uz/games/odd-one-out/'.$set->uuid.'/check', [
            'question_id' => $questionId,
            'option_id' => ooorCorrectOptionId($questionId),
        ])->assertOk();
    }

    $before = $state->get(ooorSession($this->sessionId), ooorPassKey($set));

    $this->get('/uz/games/odd-one-out/'.$set->uuid)->assertOk();

    $after = $state->get(ooorSession($this->sessionId), ooorPassKey($set));

    expect($after['served'])->toBe($before['served'])
        ->and(array_keys($after['answers']))->toBe($questions)
        ->and($after['opened_at'])->toBe($before['opened_at']);
});

it('redraws the round on a second load of the play page when nothing was answered', function (): void {
    $set = ooorSet();
    $this->get('/uz/games/odd-one-out/'.$set->uuid)->assertOk();

    $state = app(GameSessionState::class);
    $before = $state->get(ooorSession($this->sessionId), ooorPassKey($set));

    $this->get('/uz/games/odd-one-out/'.$set->uuid)->assertOk();

    $after = $state->get(ooorSession($this->sessionId), ooorPassKey($set));

    expect($after['answers'])->toBe([])
        ->and($after['opened_at'])->toBeGreaterThan($before['opened_at']);
});

it('replaces a finished pass on the next load so a replay is possible', function (): void {
    $set = ooorSet();
    ooorPlay($this, $set, ooorOpen($set, $this->sessionId), 10);

    $this->get('/uz/games/odd-one-out/'.$set->uuid)->assertOk();

    expect(app(GameSessionState::class)->get(ooorSession($this->sessionId), ooorPassKey($set))['answers'])->toBe([]);
});

it('drops an erased board row from the hub inside the memo window', function (): void {
    $set = ooorSet();
    ooorHumanRound($this, $set, $this->sessionId, 8);
    ooorSubmit($this, $set, ['username' => 'Zebra Quokka'])->assertOk();

    $this->get('/uz/games/odd-one-out')->assertOk()->assertSee('Zebra Quokka');

    $row = FreeGameRanking::query()->sole();
    $row->delete();
    app(FreeGameLeaderboardService::class)->forgetLeaderboardEntry($row->game_slug, $row->identity_key);

    $this->get('/uz/games/odd-one-out')->assertOk()->assertDontSee('Zebra Quokka');
});

it('keeps the pass after the last answer so the result of a finished round is read, not refused', function (): void {
    $set = ooorSet();
    $questions = ooorOpen($set, $this->sessionId);
    ooorPlay($this, $set, $questions, 10);

    $response = ooorSubmit($this, $set);

    $response->assertOk();

    expect($response->json('data'))->toHaveKey('ranked');
});

it('does not rank a finished round with no correct answer even at a human pace', function (): void {
    $set = ooorSet();
    ooorHumanRound($this, $set, $this->sessionId, 0);

    ooorSubmit($this, $set)
        ->assertOk()
        ->assertJsonPath('data.ranked', false)
        ->assertJsonPath('data.reason', 'no_correct_answer');

    expect(FreeGameRanking::query()->count())->toBe(0);
});
