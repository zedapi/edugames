<?php

use App\Models\FreeGameRanking;
use App\Services\Analytics\DailyAnalyticsService;
use App\Support\GuestBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    keepBrowserSession($this);
});

dataset('free game rounds', [
    'colors' => ['colors', [], ['level' => 5, 'score' => 40, 'duration' => 10], ['level' => 30, 'score' => 300, 'duration' => 60], ['level' => 3, 'score' => 20, 'duration' => 10]],
    'memory' => ['memory', [], ['level' => 2, 'score' => 25, 'duration' => 10], ['level' => 10, 'score' => 500, 'duration' => 120], ['level' => 1, 'score' => 10, 'duration' => 10]],
    'flags' => ['flags', ['level' => 20], ['level' => 20, 'score' => 8, 'duration' => 12], ['level' => 20, 'score' => 20, 'duration' => 12], ['level' => 20, 'score' => 4, 'duration' => 12]],
    'mental-arithmetic' => [
        'mental-arithmetic',
        ['settings' => ['operation' => 'add', 'law' => 'simple', 'digits' => 1, 'numbers' => 2, 'examples' => 5, 'pause_ms' => 1000]],
        ['level' => 2, 'score' => 36, 'correct_count' => 3, 'duration' => 10, 'duration_seconds' => 10],
        ['level' => 2, 'score' => 60, 'correct_count' => 5, 'duration' => 10, 'duration_seconds' => 10],
        ['level' => 2, 'score' => 12, 'correct_count' => 1, 'duration' => 10, 'duration_seconds' => 10],
    ],
]);

function fgrdFailNextRankingWrite(): void
{
    $armed = true;

    FreeGameRanking::saving(function () use (&$armed): void {
        if ($armed) {
            $armed = false;

            throw new RuntimeException('ranking write failed');
        }
    });
}

function fgrdHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'X-Requested-With' => 'XMLHttpRequest',
    ];
}

function fgrdPlayToken(object $test, string $game): string
{
    return (string) $test->withHeaders(fgrdHeaders())->get('/uz/games/'.$game)->assertOk()->viewData('playToken');
}

function fgrdStart(object $test, string $game, string $playToken, array $start): TestResponse
{
    return $test->withHeaders(fgrdHeaders())->postJson('/uz/api/free-games/'.$game.'/rounds', [
        ...$start,
        'username' => 'Geo Player',
        'play_token' => $playToken,
    ]);
}

function fgrdProgress(object $test, string $game, string $roundToken, int $score): TestResponse
{
    return $test->withHeaders(fgrdHeaders())->postJson('/uz/api/free-games/'.$game.'/progress', [
        'round_token' => $roundToken,
        'score' => $score,
    ]);
}

function fgrdSubmit(object $test, string $game, string $playToken, string $roundToken, array $result, string $resultToken): TestResponse
{
    return $test->withHeaders(fgrdHeaders())->postJson('/uz/api/free-games/'.$game.'/rankings', [
        ...$result,
        'username' => 'Geo Player',
        'play_token' => $playToken,
        'round_token' => $roundToken,
        'result_token' => $resultToken,
    ]);
}

it('keeps the play token every tab holds valid across round starts and saved results', function (string $game, array $start, array $result): void {
    $playToken = fgrdPlayToken($this, $game);

    $first = fgrdStart($this, $game, $playToken, $start)->assertOk()->assertJsonPath('play_token', $playToken);
    fgrdStart($this, $game, $playToken, $start)->assertOk()->assertJsonPath('play_token', $playToken);

    $roundToken = (string) $first->json('round_token');
    fgrdProgress($this, $game, $roundToken, (int) $result['score'])->assertOk();
    fgrdSubmit($this, $game, $playToken, $roundToken, $result, bin2hex(random_bytes(16)))
        ->assertOk()
        ->assertJsonPath('updated', true)
        ->assertJsonPath('play_token', $playToken);

    fgrdStart($this, $game, $playToken, $start)->assertOk();
})->with('free game rounds');

it('saves a finished round whose result arrives after the next round started', function (string $game, array $start, array $result): void {
    $playToken = fgrdPlayToken($this, $game);
    $finished = (string) fgrdStart($this, $game, $playToken, $start)->assertOk()->json('round_token');

    fgrdProgress($this, $game, $finished, (int) $result['score'])->assertOk();
    $next = (string) fgrdStart($this, $game, $playToken, $start)->assertOk()->json('round_token');

    expect($next)->not->toBe($finished);

    fgrdProgress($this, $game, $finished, (int) $result['score'])->assertOk();
    fgrdSubmit($this, $game, $playToken, $finished, $result, bin2hex(random_bytes(16)))
        ->assertOk()
        ->assertJsonPath('updated', true);

    expect(FreeGameRanking::query()->where('game_slug', $game)->value('score'))->toBe((int) $result['score']);

    fgrdProgress($this, $game, $next, 1)->assertOk();
})->with('free game rounds');

it('answers a resent result of a saved round once and refuses a different result for it', function (string $game, array $start, array $result): void {
    $playToken = fgrdPlayToken($this, $game);
    $roundToken = (string) fgrdStart($this, $game, $playToken, $start)->assertOk()->json('round_token');
    $resultToken = bin2hex(random_bytes(16));

    fgrdProgress($this, $game, $roundToken, (int) $result['score'])->assertOk();
    fgrdSubmit($this, $game, $playToken, $roundToken, $result, $resultToken)->assertOk()->assertJsonPath('updated', true);

    fgrdSubmit($this, $game, $playToken, $roundToken, $result, $resultToken)
        ->assertOk()
        ->assertJsonPath('duplicate', true)
        ->assertJsonPath('updated', false);

    fgrdSubmit($this, $game, $playToken, $roundToken, $result, bin2hex(random_bytes(16)))
        ->assertForbidden()
        ->assertJsonPath('error', 'Invalid round token');

    expect(FreeGameRanking::query()->where('game_slug', $game)->count())->toBe(1);
})->with('free game rounds');

it('saves a result whose last progress posts were lost and still refuses a score the round clock cannot cover', function (string $game, array $start, array $result, array $inflated): void {
    $playToken = fgrdPlayToken($this, $game);
    $honest = (string) fgrdStart($this, $game, $playToken, $start)->assertOk()->json('round_token');

    fgrdSubmit($this, $game, $playToken, $honest, $result, bin2hex(random_bytes(16)))
        ->assertOk()
        ->assertJsonPath('updated', true);

    $this->travel(3)->seconds();

    $forged = (string) fgrdStart($this, $game, $playToken, $start)->assertOk()->json('round_token');

    fgrdSubmit($this, $game, $playToken, $forged, $inflated, bin2hex(random_bytes(16)))
        ->assertStatus(422)
        ->assertJsonPath('error', 'Score exceeds verified progress');

    expect(FreeGameRanking::query()->where('game_slug', $game)->value('score'))->toBe((int) $result['score']);
})->with('free game rounds');

it('never re-binds the guest when a leaderboard read races the first round start', function (string $game, array $start, array $result): void {
    $playToken = fgrdPlayToken($this, $game);
    $before = app('session.store')->all();

    $round = fgrdStart($this, $game, $playToken, $start)->assertOk();
    $startBinding = (string) $round->getCookie(GuestBinding::COOKIE)?->getValue();

    expect($startBinding)->not->toBe('');

    $store = app('session.store');
    $store->flush();
    $store->put($before);
    $store->save();

    $read = $this->withHeaders(fgrdHeaders())
        ->getJson('/uz/api/free-games/'.$game.'/rankings?username=Geo%20Player')
        ->assertOk();

    $this->withCookie(GuestBinding::COOKIE, (string) ($read->getCookie(GuestBinding::COOKIE)?->getValue() ?? $startBinding));

    $roundToken = (string) $round->json('round_token');

    fgrdProgress($this, $game, $roundToken, (int) $result['score'])->assertOk();
    fgrdSubmit($this, $game, $playToken, $roundToken, $result, bin2hex(random_bytes(16)))
        ->assertOk()
        ->assertJsonPath('updated', true);
})->with('free game rounds');

it('returns the current play token and the session CSRF token to a GET refresh', function (string $game): void {
    $playToken = fgrdPlayToken($this, $game);

    $this->withHeaders(fgrdHeaders())
        ->getJson('/uz/api/free-games/'.$game.'/play-token')
        ->assertOk()
        ->assertJsonPath('play_token', $playToken)
        ->assertJsonPath('csrf_token', session()->token());

    $this->withHeaders(fgrdHeaders())
        ->postJson('/uz/api/free-games/'.$game.'/play-token')
        ->assertOk()
        ->assertJsonPath('play_token', $playToken);
})->with(['colors', 'memory', 'flags', 'mental-arithmetic']);

it('still refuses a guest name that has no letter or digit left once sanitized', function (string $game, array $start): void {
    $playToken = fgrdPlayToken($this, $game);

    $this->withHeaders(fgrdHeaders())
        ->postJson('/uz/api/free-games/'.$game.'/rounds', [...$start, 'username' => '/,', 'play_token' => $playToken])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Username is required');
})->with('free game rounds');

it('refuses a round once four newer rounds of the session have started', function (string $game, array $start): void {
    $playToken = fgrdPlayToken($this, $game);
    $oldest = (string) fgrdStart($this, $game, $playToken, $start)->assertOk()->json('round_token');

    foreach (range(1, 3) as $ignored) {
        fgrdStart($this, $game, $playToken, $start)->assertOk();
    }

    fgrdProgress($this, $game, $oldest, 1)->assertOk();

    fgrdStart($this, $game, $playToken, $start)->assertOk();

    fgrdProgress($this, $game, $oldest, 1)
        ->assertForbidden()
        ->assertJsonPath('error', 'Invalid round token');
})->with('free game rounds');

it('keeps a round resubmittable when saving its result fails before commit', function (string $game, array $start, array $result, array $inflated, array $lower): void {
    $analytics = $this->spy(DailyAnalyticsService::class);
    $playToken = fgrdPlayToken($this, $game);
    $earlier = (string) fgrdStart($this, $game, $playToken, $start)->assertOk()->json('round_token');

    fgrdSubmit($this, $game, $playToken, $earlier, $lower, bin2hex(random_bytes(16)))->assertOk()->assertJsonPath('updated', true);

    $this->travel(3)->seconds();

    $roundToken = (string) fgrdStart($this, $game, $playToken, $start)->assertOk()->json('round_token');
    $resultToken = bin2hex(random_bytes(16));

    fgrdProgress($this, $game, $roundToken, (int) $result['score'])->assertOk();
    fgrdFailNextRankingWrite();

    fgrdSubmit($this, $game, $playToken, $roundToken, $result, $resultToken)->assertServerError();

    expect(FreeGameRanking::query()->where('game_slug', $game)->value('score'))->toBe((int) $lower['score']);

    fgrdSubmit($this, $game, $playToken, $roundToken, $result, $resultToken)
        ->assertOk()
        ->assertJsonPath('updated', true);

    expect(FreeGameRanking::query()->where('game_slug', $game)->value('score'))->toBe((int) $result['score']);

    fgrdSubmit($this, $game, $playToken, $roundToken, $result, $resultToken)
        ->assertOk()
        ->assertJsonPath('duplicate', true);

    $analytics->shouldHaveReceived('recordUserEvent')
        ->with(DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT, Mockery::any(), $game)
        ->twice();
})->with('free game rounds');

it('records no submit event for a failed save or a resent result', function (string $game, array $start, array $result): void {
    $analytics = $this->spy(DailyAnalyticsService::class);
    $playToken = fgrdPlayToken($this, $game);
    $roundToken = (string) fgrdStart($this, $game, $playToken, $start)->assertOk()->json('round_token');
    $resultToken = bin2hex(random_bytes(16));

    fgrdProgress($this, $game, $roundToken, (int) $result['score'])->assertOk();
    fgrdFailNextRankingWrite();

    fgrdSubmit($this, $game, $playToken, $roundToken, $result, $resultToken)->assertServerError();
    fgrdSubmit($this, $game, $playToken, $roundToken, $result, $resultToken)->assertOk()->assertJsonPath('updated', true);
    fgrdSubmit($this, $game, $playToken, $roundToken, $result, $resultToken)->assertOk()->assertJsonPath('duplicate', true);

    $analytics->shouldHaveReceived('recordUserEvent')
        ->with(DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT, Mockery::any(), $game)
        ->once();
})->with('free game rounds');

it('refuses a round start with the play token another session was given', function (string $game, array $start): void {
    $foreign = fgrdPlayToken($this, $game);

    keepBrowserSession($this, str_repeat('b', 40));
    app('session.store')->flush();

    $own = fgrdPlayToken($this, $game);

    expect($own)->not->toBe($foreign);

    fgrdStart($this, $game, $foreign, $start)
        ->assertForbidden()
        ->assertJsonPath('error', 'Invalid play token');

    fgrdStart($this, $game, $own, $start)->assertOk();
})->with('free game rounds');

it('records no second submit event for an identical result the idempotency window answers as a duplicate', function (string $game, array $start, array $result): void {
    $analytics = $this->spy(DailyAnalyticsService::class);
    $playToken = fgrdPlayToken($this, $game);

    foreach ([false, true] as $repeat) {
        $roundToken = (string) fgrdStart($this, $game, $playToken, $start)->assertOk()->json('round_token');

        fgrdProgress($this, $game, $roundToken, (int) $result['score'])->assertOk();
        fgrdSubmit($this, $game, $playToken, $roundToken, $result, bin2hex(random_bytes(16)))
            ->assertOk()
            ->assertJsonPath('duplicate', $repeat ? true : null);

        $this->travel(3)->seconds();
    }

    $analytics->shouldHaveReceived('recordUserEvent')
        ->with(DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT, Mockery::any(), $game)
        ->once();
})->with('free game rounds');
