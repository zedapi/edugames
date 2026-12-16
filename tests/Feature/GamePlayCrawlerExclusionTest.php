<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

const GPCE_CRAWLER = 'Mozilla/5.0 (compatible; YandexRenderResourcesBot/1.0; +http://yandex.com/bots) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/81.0.4044.268';

const GPCE_HUMAN = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/146.0.0.0 Mobile Safari/537.36';

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    keepBrowserSession($this);
});

dataset('play agents', [
    'crawler' => [GPCE_CRAWLER, false],
    'human' => [GPCE_HUMAN, true],
]);

dataset('demo play agents', [
    'crawler' => [GPCE_CRAWLER, false],
    'no user agent' => ['', false],
    'human' => [GPCE_HUMAN, true],
]);

dataset('page counted games', [
    'jeopardy' => [GameContentService::GAME_JEOPARDY, 'jeopardy'],
    'tickets' => [GameContentService::GAME_TICKETS, 'tickets'],
    'true-false' => [GameContentService::GAME_TRUE_FALSE, 'true-false'],
    'odd-one-out' => [GameContentService::GAME_ODD_ONE_OUT, 'odd-one-out'],
    'match-pairs' => [GameContentService::GAME_MATCH_PAIRS, 'match-pairs'],
    'grouping' => [GameContentService::GAME_GROUPING, 'grouping'],
]);

function gpceSet(string $gameKey): ContentSet
{
    $set = GameSetFactory::create(User::factory()->create(), $gameKey, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);

    Auth::logout();

    return $set;
}

function gpceBoot(TestResponse $response): array
{
    preg_match('/<script type="application\/json" data-game-play-record>(.*?)<\/script>/s', (string) $response->getContent(), $matches);

    return (array) json_decode((string) ($matches[1] ?? '[]'), true);
}

function gpceHeaders(string $agent): array
{
    return [
        'X-Requested-With' => 'XMLHttpRequest',
        'User-Agent' => $agent,
        'Origin' => 'http://localhost',
        'Sec-Fetch-Site' => 'same-origin',
    ];
}

it('serves a set page to every agent but counts its play only for a person', function (string $agent, bool $counted, string $gameKey, string $path): void {
    $set = gpceSet($gameKey);
    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturnTrue();

    $boot = gpceBoot($this->withHeaders(['User-Agent' => $agent])->get('/uz/games/'.$path.'/'.$set->uuid)->assertOk());

    $this->withHeaders(gpceHeaders($agent))
        ->postJson((string) $boot['url'], ['game' => $boot['game'], 'play_token' => $boot['token']])
        ->assertOk();

    if ($counted) {
        $spy->shouldHaveReceived('tryRecordGamePlay')->with(DailyAnalyticsService::CONTEXT_CONTENT_SET, $gameKey, (string) $set->getKey(), (int) $set->getKey())->once();
    } else {
        $spy->shouldNotHaveReceived('tryRecordGamePlay');
    }
})->with('play agents')->with('page counted games');

it('starts a free-game round for every agent but counts the play only for a person', function (string $agent, bool $counted, string $game, array $start): void {
    $spy = $this->spy(DailyAnalyticsService::class);
    $headers = ['User-Agent' => $agent, 'X-Requested-With' => 'XMLHttpRequest'];
    $playToken = (string) $this->withHeaders($headers)->get('/uz/games/'.$game)->assertOk()->viewData('playToken');

    $this->withHeaders($headers)
        ->postJson('/uz/api/free-games/'.$game.'/rounds', [...$start, 'username' => 'Geo Player', 'play_token' => $playToken])
        ->assertOk();

    if ($counted) {
        $spy->shouldHaveReceived('recordGamePlay')->with(DailyAnalyticsService::CONTEXT_FREE_GAME, $game)->once();
    } else {
        $spy->shouldNotHaveReceived('recordGamePlay', [DailyAnalyticsService::CONTEXT_FREE_GAME, $game]);
    }
})->with('play agents')->with([
    'colors' => ['colors', []],
    'memory' => ['memory', []],
    'flags' => ['flags', ['level' => 20]],
    'mental-arithmetic' => ['mental-arithmetic', ['settings' => ['operation' => 'add', 'law' => 'simple', 'digits' => 1, 'numbers' => 2, 'examples' => 5, 'pause_ms' => 1000]]],
]);

it('completes a tug-of-war round for every agent but counts the play only for a person', function (string $source, string $agent, bool $counted): void {
    $set = $source === 'content set' ? gpceSet(GameContentService::GAME_TUG_OF_WAR) : null;
    $page = '/uz/games/tug-of-war/'.($set?->uuid ?? 'biology');
    $context = $set ? DailyAnalyticsService::CONTEXT_CONTENT_SET : DailyAnalyticsService::CONTEXT_DEMO;
    $subject = $set ? (string) $set->getKey() : 'biology';

    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturnTrue();
    $this->withHeaders(['User-Agent' => $agent]);

    preg_match('/playToken:\s*"([a-f0-9]{40})"/', (string) $this->get($page)->assertOk()->getContent(), $matches);

    $round = $this->postJson($page.'/rounds', ['play_token' => (string) ($matches[1] ?? '')])->assertOk();

    $this->postJson($page.'/results', [
        'play_token' => (string) $round->json('play_token'),
        'round_token' => (string) $round->json('round_token'),
        'winner' => 'left',
        'reason' => 'rope',
        'elapsed_ms' => 0,
    ])->assertOk();

    if ($counted) {
        $spy->shouldHaveReceived('tryRecordGamePlay')->with($context, GameContentService::GAME_TUG_OF_WAR, $subject, ...($set ? [(int) $set->getKey()] : []))->once();
    } else {
        $spy->shouldNotHaveReceived('tryRecordGamePlay');
    }
})->with(['demo', 'content set'])->with('demo play agents');

it('records a guest gameplay event only for a person', function (string $agent, bool $counted, string $event): void {
    app('request')->headers->set('User-Agent', $agent);
    Redis::spy();

    app(DailyAnalyticsService::class)->recordUserEvent($event, null, 'colors');

    if ($counted) {
        Redis::shouldHaveReceived('pipeline')->once();
    } else {
        Redis::shouldNotHaveReceived('pipeline');
    }
})->with('demo play agents')->with([
    'start' => DailyAnalyticsService::EVENT_GAMEPLAY_START,
    'submit' => DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
]);

it('counts a free-game or set play only for a person, an absent user agent included', function (string $agent, bool $counted): void {
    $spy = $this->spy(DailyAnalyticsService::class);
    $set = gpceSet(GameContentService::GAME_TRUE_FALSE);
    app('request')->headers->set('User-Agent', $agent);

    app(App\Services\Games\FreeGameLeaderboardService::class)->analytics('colors');
    app(App\Services\Games\GamePlayStatsService::class)->recordPlay($set, GameContentService::GAME_TRUE_FALSE);

    if ($counted) {
        $spy->shouldHaveReceived('recordGamePlay')->with(DailyAnalyticsService::CONTEXT_FREE_GAME, 'colors')->once();
        $spy->shouldHaveReceived('recordGamePlay')->with(DailyAnalyticsService::CONTEXT_CONTENT_SET, GameContentService::GAME_TRUE_FALSE, (string) $set->getKey(), (int) $set->getKey())->once();
    } else {
        $spy->shouldNotHaveReceived('recordGamePlay');
    }
})->with('demo play agents');
