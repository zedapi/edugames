<?php

use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSessionState;
use App\Services\Games\TugOfWarRoundService;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    keepBrowserSession($this);
    $this->analyticsRedis = fakeAnalyticsRedis();
    config(['edugames.games.play_cooldown_seconds' => 0]);
});

dataset('tug-of-war guest round paths', [
    'subject demo' => ['/uz/games/tug-of-war/biology'],
    'math demo' => ['/uz/games/tug-of-war/math'],
]);

dataset('tug-of-war round paths', [
    'subject demo' => [fn (): string => '/uz/games/tug-of-war/biology'],
    'math demo' => [fn (): string => '/uz/games/tug-of-war/math'],
    'content set' => [fn (): string => '/uz/games/tug-of-war/'.GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR)->uuid],
]);

function twrdPlayToken(object $test, string $page): string
{
    preg_match('/playToken:\s*"([a-f0-9]{40})"/', (string) $test->get($page)->assertOk()->getContent(), $matches);

    return (string) ($matches[1] ?? '');
}

function twrdStart(object $test, string $page, string $playToken): TestResponse
{
    return $test->postJson($page.'/rounds', ['play_token' => $playToken])->assertOk();
}

function twrdResult(object $test, string $page, string $playToken, string $roundToken, string $query = ''): TestResponse
{
    return $test->postJson($page.'/results'.$query, [
        'play_token' => $playToken,
        'round_token' => $roundToken,
        'winner' => 'left',
        'reason' => 'rope',
        'elapsed_ms' => 0,
    ]);
}

it('saves a finished round whose result arrives after the next round started', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $first = twrdStart($this, $page, $playToken);
    $next = twrdStart($this, $page, $playToken);

    twrdResult($this, $page, $playToken, (string) $first->json('round_token'))
        ->assertOk()
        ->assertJsonPath('counted', true);

    $this->travel(3)->seconds();

    twrdResult($this, $page, $playToken, (string) $next->json('round_token'))
        ->assertOk()
        ->assertJsonPath('counted', true);

    expect($this->analyticsRedis->plays())->toBe(2);
})->with('tug-of-war round paths');

it('saves the rounds of two tabs that play the same set at once', function (string $page): void {
    $tabA = twrdPlayToken($this, $page);
    $tabB = twrdPlayToken($this, $page);
    $roundA = twrdStart($this, $page, $tabA);
    $roundB = twrdStart($this, $page, $tabB);

    twrdResult($this, $page, $tabB, (string) $roundB->json('round_token'))->assertOk()->assertJsonPath('counted', true);
    $this->travel(3)->seconds();
    twrdResult($this, $page, $tabA, (string) $roundA->json('round_token'))->assertOk()->assertJsonPath('counted', true);
    $this->travel(3)->seconds();

    twrdStart($this, $page, $tabA);
    twrdStart($this, $page, $tabB);
})->with('tug-of-war round paths');

it('keeps the play token across a result so a concurrent start is not refused', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $round = twrdStart($this, $page, $playToken);

    twrdResult($this, $page, $playToken, (string) $round->json('round_token'))
        ->assertOk()
        ->assertJsonPath('play_token', $playToken);

    twrdStart($this, $page, $playToken)->assertJsonPath('play_token', $playToken);
})->with('tug-of-war round paths');

it('answers a resent result as saved without counting it twice', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $round = twrdStart($this, $page, $playToken);

    twrdResult($this, $page, $playToken, (string) $round->json('round_token'))->assertOk()->assertJsonPath('counted', true);
    $this->travel(3)->seconds();
    twrdResult($this, $page, $playToken, (string) $round->json('round_token'), '?retry=1')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('counted', false);

    expect($this->analyticsRedis->plays())->toBe(1);
    expect($this->analyticsRedis->events(DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT))->toBe(1);
})->with('tug-of-war round paths');

it('still refuses a forged round token and keeps every tracked round', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $first = twrdStart($this, $page, $playToken);
    $second = twrdStart($this, $page, $playToken);

    twrdResult($this, $page, $playToken, str_repeat('f', 40))
        ->assertStatus(409)
        ->assertJsonPath('error', 'Invalid round token');

    twrdResult($this, $page, $playToken, (string) $first->json('round_token'))->assertOk()->assertJsonPath('counted', true);
    $this->travel(3)->seconds();
    twrdResult($this, $page, $playToken, (string) $second->json('round_token'))->assertOk()->assertJsonPath('counted', true);
})->with('tug-of-war round paths');

it('still refuses a superseded round from another user agent without consuming it', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $first = twrdStart($this, $page, $playToken);
    twrdStart($this, $page, $playToken);

    $this->withHeaders(['User-Agent' => 'Other Browser']);
    twrdResult($this, $page, $playToken, (string) $first->json('round_token'))
        ->assertStatus(409)
        ->assertJsonPath('error', 'Invalid round token');

    $this->withHeaders(['User-Agent' => 'Symfony']);
    twrdResult($this, $page, $playToken, (string) $first->json('round_token'))->assertOk()->assertJsonPath('counted', true);
})->with('tug-of-war round paths');

it('still refuses a superseded round from another guest session', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $first = twrdStart($this, $page, $playToken);
    twrdStart($this, $page, $playToken);

    keepBrowserSession($this);
    app('session.store')->flush();
    $otherToken = twrdPlayToken($this, $page);

    twrdResult($this, $page, $otherToken, (string) $first->json('round_token'))
        ->assertStatus(409)
        ->assertJsonPath('error', 'Round not started');
})->with('tug-of-war guest round paths');

it('saves a signed-in round after the session id is regenerated mid-round', function (string $page): void {
    $user = auth()->user() ?? User::factory()->create();
    $this->actingAs($user);
    $playToken = twrdPlayToken($this, $page);
    $round = (string) twrdStart($this, $page, $playToken)->json('round_token');

    keepBrowserSession($this);
    app('session.store')->flush();
    $this->actingAs($user);
    $freshToken = twrdPlayToken($this, $page);

    twrdResult($this, $page, $freshToken, $round)->assertOk()->assertJsonPath('counted', true);
    $this->travel(3)->seconds();
    twrdResult($this, $page, $freshToken, $round)->assertOk()->assertJsonPath('counted', false);
})->with('tug-of-war round paths');

it('never hands a signed-in round to another user or a guest after the session changes', function (string $page): void {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $playToken = twrdPlayToken($this, $page);
    $round = (string) twrdStart($this, $page, $playToken)->json('round_token');

    keepBrowserSession($this);
    app('session.store')->flush();
    $this->actingAs(User::factory()->create());
    twrdResult($this, $page, twrdPlayToken($this, $page), $round)
        ->assertStatus(409)
        ->assertJsonPath('error', 'Round not started');

    keepBrowserSession($this);
    app('session.store')->flush();
    app('auth')->forgetGuards();
    twrdResult($this, $page, twrdPlayToken($this, $page), $round)
        ->assertStatus(409)
        ->assertJsonPath('error', 'Round not started');

    keepBrowserSession($this);
    app('session.store')->flush();
    $this->actingAs($owner)->withHeaders(['User-Agent' => 'Other Browser']);
    twrdResult($this, $page, twrdPlayToken($this, $page), $round)
        ->assertStatus(409)
        ->assertJsonPath('error', 'Invalid round token');
})->with('tug-of-war guest round paths');

it('consumes nothing when a result is refused inside the submit cooldown', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $first = (string) twrdStart($this, $page, $playToken)->json('round_token');
    $second = (string) twrdStart($this, $page, $playToken)->json('round_token');

    twrdResult($this, $page, $playToken, $first)->assertOk()->assertJsonPath('counted', true);
    twrdResult($this, $page, $playToken, $second)->assertStatus(429);

    $this->travel(3)->seconds();
    twrdResult($this, $page, $playToken, $second, '?retry=1')->assertOk()->assertJsonPath('counted', true);

    expect($this->analyticsRedis->plays())->toBe(2);
})->with('tug-of-war round paths');

it('consumes nothing when a result is refused for an impossible elapsed time', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $round = (string) twrdStart($this, $page, $playToken)->json('round_token');

    $this->postJson($page.'/results', [
        'play_token' => $playToken,
        'round_token' => $round,
        'winner' => 'left',
        'reason' => 'rope',
        'elapsed_ms' => 3600000,
    ])->assertStatus(422)->assertJsonPath('error', 'Invalid elapsed time');

    twrdResult($this, $page, $playToken, $round, '?retry=1')->assertOk()->assertJsonPath('counted', true);

    expect($this->analyticsRedis->plays())->toBe(1);
})->with('tug-of-war round paths');

it('leaves the round open and answers 503 when the analytics store cannot count the play', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $round = (string) twrdStart($this, $page, $playToken)->json('round_token');
    $this->analyticsRedis->failures = 1;

    twrdResult($this, $page, $playToken, $round)
        ->assertStatus(503)
        ->assertJsonPath('error', 'Play not recorded');

    expect($this->analyticsRedis->plays())->toBe(0)
        ->and($this->analyticsRedis->events(DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT))->toBe(0);

    twrdResult($this, $page, $playToken, $round, '?retry=1')->assertOk()->assertJsonPath('counted', true);
    $this->travel(3)->seconds();
    twrdResult($this, $page, $playToken, $round, '?retry=1')->assertOk()->assertJsonPath('counted', false);

    expect($this->analyticsRedis->plays())->toBe(1)
        ->and($this->analyticsRedis->events(DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT))->toBe(1);
})->with('tug-of-war round paths');

it('treats a pipeline reply of false as a play that was not counted', function (): void {
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    $round = (string) twrdStart($this, $page, $playToken)->json('round_token');
    $this->analyticsRedis->replies = [1, true, false];

    twrdResult($this, $page, $playToken, $round)->assertStatus(503);

    $this->analyticsRedis->replies = [1, true, 1, true];
    twrdResult($this, $page, $playToken, $round, '?retry=1')->assertOk()->assertJsonPath('counted', true);
});

it('runs the analytics counters on phpredis, which answers an error reply with false', function (): void {
    expect(config('database.redis.client'))->toBe('phpredis')
        ->and((string) file_get_contents(base_path('.env.example')))->toContain("REDIS_CLIENT=phpredis\n")
        ->and(json_decode((string) file_get_contents(base_path('composer.json')), true)['require'])
        ->toHaveKey('ext-redis')
        ->and(json_decode((string) file_get_contents(base_path('composer.json')), true)['require'])
        ->not->toHaveKey('predis/predis');
});

it('keeps answering other play counters while the analytics store is down', function (): void {
    $this->analyticsRedis->failures = 1;

    app(DailyAnalyticsService::class)->recordGamePlay(DailyAnalyticsService::CONTEXT_DEMO, GameContentService::GAME_TUG_OF_WAR, 'biology');

    expect($this->analyticsRedis->plays())->toBe(0)
        ->and(app(DailyAnalyticsService::class)->tryRecordGamePlay(DailyAnalyticsService::CONTEXT_DEMO, GameContentService::GAME_TUG_OF_WAR, 'biology'))->toBeTrue()
        ->and($this->analyticsRedis->plays())->toBe(1);
});

function twrdViewer(object $test, string $page): string
{
    preg_match('/resultViewer:\s*"([a-f0-9]{32})"/', (string) $test->get($page)->assertOk()->getContent(), $matches);

    return (string) ($matches[1] ?? '');
}

it('marks outbox entries with a viewer that follows the user, is shared by guests and never reveals an id', function (): void {
    $page = '/uz/games/tug-of-war/biology';
    $guest = twrdViewer($this, $page);

    keepBrowserSession($this);
    app('session.store')->flush();
    $otherGuest = twrdViewer($this, $page);

    $user = User::factory()->create();
    $this->actingAs($user);
    $signedIn = twrdViewer($this, $page);

    keepBrowserSession($this);
    app('session.store')->flush();
    $this->actingAs($user);
    $sameUserNewSession = twrdViewer($this, $page);

    $this->actingAs(User::factory()->create());
    $otherUser = twrdViewer($this, $page);

    expect($guest)->toMatch('/^[a-f0-9]{32}$/')
        ->and($otherGuest)->toBe($guest)
        ->and($signedIn)->not->toBe($guest)
        ->and($sameUserNewSession)->toBe($signedIn)
        ->and($otherUser)->not->toBe($signedIn)
        ->and($signedIn)->not->toBe(substr(hash('sha256', 'tug-of-war-result-viewer|user:'.$user->getKey()), 0, 32));
});

it('lists the markers of previous app keys so a key rotation does not strand outbox entries', function (): void {
    $page = '/uz/games/tug-of-war/biology';
    $before = twrdViewer($this, $page);
    $oldKey = (string) config('app.key');

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$oldKey]]);

    $html = (string) $this->get($page)->assertOk()->getContent();
    preg_match('/previousResultViewers:\s*(\[[^\]]*\])/', $html, $matches);

    expect(twrdViewer($this, $page))->not->toBe($before)
        ->and(json_decode((string) ($matches[1] ?? '[]'), true))->toBe([$before]);
});

function twrdRoundScopes(int $userId): array
{
    return (array) app(GameSessionState::class)->getIn('user:'.$userId, sprintf('tug-of-war:%s:round-scopes', sha1('demo:biology')));
}

function twrdStartInSession(User $user, string $sessionId): int
{
    $session = new Store('test', new ArraySessionHandler(120), $sessionId);
    $state = app(GameSessionState::class);
    $state->put($session, sprintf('tug-of-war:%s:play-token', sha1('demo:biology')), str_repeat('b', 40), 600);

    try {
        app(TugOfWarRoundService::class)->startDemoRound('biology', GameContentService::GAME_TUG_OF_WAR, $user, $session, str_repeat('b', 40), 'Symfony');

        return 200;
    } catch (HttpResponseException $refused) {
        return $refused->getResponse()->getStatusCode();
    }
}

it('remembers at most four session scopes per signed-in user and source', function (): void {
    $user = User::factory()->create();
    $sessions = array_map(fn (int $index): string => str_pad((string) $index, 40, 'x'), range(1, 5));

    foreach ($sessions as $sessionId) {
        expect(twrdStartInSession($user, $sessionId))->toBe(200);
        $this->travel(1)->seconds();
    }

    expect(twrdRoundScopes((int) $user->getKey()))
        ->toBe(array_map('sha1', array_reverse(array_slice($sessions, 1))));
});

it('never drops a session scope when two starts of one user overlap', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $user = User::factory()->create();
    $state = twrdOverlapState('round-scopes');
    $state->watch = sprintf('tug-of-war:%s:round-scopes', sha1('demo:biology'));

    $nested = null;
    $state->overlap = function () use (&$nested, $user): void {
        $nested = twrdStartInSession($user, str_repeat('n', 40));
    };

    expect(twrdStartInSession($user, str_repeat('o', 40)))->toBe(200);

    $scopes = twrdRoundScopes((int) $user->getKey());

    expect($scopes)->toContain(sha1(str_repeat('o', 40)));

    if ($nested === 200) {
        expect($scopes)->toContain(sha1(str_repeat('n', 40)));
    } else {
        expect($nested)->toBe(429);
    }
});

it('answers a counted round counted:false after newer starts evicted it', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $round = (string) twrdStart($this, $page, $playToken)->json('round_token');

    twrdResult($this, $page, $playToken, $round)->assertOk()->assertJsonPath('counted', true);

    foreach (range(1, 4) as $newer) {
        $this->travel(1)->seconds();
        twrdStart($this, $page, $playToken);
    }

    $this->travel(3)->seconds();
    twrdResult($this, $page, $playToken, $round, '?retry=1')->assertOk()->assertJsonPath('counted', false);

    expect($this->analyticsRedis->plays())->toBe(1);
})->with('tug-of-war round paths');

it('answers a counted round counted:false after its tracked lifetime passed', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);
    $round = (string) twrdStart($this, $page, $playToken)->json('round_token');

    twrdResult($this, $page, $playToken, $round)->assertOk()->assertJsonPath('counted', true);

    $this->travel(7300)->seconds();
    $freshToken = twrdPlayToken($this, $page);
    twrdResult($this, $page, $freshToken, $round, '?retry=1')->assertOk()->assertJsonPath('counted', false);

    expect($this->analyticsRedis->plays())->toBe(1);
})->with('tug-of-war round paths');

it('answers a counted round counted:false when a second tab or session resends it', function (): void {
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    $round = (string) twrdStart($this, $page, $playToken)->json('round_token');

    twrdResult($this, $page, $playToken, $round)->assertOk()->assertJsonPath('counted', true);

    keepBrowserSession($this);
    app('session.store')->flush();
    $this->travel(3)->seconds();
    twrdResult($this, $page, twrdPlayToken($this, $page), $round, '?retry=1')->assertOk()->assertJsonPath('counted', false);

    expect($this->analyticsRedis->plays())->toBe(1);
});

it('still refuses an uncounted unknown round so the client can restart it', function (): void {
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    twrdStart($this, $page, $playToken);

    twrdResult($this, $page, $playToken, str_repeat('f', 40))
        ->assertStatus(409)
        ->assertJsonPath('error', 'Invalid round token');
});

it('tracks only the four newest rounds of a session', function (): void {
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    $rounds = [];

    foreach (range(1, 5) as $second) {
        $rounds[] = (string) twrdStart($this, $page, $playToken)->json('round_token');
        $this->travel(1)->seconds();
    }

    twrdResult($this, $page, $playToken, $rounds[0])
        ->assertStatus(409)
        ->assertJsonPath('error', 'Invalid round token');

    foreach (array_slice($rounds, 1) as $roundToken) {
        $this->travel(3)->seconds();
        twrdResult($this, $page, $playToken, $roundToken)->assertOk()->assertJsonPath('counted', true);
    }
});

it('still refuses a tracked round that outlived its lifetime while a newer round kept the key alive', function (): void {
    config(['session.lifetime' => 600]);
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    $old = (string) twrdStart($this, $page, $playToken)->json('round_token');

    $this->travel(7000)->seconds();
    $playToken = twrdPlayToken($this, $page);
    $fresh = (string) twrdStart($this, $page, $playToken)->json('round_token');
    $this->travel(201)->seconds();

    twrdResult($this, $page, $playToken, $old)
        ->assertStatus(409)
        ->assertJsonPath('error', 'Invalid round token');

    twrdResult($this, $page, $playToken, $fresh)->assertOk()->assertJsonPath('counted', true);
});

it('saves a round the previous release started', function (): void {
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    $session = app('session.store');
    $roundToken = str_repeat('a', 40);

    app(GameSessionState::class)->put($session, sprintf('tug-of-war:%s:round', sha1('demo:biology')), [
        'token' => $roundToken,
        'issued_at' => now()->getTimestamp(),
        'user_agent_hash' => sha1('symfony'),
        'user_id' => 0,
    ], 7200);

    twrdResult($this, $page, $playToken, $roundToken)->assertOk()->assertJsonPath('counted', true);
});

it('keeps the newest live round where the previous release reads it', function (): void {
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    $older = (string) twrdStart($this, $page, $playToken)->json('round_token');
    $this->travel(1)->seconds();
    $newest = (string) twrdStart($this, $page, $playToken)->json('round_token');

    $state = app(GameSessionState::class)->get(app('session.store'), sprintf('tug-of-war:%s:round', sha1('demo:biology')));

    expect($state['token'])->toBe($newest)
        ->and($state['issued_at'])->toBe(now()->getTimestamp())
        ->and($state['user_agent_hash'])->toBe(sha1('symfony'))
        ->and($state['user_id'])->toBe(0)
        ->and(array_column($state['previous'], 'token'))->toBe([$older]);

    twrdResult($this, $page, $playToken, $newest)->assertOk();

    $state = app(GameSessionState::class)->get(app('session.store'), sprintf('tug-of-war:%s:round', sha1('demo:biology')));

    expect($state)->not->toHaveKey('token')
        ->and(array_column($state['previous'], 'token'))->toBe([$newest, $older]);
});

it('tells the page how long a round stays savable', function (string $page): void {
    expect((string) $this->get($page)->assertOk()->getContent())
        ->toContain('roundTtlSeconds: '.TugOfWarRoundService::ROUND_TTL_SECONDS.',')
        ->toContain('id="winnerSavePendingText"')
        ->toContain('id="winnerSaveNoticeText"');
})->with('tug-of-war round paths');

it('hands a fresh play token and CSRF token to a GET refresh', function (string $page): void {
    $playToken = twrdPlayToken($this, $page);

    $this->getJson($page.'/play-token')
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertJsonPath('play_token', $playToken)
        ->assertJsonPath('csrf_token', app('session.store')->token());

    $this->postJson($page.'/play-token')
        ->assertOk()
        ->assertJsonPath('play_token', $playToken);
})->with('tug-of-war round paths');

it('logs a refused retry under its own attempt', function (): void {
    Log::spy();
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);

    twrdResult($this, $page, $playToken, str_repeat('f', 40))->assertStatus(409);
    twrdResult($this, $page, $playToken, str_repeat('f', 40), '?retry=1')->assertStatus(409);

    Log::shouldHaveReceived('warning')
        ->with('games.round_refused', [
            'game' => 'tug-of-war',
            'endpoint' => 'demo_result',
            'reason' => 'round_not_started',
            'status' => 409,
        ])
        ->once();
    Log::shouldHaveReceived('warning')
        ->with('games.round_refused', [
            'game' => 'tug-of-war',
            'endpoint' => 'demo_result',
            'reason' => 'round_not_started',
            'status' => 409,
            'attempt' => 'retry',
        ])
        ->once();
});

function twrdOverlapState(string $name): GameSessionState
{
    $state = new class extends GameSessionState
    {
        public string $watch = '';

        public ?Closure $overlap = null;

        public ?Closure $afterLock = null;

        public function getIn(string $scope, string $name): mixed
        {
            $value = parent::getIn($scope, $name);

            if ($name === $this->watch && $this->overlap instanceof Closure) {
                $overlap = $this->overlap;
                $this->overlap = null;
                $overlap(app('session.store'));
            }

            return $value;
        }

        public function exclusivelyIn(string $scope, string $name, callable $callback): mixed
        {
            $result = parent::exclusivelyIn($scope, $name, $callback);

            if ($name === $this->watch && $this->afterLock instanceof Closure) {
                $afterLock = $this->afterLock;
                $this->afterLock = null;
                $afterLock(app('session.store'));
            }

            return $result;
        }
    };

    $state->watch = sprintf('tug-of-war:%s:%s', sha1('demo:biology'), $name);
    app()->instance(GameSessionState::class, $state);

    return $state;
}

function twrdNestedResult(Session $session, string $playToken, string $roundToken): int
{
    try {
        app(TugOfWarRoundService::class)->completeDemoRound('biology', GameContentService::GAME_TUG_OF_WAR, null, $session, [
            'play_token' => $playToken,
            'round_token' => $roundToken,
            'winner' => 'left',
            'reason' => 'rope',
            'elapsed_ms' => 0,
        ], 'Symfony');

        return 200;
    } catch (HttpResponseException $refused) {
        return $refused->getResponse()->getStatusCode();
    }
}

it('lets only one of two concurrent results of different tracked rounds pass the submit cooldown', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $state = twrdOverlapState('last-submit');
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    $first = (string) twrdStart($this, $page, $playToken)->json('round_token');
    $second = (string) twrdStart($this, $page, $playToken)->json('round_token');

    $nested = null;
    $state->overlap = function (Session $session) use (&$nested, $playToken, $second): void {
        $nested = twrdNestedResult($session, $playToken, $second);
    };

    twrdResult($this, $page, $playToken, $first)->assertOk()->assertJsonPath('counted', true);

    expect($nested)->toBe(429);
    expect($this->analyticsRedis->plays())->toBe(1);
});

it('writes the submit cooldown before the round lock is released', function (): void {
    $state = twrdOverlapState('round');
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    $first = (string) twrdStart($this, $page, $playToken)->json('round_token');
    $second = (string) twrdStart($this, $page, $playToken)->json('round_token');

    $nested = null;
    $state->afterLock = function (Session $session) use (&$nested, $playToken, $second): void {
        $nested = twrdNestedResult($session, $playToken, $second);
    };

    twrdResult($this, $page, $playToken, $first)->assertOk()->assertJsonPath('counted', true);

    expect($nested)->toBe(429);
    expect($this->analyticsRedis->plays())->toBe(1);
});

it('counts a round once when two resends of it overlap', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $state = twrdOverlapState('round');
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    $round = (string) twrdStart($this, $page, $playToken)->json('round_token');

    $nested = null;
    $state->overlap = function (Session $session) use (&$nested, $playToken, $round): void {
        $nested = twrdNestedResult($session, $playToken, $round);
        $this->travel(3)->seconds();
    };

    twrdResult($this, $page, $playToken, $round)->assertOk();

    expect($nested)->toBe(429);
    expect($this->analyticsRedis->plays())->toBe(1);
});

it('never revives a round a result consumed while a start was rewriting the tracked list', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $state = twrdOverlapState('round');
    $page = '/uz/games/tug-of-war/biology';
    $playToken = twrdPlayToken($this, $page);
    $round = (string) twrdStart($this, $page, $playToken)->json('round_token');

    $nested = null;
    $state->overlap = function (Session $session) use (&$nested, $playToken, $round): void {
        $nested = twrdNestedResult($session, $playToken, $round);
        $this->travel(3)->seconds();
    };

    twrdStart($this, $page, $playToken);
    twrdResult($this, $page, $playToken, $round)->assertOk();

    expect($nested)->toBe(429);
    expect($this->analyticsRedis->plays())->toBe(1);
});
