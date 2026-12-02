<?php

use App\Models\ContentItem;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\FreeGameLeaderboardService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSessionState;
use App\Support\GuestBinding;
use Database\Seeders\EducationSeeder;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    keepBrowserSession($this);
});

function gtsrSessionSnapshot(): array
{
    return app('session.store')->all();
}

function gtsrOverwriteSession(array $snapshot): void
{
    $store = app('session.store');
    $store->flush();
    $store->put($snapshot);
    $store->save();
}

function gtsrFreeHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'X-Requested-With' => 'XMLHttpRequest',
    ];
}

function gtsrTugPlayToken(TestResponse $response): string
{
    fakeAnalyticsRedis();

    preg_match('/playToken:\s*"([a-f0-9]{40})"/', (string) $response->getContent(), $matches);

    return (string) ($matches[1] ?? '');
}

function gtsrPlayRecordBoot(TestResponse $response): array
{
    preg_match('/<script type="application\/json" data-game-play-record>(.*?)<\/script>/s', (string) $response->getContent(), $matches);

    return (array) json_decode((string) ($matches[1] ?? '[]'), true);
}

function gtsrTugResult(string $playToken, string $roundToken): array
{
    return [
        'play_token' => $playToken,
        'round_token' => $roundToken,
        'winner' => 'left',
        'reason' => 'rope',
        'elapsed_ms' => 0,
    ];
}

it('keeps a free-game round alive when a concurrent request saves a stale session payload', function (): void {
    $page = $this->withHeaders(gtsrFreeHeaders())->get('/uz/games/flags')->assertOk();
    $before = gtsrSessionSnapshot();

    $round = $this->withHeaders(gtsrFreeHeaders())
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Geo Player',
            'level' => 20,
            'play_token' => (string) $page->viewData('playToken'),
        ])
        ->assertOk();

    $this->withCookie(GuestBinding::COOKIE, (string) $round->getCookie(GuestBinding::COOKIE)?->getValue());
    gtsrOverwriteSession($before);

    $this->withHeaders(gtsrFreeHeaders())
        ->postJson('/uz/api/free-games/flags/progress', [
            'round_token' => (string) $round->json('round_token'),
            'score' => 3,
        ])
        ->assertOk()
        ->assertJsonPath('progress', 3);

    $this->withHeaders(gtsrFreeHeaders())
        ->postJson('/uz/api/free-games/flags/rankings', [
            'username' => 'Geo Player',
            'level' => 20,
            'score' => 3,
            'duration' => 12,
            'play_token' => (string) $round->json('play_token'),
            'round_token' => (string) $round->json('round_token'),
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertOk()
        ->assertJsonPath('updated', true);
});

it('keeps a tug-of-war play token when a request that loaded before the page saves after it', function (): void {
    $this->get('/uz/games/tug-of-war')->assertOk();
    $before = gtsrSessionSnapshot();

    $playToken = gtsrTugPlayToken($this->get('/uz/games/tug-of-war/biology')->assertOk());

    gtsrOverwriteSession($before);

    $this->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => $playToken])
        ->assertOk()
        ->assertJsonPath('ok', true);
});

it('keeps a tug-of-war round alive when a concurrent request saves a stale session payload', function (): void {
    $playToken = gtsrTugPlayToken($this->get('/uz/games/tug-of-war/biology')->assertOk());
    $before = gtsrSessionSnapshot();

    $round = $this->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => $playToken])->assertOk();

    gtsrOverwriteSession($before);

    $this->postJson('/uz/games/tug-of-war/biology/results', gtsrTugResult(
        (string) $round->json('play_token'),
        (string) $round->json('round_token'),
    ))
        ->assertOk()
        ->assertJsonPath('counted', true);
});

it('keeps a page play-count token when a concurrent request saves a stale session payload', function (): void {
    fakeAnalyticsRedis();
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TRUE_FALSE, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    Auth::logout();

    $this->get('/uz/games/tug-of-war')->assertOk();
    $before = gtsrSessionSnapshot();

    $boot = gtsrPlayRecordBoot($this->get('/uz/games/true-false/'.$set->uuid)->assertOk());

    gtsrOverwriteSession($before);

    $this->withHeaders([
        'X-Requested-With' => 'XMLHttpRequest',
        'User-Agent' => 'Mozilla/5.0 Feature Test',
        'Origin' => 'http://localhost',
        'Sec-Fetch-Site' => 'same-origin',
    ])->postJson((string) $boot['url'], ['game' => $boot['game'], 'play_token' => $boot['token']])
        ->assertOk()
        ->assertJsonPath('data.counted', true);
});

it('does not let a stale session payload reopen a graded true/false statement', function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TRUE_FALSE, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    Auth::logout();
    $item = $set->items->first(fn (ContentItem $item): bool => $item->type === GameContentService::ITEM_TRUE_FALSE);

    $this->get('/uz/games/true-false/'.$set->uuid)->assertOk();
    $before = gtsrSessionSnapshot();

    $this->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => $item->getKey(), 'answer' => true])
        ->assertOk();

    gtsrOverwriteSession($before);

    $this->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => $item->getKey(), 'answer' => false])
        ->assertStatus(409);
});

it('lets a second tab of the same set keep starting rounds after the first tab saves a result', function (): void {
    $tabA = gtsrTugPlayToken($this->get('/uz/games/tug-of-war/biology')->assertOk());
    $tabB = gtsrTugPlayToken($this->get('/uz/games/tug-of-war/biology')->assertOk());

    $round = $this->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => $tabA])->assertOk();
    $this->postJson('/uz/games/tug-of-war/biology/results', gtsrTugResult(
        (string) $round->json('play_token'),
        (string) $round->json('round_token'),
    ))->assertOk();

    $this->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => $tabB])
        ->assertOk()
        ->assertJsonPath('ok', true);

    $fresh = (string) $this->postJson('/uz/games/tug-of-war/biology/play-token')
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->json('play_token');

    expect($fresh)->toBe($tabB);
});

it('accepts a tug-of-war result after an address family switch inside the same session', function (): void {
    $playToken = gtsrTugPlayToken($this->get('/uz/games/tug-of-war/biology')->assertOk());

    $round = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => $playToken])
        ->assertOk();

    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:10:20::5'])
        ->postJson('/uz/games/tug-of-war/biology/results', gtsrTugResult(
            (string) $round->json('play_token'),
            (string) $round->json('round_token'),
        ))
        ->assertOk()
        ->assertJsonPath('counted', true);
});

it('refuses a tug-of-war result from another session on the same address', function (): void {
    $playToken = gtsrTugPlayToken($this->get('/uz/games/tug-of-war/biology')->assertOk());
    $round = $this->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => $playToken])->assertOk();

    keepBrowserSession($this);
    app('session.store')->flush();

    $this->postJson('/uz/games/tug-of-war/biology/results', gtsrTugResult(
        (string) $round->json('play_token'),
        (string) $round->json('round_token'),
    ))
        ->assertForbidden()
        ->assertJsonPath('error', 'Invalid play token');
});

it('accepts a tug-of-war result from another IPv4 network inside the same session', function (): void {
    $playToken = gtsrTugPlayToken($this->get('/uz/games/tug-of-war/biology')->assertOk());

    $round = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => $playToken])
        ->assertOk();

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
        ->postJson('/uz/games/tug-of-war/biology/results', gtsrTugResult(
            (string) $round->json('play_token'),
            (string) $round->json('round_token'),
        ))
        ->assertOk()
        ->assertJsonPath('counted', true);
});

it('accepts free-game progress after an address family switch and refuses it from another session', function (): void {
    $page = $this->withHeaders(gtsrFreeHeaders())->get('/uz/games/flags')->assertOk();

    $round = $this->withHeaders(gtsrFreeHeaders())
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Geo Player',
            'level' => 20,
            'play_token' => (string) $page->viewData('playToken'),
        ])
        ->assertOk();
    $roundToken = (string) $round->json('round_token');

    $this->withHeaders(gtsrFreeHeaders())
        ->withServerVariables(['REMOTE_ADDR' => '2001:db8:10:20::5'])
        ->postJson('/uz/api/free-games/flags/progress', ['round_token' => $roundToken, 'score' => 2])
        ->assertOk()
        ->assertJsonPath('progress', 2);

    $this->withHeaders(gtsrFreeHeaders())
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
        ->postJson('/uz/api/free-games/flags/progress', ['round_token' => $roundToken, 'score' => 3])
        ->assertOk();

    keepBrowserSession($this, str_repeat('x', 40));
    app('session.store')->flush();

    $this->withHeaders(gtsrFreeHeaders())
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->postJson('/uz/api/free-games/flags/progress', ['round_token' => $roundToken, 'score' => 4])
        ->assertForbidden();
});

it('logs one structured warning per refusal reason and window', function (): void {
    Log::spy();

    $this->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => str_repeat('a', 40)])->assertForbidden();
    $this->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => str_repeat('b', 40)])->assertForbidden();

    Log::shouldHaveReceived('warning')
        ->with('games.round_refused', [
            'game' => 'tug-of-war',
            'endpoint' => 'demo_round_start',
            'reason' => 'invalid_play_token',
            'status' => 403,
        ])
        ->once();

    $this->travel(61)->seconds();
    $this->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => str_repeat('c', 40)])->assertForbidden();

    Log::shouldHaveReceived('warning')->with('games.round_refused', Mockery::any())->twice();
});

it('drops guest play tokens when the session id is regenerated at sign-in', function (): void {
    $playToken = gtsrTugPlayToken($this->get('/uz/games/tug-of-war/biology')->assertOk());

    $store = app('session.store');
    $store->regenerate();
    $store->save();
    keepBrowserSession($this, $store->getId());

    $this->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => $playToken])
        ->assertForbidden()
        ->assertJsonPath('error', 'Invalid play token');
});

it('lets only one of two overlapping submits of one free-game round write and count', function (): void {
    $page = $this->withHeaders(gtsrFreeHeaders())->get('/uz/games/flags')->assertOk();

    $round = $this->withHeaders(gtsrFreeHeaders())
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Geo Player',
            'level' => 20,
            'play_token' => (string) $page->viewData('playToken'),
        ])
        ->assertOk();

    $this->withHeaders(gtsrFreeHeaders())
        ->postJson('/uz/api/free-games/flags/progress', [
            'round_token' => (string) $round->json('round_token'),
            'score' => 3,
        ])
        ->assertOk();

    $result = fn (int $duration): array => [
        'username' => 'Geo Player',
        'level' => 20,
        'score' => 3,
        'duration' => $duration,
        'play_token' => (string) $round->json('play_token'),
        'round_token' => (string) $round->json('round_token'),
        'result_token' => bin2hex(random_bytes(16)),
    ];

    $state = new class extends GameSessionState
    {
        public ?Closure $overlap = null;

        public function get(Session $session, string $name): mixed
        {
            $value = parent::get($session, $name);

            if ($name === 'free-games:flags:last-submit' && $this->overlap instanceof Closure) {
                $overlap = $this->overlap;
                $this->overlap = null;
                $overlap($session);
            }

            return $value;
        }
    };

    $overlapStatus = null;
    $state->overlap = function (Session $session) use (&$overlapStatus, $result): void {
        try {
            app(FreeGameLeaderboardService::class)->submit('flags', null, $result(13), (string) request()->ip(), $session, 'Pest Test Browser');
            $overlapStatus = 200;
        } catch (HttpResponseException $refused) {
            $overlapStatus = $refused->getResponse()->getStatusCode();
        }
    };
    app()->instance(GameSessionState::class, $state);
    $analytics = $this->spy(DailyAnalyticsService::class);

    $this->withHeaders(gtsrFreeHeaders())
        ->postJson('/uz/api/free-games/flags/rankings', $result(12))
        ->assertOk()
        ->assertJsonPath('updated', true);

    expect($overlapStatus)->toBe(429);
    $analytics->shouldHaveReceived('recordUserEvent')
        ->with(DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT, Mockery::any(), 'flags')
        ->once();
});

it('keeps the result-token claim and the round clear of a free-game submit inside the round lock', function (): void {
    $page = $this->withHeaders(gtsrFreeHeaders())->get('/uz/games/flags')->assertOk();

    $round = $this->withHeaders(gtsrFreeHeaders())
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Geo Player',
            'level' => 20,
            'play_token' => (string) $page->viewData('playToken'),
        ])
        ->assertOk();

    $this->withHeaders(gtsrFreeHeaders())
        ->postJson('/uz/api/free-games/flags/progress', [
            'round_token' => (string) $round->json('round_token'),
            'score' => 3,
        ])
        ->assertOk();

    $result = fn (int $duration): array => [
        'username' => 'Geo Player',
        'level' => 20,
        'score' => 3,
        'duration' => $duration,
        'play_token' => (string) $round->json('play_token'),
        'round_token' => (string) $round->json('round_token'),
        'result_token' => bin2hex(random_bytes(16)),
    ];

    $state = new class extends GameSessionState
    {
        public ?Closure $overlap = null;

        public int $roundReads = 0;

        public function get(Session $session, string $name): mixed
        {
            $value = parent::get($session, $name);

            if ($name === 'free-games:flags:round-token' && ++$this->roundReads === 2 && $this->overlap instanceof Closure) {
                $overlap = $this->overlap;
                $this->overlap = null;
                $overlap($session);
            }

            return $value;
        }
    };

    $overlapStatus = null;
    $state->overlap = function (Session $session) use (&$overlapStatus, $result): void {
        try {
            app(FreeGameLeaderboardService::class)->submit('flags', null, $result(13), (string) request()->ip(), $session, 'Pest Test Browser');
            $overlapStatus = 200;
        } catch (HttpResponseException $refused) {
            $overlapStatus = $refused->getResponse()->getStatusCode();
        }
    };
    app()->instance(GameSessionState::class, $state);
    $analytics = $this->spy(DailyAnalyticsService::class);

    $this->withHeaders(gtsrFreeHeaders())
        ->postJson('/uz/api/free-games/flags/rankings', $result(12))
        ->assertOk()
        ->assertJsonPath('updated', true);

    expect($state->roundReads)->toBeGreaterThanOrEqual(2)
        ->and($overlapStatus)->toBe(429);
    $analytics->shouldHaveReceived('recordUserEvent')
        ->with(DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT, Mockery::any(), 'flags')
        ->once();
});
