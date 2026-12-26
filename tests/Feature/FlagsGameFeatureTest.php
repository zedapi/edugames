<?php

use App\Models\FreeGameRanking;
use App\Services\Games\FreeGameLeaderboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the flags page with structured data and the curated keywords meta', function () {
    $this->get('/uz/games/flags')
        ->assertOk()
        ->assertSee(__('games.flags_title'))
        ->assertSee('application/ld+json', false)
        ->assertSee('<meta name="keywords" content="'.e(__('seo.pages.games_free_show.keywords')).'">', false)
        ->assertSee((string) config('games.free_games.flags.image'))
        ->assertSee('id="ready-btn"', false)
        ->assertSee('name="flags-count" value="20"', false)
        ->assertSee('data-result-fact="streak"', false)
        ->assertSee('questionCounts: [20,30,50,200]', false)
        ->assertSee('"code":"no"', false);
});

it('stores flags leaderboard results using question count as the level field', function () {
    $service = app(FreeGameLeaderboardService::class);
    $session = app('session.store');
    $playToken = $service->playToken('flags', $session);
    $round = $service->startRound('flags', null, [
        'level' => 20,
        'username' => 'Geo Player',
        'play_token' => $playToken,
    ], '127.0.0.1', 'Pest Test Browser', $session);

    $service->recordProgress('flags', null, [
        'round_token' => data_get($round, 'round_token'),
        'score' => 9,
    ], '127.0.0.1', $session, 'Pest Test Browser');

    $response = $service->submit('flags', null, [
        'score' => 9,
        'level' => 20,
        'duration' => 8,
        'username' => 'Geo Player',
        'play_token' => data_get($round, 'play_token'),
        'round_token' => data_get($round, 'round_token'),
        'result_token' => bin2hex(random_bytes(16)),
    ], '127.0.0.1', $session, 'Pest Test Browser');

    $ranking = FreeGameRanking::query()->where('game_slug', 'flags')->firstOrFail();

    expect($ranking->score)->toBe(9)
        ->and($ranking->level)->toBe(20)
        ->and(data_get($response, 'updated'))->toBeTrue()
        ->and(data_get($response, 'personal_best.score'))->toBe(9)
        ->and(data_get($response, 'personal_best.level'))->toBe(20);
});
