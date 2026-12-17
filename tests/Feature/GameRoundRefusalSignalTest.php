<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSessionState;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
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

function grrsSet(): ContentSet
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
    $config['official_source'] = 'test-source';
    $config['official_level'] = 'easy';
    $set->forceFill(['config' => $config])->save();
    Auth::logout();

    return $set->refresh();
}

function grrsHeaders(): array
{
    return [
        'X-Requested-With' => 'XMLHttpRequest',
        'User-Agent' => 'Mozilla/5.0 Feature Test',
        'Origin' => 'http://localhost',
        'Sec-Fetch-Site' => 'same-origin',
    ];
}

function grrsPlayWrongRound(object $test, ContentSet $set, string $sessionId): void
{
    $games = app(GameContentService::class);
    $questions = $games->oddOneOutQuestions($set, 'uz');
    $session = new Store('game-round-refusal-test', new ArraySessionHandler(120), $sessionId);
    $games->resetOddOneOutPass($set, $session, array_column($questions, 'id'));

    foreach ($questions as $question) {
        $correctId = (int) ContentItem::query()->findOrFail($question['id'])->options()->where('is_correct', true)->value('id');
        $wrongId = collect($question['options'])->firstWhere(fn (array $option): bool => $option['id'] !== $correctId)['id'];

        $test->withHeaders(grrsHeaders())->postJson('/uz/games/odd-one-out/'.$set->uuid.'/check', [
            'question_id' => $question['id'],
            'option_id' => $wrongId,
        ])->assertOk();
    }
}

it('logs a round the server answered 200 but declined to rank', function (): void {
    Log::spy();
    $set = grrsSet();
    grrsPlayWrongRound($this, $set, $this->sessionId);

    $this->withHeaders(grrsHeaders())
        ->postJson('/uz/games/odd-one-out/'.$set->uuid.'/result', ['username' => 'Guest Player'])
        ->assertOk()
        ->assertJsonPath('data.ranked', false)
        ->assertJsonPath('data.reason', 'no_correct_answer');

    Log::shouldHaveReceived('warning')
        ->with('games.round_refused', [
            'game' => 'odd-one-out',
            'endpoint' => 'result',
            'reason' => 'unranked_no_correct_answer',
            'status' => 200,
        ])
        ->once();
});

it('leaves a ranked round out of the refusal log', function (): void {
    Log::spy();
    $set = grrsSet();
    $games = app(GameContentService::class);
    $questions = $games->oddOneOutQuestions($set, 'uz');
    $session = new Store('game-round-refusal-test', new ArraySessionHandler(120), $this->sessionId);
    $games->resetOddOneOutPass($set, $session, array_column($questions, 'id'));

    foreach ($questions as $question) {
        $correctId = (int) ContentItem::query()->findOrFail($question['id'])->options()->where('is_correct', true)->value('id');

        $this->withHeaders(grrsHeaders())->postJson('/uz/games/odd-one-out/'.$set->uuid.'/check', [
            'question_id' => $question['id'],
            'option_id' => $correctId,
        ])->assertOk();
    }

    $state = app(GameSessionState::class);
    $pass = $state->get($session, 'odd-one-out:'.$set->getKey().':pass');
    $openedAt = microtime(true) - 300.0;
    $pass['opened_at'] = $openedAt;
    $offset = 0.0;

    foreach (array_keys($pass['answers']) as $questionId) {
        $offset += 8.0;
        $pass['answers'][$questionId]['at'] = $openedAt + $offset;
    }

    $state->put($session, 'odd-one-out:'.$set->getKey().':pass', $pass, 600);

    $this->withHeaders(grrsHeaders())
        ->postJson('/uz/games/odd-one-out/'.$set->uuid.'/result', ['username' => 'Guest Player'])
        ->assertOk()
        ->assertJsonPath('data.ranked', true);

    Log::shouldNotHaveReceived('warning', ['games.round_refused', Mockery::any()]);
});
