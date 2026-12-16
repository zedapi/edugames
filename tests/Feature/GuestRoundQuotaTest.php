<?php

use App\Models\User;
use App\Services\Games\GuestPlayExperiment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    keepBrowserSession($this);
});

it('allows the first three arcade rounds of a day and refuses the fourth in the hard arm', function () {
    guestQuotaConfig();

    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    $refused = guestQuotaStartArcadeRound($this)->assertStatus(403);

    expect($refused->json('ok'))->toBeFalse()
        ->and($refused->json('code'))->toBe('guest_round_quota')
        ->and($refused->json('message'))->toBe(__('games.errors.guest_round_quota', ['limit' => 3]))
        ->and($refused->json('guest_gate.variant'))->toBe('hard')
        ->and($refused->json('guest_gate.limit'))->toBe(3)
        ->and($refused->json('guest_gate.remaining'))->toBe(0)
        ->and($refused->json('guest_gate.register_url'))->toContain('/uz/games/continue/register')
        ->and($refused->json('guest_gate.google_url'))->toContain('/uz/games/continue/google')
        ->and($refused->headers->get('Cache-Control'))->toContain('no-store');
});

it('enforces the quota on the flags rail explicitly', function () {
    guestQuotaConfig();

    foreach (range(1, 3) as $attempt) {
        guestQuotaStartArcadeRound($this, 'flags')->assertOk();
    }

    guestQuotaStartArcadeRound($this, 'flags')
        ->assertStatus(403)
        ->assertJsonPath('code', 'guest_round_quota');
});

it('does not spend a unit on the refusal itself', function () {
    guestQuotaConfig();

    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    guestQuotaStartArcadeRound($this)->assertStatus(403);

    expect(guestQuotaCounterFor(guestQuotaBindingHash()))->toBe(3);

    config(['edugames.guest_round_quota.limit' => 4]);

    guestQuotaStartArcadeRound($this)->assertOk();
});

it('marks the soft arm instead of refusing it, and holds the reshow distance', function () {
    guestQuotaConfig(['edugames.guest_round_quota.experiment.shares' => ['soft' => 10000, 'hard' => 0]]);

    foreach ([1, 2, 3] as $attempt) {
        expect(guestQuotaStartArcadeRound($this)->assertOk()->json('guest_gate.show_modal'))->toBeFalse();
    }

    expect(guestQuotaStartArcadeRound($this)->assertOk()->json('guest_gate.show_modal'))->toBeTrue();

    foreach ([5, 6, 7, 8, 9] as $attempt) {
        expect(guestQuotaStartArcadeRound($this)->assertOk()->json('guest_gate.show_modal'))->toBeFalse();
    }

    expect(guestQuotaStartArcadeRound($this)->assertOk()->json('guest_gate.show_modal'))->toBeTrue();
});

it('never gates or marks the control arm', function () {
    guestQuotaConfig(['edugames.guest_round_quota.experiment.shares' => ['soft' => 0, 'hard' => 0]]);

    foreach (range(1, 8) as $attempt) {
        $response = guestQuotaStartArcadeRound($this)->assertOk();

        expect($response->json('guest_gate'))->toBeNull();
    }
});

it('never counts or gates a signed-in player', function () {
    guestQuotaConfig();

    $this->actingAs(User::factory()->create());

    foreach (range(1, 8) as $attempt) {
        expect(guestQuotaStartArcadeRound($this)->assertOk()->json('guest_gate'))->toBeNull();
    }

    expect(guestQuotaBindingHash())->not->toBe('')
        ->and(guestQuotaCounterFor(guestQuotaBindingHash()))->toBe(0);
});

it('counts one shared allowance across the tug-of-war and arcade rails', function () {
    guestQuotaConfig();

    guestQuotaStartArcadeRound($this)->assertOk();

    $hash = guestQuotaBindingHash();
    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/tug-of-war/chemistry')->assertOk();
    $playToken = (string) data_get($page->viewData('gameConfig'), 'playToken');

    $this->withHeaders(guestQuotaHeaders((string) session()->token()))
        ->postJson('/uz/games/tug-of-war/chemistry/rounds', ['play_token' => $playToken])
        ->assertOk();

    expect(guestQuotaBindingHash())->toBe($hash)
        ->and(guestQuotaCounterFor($hash))->toBe(2);

    $this->withHeaders(guestQuotaHeaders((string) session()->token()))
        ->postJson('/uz/games/tug-of-war/chemistry/rounds', ['play_token' => $playToken])
        ->assertOk();

    $this->withHeaders(guestQuotaHeaders((string) session()->token()))
        ->postJson('/uz/games/tug-of-war/chemistry/rounds', ['play_token' => $playToken])
        ->assertStatus(403)
        ->assertJsonPath('code', 'guest_round_quota');
});

it('keeps counting when the same browser arrives under a new session', function () {
    guestQuotaConfig();

    $quota = app(App\Services\Games\GuestRoundQuota::class);
    $binding = str_repeat('d', 48);

    $first = guestQuotaBrowser($binding);
    expect($quota->enforce(null, $first))->not->toBeNull()
        ->and($quota->enforce(null, $first))->not->toBeNull();

    // A fresh session store is a new session id carrying the same durable binding.
    $renewed = guestQuotaBrowser($binding);

    expect($renewed->session()->getId())->not->toBe($first->session()->getId())
        ->and($quota->enforce(null, $renewed))->not->toBeNull()
        ->and(fn () => $quota->enforce(null, $renewed))
        ->toThrow(Illuminate\Http\Exceptions\HttpResponseException::class);
});

it('resets the allowance at the Tashkent day boundary', function () {
    guestQuotaConfig();

    $this->travelTo(now()->setTimezone('Asia/Tashkent')->setTime(23, 59, 30));

    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    guestQuotaStartArcadeRound($this)->assertStatus(403);

    $hash = guestQuotaBindingHash();
    // The day's own key, held across the boundary: the counter must expire on its own
    // rather than survive as a key nothing ever reads again.
    $yesterdayKey = 'guest-round-quota:test-exp:'.now()->format('Ymd').':'.$hash;

    expect(RateLimiter::attempts($yesterdayKey))->toBe(3);

    $this->travelTo(now()->addMinutes(2));

    guestQuotaStartArcadeRound($this)->assertOk();

    $this->travelTo(now()->addHours(25));

    expect(guestQuotaCounterFor($hash))->toBe(0)
        ->and(RateLimiter::attempts($yesterdayKey))->toBe(0);
});

it('does not spend a unit on a forged play token', function () {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $this->withHeaders(guestQuotaHeaders((string) session()->token()))
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Quota Player',
            'level' => 20,
            'play_token' => str_repeat('f', 40),
        ])
        ->assertStatus(403)
        ->assertJsonPath('error', 'Invalid play token');

    expect(guestQuotaCounterFor(guestQuotaBindingHash()))->toBe(0);
});

it('never gates a crawler', function () {
    guestQuotaConfig();

    $page = $this->withHeader('User-Agent', 'Googlebot/2.1')->get('/uz/games/flags')->assertOk();
    $playToken = (string) $page->viewData('playToken');

    foreach (range(1, 6) as $attempt) {
        $this->withHeaders(array_merge(guestQuotaHeaders((string) session()->token()), [
            'User-Agent' => 'Googlebot/2.1',
        ]))->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Quota Player',
            'level' => 20,
            'play_token' => $playToken,
        ])->assertOk();
    }

    expect(guestQuotaCounterFor(guestQuotaBindingHash()))->toBe(0);
});

it('gives two browsers behind one address their own allowance', function () {
    guestQuotaConfig();

    $quota = app(App\Services\Games\GuestRoundQuota::class);
    $first = guestQuotaBrowser(str_repeat('a', 48));
    $second = guestQuotaBrowser(str_repeat('b', 48));

    foreach ([1, 2, 3] as $attempt) {
        expect($quota->enforce(null, $first))->not->toBeNull();
    }

    expect(fn () => $quota->enforce(null, $first))
        ->toThrow(Illuminate\Http\Exceptions\HttpResponseException::class);

    expect($second->ip())->toBe($first->ip())
        ->and($quota->enforce(null, $second))->not->toBeNull()
        ->and($quota->enforce(null, $second))->not->toBeNull();
});

it('allows an unbound guest and counts the hole', function () {
    guestQuotaConfig();

    $experiment = app(GuestPlayExperiment::class);
    $recorded = [];

    foreach (range(1, 5) as $attempt) {
        $gate = app(App\Services\Games\GuestRoundQuota::class)
            ->enforce(null, Illuminate\Http\Request::create('/uz/games/flags', 'GET'));

        $recorded[] = $gate;
    }

    expect($recorded)->each->toBeNull()
        ->and($experiment->variantFor(''))->toBe('control');
});

it('refuses an unbound guest when the owner lever is set to refuse', function () {
    guestQuotaConfig(['edugames.guest_round_quota.unbound_behaviour' => 'refuse']);

    $request = Illuminate\Http\Request::create('/uz/games/flags', 'POST');

    $request->setLaravelSession(session()->driver());
    session(['free_games.session_binding' => '']);

    try {
        app(App\Services\Games\GuestRoundQuota::class)->enforce(null, $request);

        $this->fail('An unbound guest was not refused under the refuse lever.');
    } catch (Illuminate\Http\Exceptions\HttpResponseException $exception) {
        expect($exception->getResponse()->getStatusCode())->toBe(403)
            ->and(json_decode((string) $exception->getResponse()->getContent(), true)['code'] ?? null)
            ->toBe('guest_round_quota');
    }
});

it('keeps every browser in its arm across both rails and across an app key rotation', function () {
    guestQuotaConfig(['edugames.guest_round_quota.experiment.shares' => ['soft' => 500, 'hard' => 500]]);

    $experiment = app(GuestPlayExperiment::class);
    $hashes = array_map(static fn (int $index): string => sha1('binding-'.$index), range(1, 2000));
    $before = array_map(static fn (string $hash): string => $experiment->variantFor($hash), $hashes);

    expect(array_unique($before))->toHaveCount(3);

    config([
        'app.previous_keys' => [config('app.key')],
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
    ]);

    expect(array_map(static fn (string $hash): string => $experiment->variantFor($hash), $hashes))->toBe($before);
});

it('splits the population into the configured shares', function () {
    guestQuotaConfig(['edugames.guest_round_quota.experiment.shares' => ['soft' => 500, 'hard' => 500]]);

    $experiment = app(GuestPlayExperiment::class);
    $counts = ['control' => 0, 'soft' => 0, 'hard' => 0];

    foreach (range(1, 10000) as $index) {
        $counts[$experiment->variantFor(sha1('binding-'.$index))]++;
    }

    expect($counts['soft'] + $counts['hard'] + $counts['control'])->toBe(10000)
        ->and($counts['soft'])->toBeGreaterThan(450)->toBeLessThan(550)
        ->and($counts['hard'])->toBeGreaterThan(450)->toBeLessThan(550);
});

it('behaves as disabled on every misconfiguration', function (array $overrides) {
    Log::spy();
    guestQuotaConfig($overrides);

    foreach (range(1, 6) as $attempt) {
        expect(guestQuotaStartArcadeRound($this)->assertOk()->json('guest_gate'))->toBeNull();
    }

    Log::shouldHaveReceived('warning')->with('guest_quota.misconfigured', Mockery::type('array'))->atLeast()->once();
})->with([
    'empty salt' => [['edugames.guest_round_quota.experiment.salt' => '']],
    'gate without counting' => [['edugames.guest_round_quota.counting_enabled' => false]],
    'shares above one hundred percent' => [['edugames.guest_round_quota.experiment.shares' => ['soft' => 6000, 'hard' => 6000]]],
    'unknown arm name' => [['edugames.guest_round_quota.experiment.shares' => ['sneaky' => 500]]],
    'control is not configurable' => [['edugames.guest_round_quota.experiment.shares' => ['control' => 500]]],
]);

it('keys the allowance by the day and the binding, and nothing else', function () {
    guestQuotaConfig();

    $quota = app(App\Services\Games\GuestRoundQuota::class);
    $binding = str_repeat('e', 48);

    $quota->enforce(null, guestQuotaBrowser($binding));

    $hash = sha1($binding);

    expect(guestQuotaCounterFor($hash))->toBe(1)
        ->and(RateLimiter::attempts('guest-round-quota:test-exp:'.now()->addDay()->format('Ymd').':'.$hash))->toBe(0);
});

it('counts nothing while counting is switched off', function () {
    guestQuotaConfig([
        'edugames.guest_round_quota.counting_enabled' => false,
        'edugames.guest_round_quota.gate_enabled' => false,
    ]);

    foreach (range(1, 6) as $attempt) {
        expect(guestQuotaStartArcadeRound($this)->assertOk()->json('guest_gate'))->toBeNull();
    }

    expect(guestQuotaCounterFor(guestQuotaBindingHash()))->toBe(0);
});

it('allows the round when the quota store is unreachable', function () {
    guestQuotaConfig();
    Log::spy();

    RateLimiter::shouldReceive('attempts')->andThrow(new RuntimeException('redis down'));

    $quota = app(App\Services\Games\GuestRoundQuota::class);
    $browser = guestQuotaBrowser(str_repeat('c', 48));

    foreach (range(1, 6) as $attempt) {
        expect($quota->enforce(null, $browser))->toBeNull();
    }

    Log::shouldHaveReceived('warning')->with('guest_quota.store_unavailable', Mockery::type('array'))->once();
});

it('spends no unit and shows no gate when the request comes from an excluded network', function () {
    guestQuotaConfig();
    config(['edugames.analytics.guest_excluded_asns' => [64496]]);

    $exclusions = Mockery::mock(App\Support\GuestNetworkExclusions::class);
    $exclusions->shouldReceive('excludes')->andReturnTrue();
    app()->instance(App\Support\GuestNetworkExclusions::class, $exclusions);

    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    $hash = guestQuotaBindingHash();

    expect(guestQuotaStartArcadeRound($this)->assertOk()->json('guest_gate'))->toBeNull()
        ->and(guestQuotaCounterFor($hash))->toBe(3);
});

it('records a gate click from the continue route while counting is on', function () {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $variant = app(GuestPlayExperiment::class)->variantFor(guestQuotaBindingHash());

    Illuminate\Support\Facades\Redis::spy();

    $this->withHeader('Sec-Fetch-Site', 'same-origin')->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags')->assertRedirect();

    Illuminate\Support\Facades\Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), 'test-exp|'.$variant.'|gate_clicks_register', 1)
        ->once();
});

it('writes no experiment counter from the continue route while counting is switched off', function () {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $variant = app(GuestPlayExperiment::class)->variantFor(guestQuotaBindingHash());

    config(['edugames.guest_round_quota.counting_enabled' => false]);

    Illuminate\Support\Facades\Redis::spy();

    $this->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags')->assertRedirect();

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived(
        'hIncrBy',
        ['guest-exp:'.now()->format('Ymd'), 'test-exp|'.$variant.'|gate_clicks_register', 1]
    );
});

it('still refuses a capped hard-arm guest when the ASN lookup cannot answer', function () {
    guestQuotaConfig();
    config(['edugames.analytics.guest_excluded_asns' => [64496]]);

    // An absent ASN database answers null, which leaves the visitor unexcluded rather
    // than exempt: the refusal still runs (brief §4.4.5, not AC-7's older wording).
    $locations = Mockery::mock(App\Services\Auth\IpLocationService::class)->shouldIgnoreMissing();
    $locations->shouldReceive('asn')->atLeast()->once()->andReturnNull();
    app()->instance(App\Services\Auth\IpLocationService::class, $locations);

    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    guestQuotaStartArcadeRound($this)
        ->assertStatus(403)
        ->assertJsonPath('code', 'guest_round_quota');
});

it('reads one owner for the excluded-network predicate', function () {
    guestQuotaConfig([
        // The exclusion predicate is owned by the guest analytics path until the
        // quota reaches its cap. Keep that path enabled so this test proves the
        // shared owner rather than only the quota branch.
        'edugames.analytics.visitor_cookie_enabled' => true,
    ]);
    fakeAnalyticsRedis();
    config(['edugames.analytics.guest_excluded_asns' => [64496]]);

    // The quota reads the predicate only at the cap, so on a first round the guest
    // analytics path is the only caller that can reach it.
    $exclusions = Mockery::mock(App\Support\GuestNetworkExclusions::class);
    $exclusions->shouldReceive('excludes')->atLeast()->once()->andReturnFalse();
    app()->instance(App\Support\GuestNetworkExclusions::class, $exclusions);

    guestQuotaStartArcadeRound($this)->assertOk();
});

it('counts the round starts it exempts from a bot or empty agent', function () {
    guestQuotaConfig();

    $binding = str_repeat('e', 48);
    $request = guestQuotaBrowser($binding);
    $request->headers->remove('User-Agent');
    $request->server->remove('HTTP_USER_AGENT');

    $key = 'guest-exp:'.now()->format('Ymd');

    Illuminate\Support\Facades\Redis::spy();

    expect(app(App\Services\Games\GuestRoundQuota::class)->enforce(null, $request))->toBeNull();

    Illuminate\Support\Facades\Redis::shouldHaveReceived('hIncrBy')
        ->with($key, 'test-exp|control|exempt_starts', 1)
        ->once();

    expect(guestQuotaCounterFor(sha1($binding)))->toBe(0);
});

it('answers the refusal sentence in the reader locale', function () {
    guestQuotaConfig();

    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    $expected = [
        'en' => "Today's free games are used up (3). Create a free account to keep playing.",
        'ru' => 'Бесплатные игры на сегодня закончились (3). Создайте бесплатный аккаунт, чтобы продолжить.',
    ];

    foreach ($expected as $locale => $sentence) {
        $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/'.$locale.'/games/flags')->assertOk();

        $refused = $this->withHeaders(guestQuotaHeaders((string) session()->token()))
            ->postJson('/'.$locale.'/api/free-games/flags/rounds', [
                'username' => 'Quota Player',
                'level' => 20,
                'play_token' => (string) $page->viewData('playToken'),
            ])
            ->assertStatus(403);

        expect($refused->json('message'))->toBe($sentence);
    }
});

it('puts the gate state on the play page before a round is started', function () {
    guestQuotaConfig();

    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    $hash = guestQuotaBindingHash();

    $arcade = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();
    $gate = (array) $arcade->viewData('guestGate');

    expect($gate['variant'] ?? null)->toBe('hard')
        ->and($gate['remaining'] ?? null)->toBe(0)
        ->and($gate['used'] ?? null)->toBe(3)
        ->and($gate['register_url'] ?? '')->toContain('/uz/games/continue/register')
        // The pre-flight read never spends a unit.
        ->and(guestQuotaCounterFor($hash))->toBe(3);

    $set = Tests\Support\GameSetFactory::create(
        App\Models\User::factory()->create(),
        App\Services\Games\GameContentService::GAME_JEOPARDY,
        ['visibility' => App\Services\Games\GameContentService::VISIBILITY_PUBLIC],
    );

    Illuminate\Support\Facades\Auth::logout();

    $counted = $this->withHeader('User-Agent', 'Mozilla/5.0 Quota Test')
        ->get('/uz/games/jeopardy/'.$set->uuid)
        ->assertOk();

    expect(((array) $counted->viewData('playRecord'))['guest_gate']['remaining'] ?? null)->toBe(0);
});

it('puts no gate state on the play page for the control arm', function () {
    guestQuotaConfig(['edugames.guest_round_quota.experiment.shares' => ['soft' => 0, 'hard' => 0]]);

    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    $arcade = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    expect($arcade->viewData('guestGate'))->toBeNull();
});

it('does not spend a unit on an arcade start that answers 422', function () {
    guestQuotaConfig();

    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();
    $playToken = (string) $page->viewData('playToken');
    $hash = guestQuotaBindingHash();

    $this->withHeaders(guestQuotaHeaders((string) session()->token()))
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => '',
            'level' => 20,
            'play_token' => $playToken,
        ])
        ->assertStatus(422);

    expect(guestQuotaCounterFor($hash))->toBe(0);

    guestQuotaStartArcadeRound($this)->assertOk();

    expect(guestQuotaCounterFor($hash))->toBe(1);
});

it('spends no unit when the page-counted rail cannot record the play', function () {
    guestQuotaConfig();

    $set = Tests\Support\GameSetFactory::create(
        App\Models\User::factory()->create(),
        App\Services\Games\GameContentService::GAME_JEOPARDY,
        ['visibility' => App\Services\Games\GameContentService::VISIBILITY_PUBLIC],
    );

    Illuminate\Support\Facades\Auth::logout();

    $boot = guestQuotaPlayBoot($this, $set->uuid, 'jeopardy');
    $hash = guestQuotaBindingHash();

    $this->partialMock(App\Services\Analytics\DailyAnalyticsService::class, function ($mock): void {
        $mock->shouldReceive('tryRecordGamePlay')->andReturnFalse();
    });

    $this->withHeaders(guestQuotaTrustedHeaders())
        ->postJson($boot['url'], ['game' => $boot['game'], 'play_token' => $boot['token']])
        ->assertStatus(503);

    expect(guestQuotaCounterFor($hash))->toBe(0);
});

it('refuses the page-counted rail with its own envelope, without spending the token', function () {
    guestQuotaConfig();

    $set = Tests\Support\GameSetFactory::create(
        App\Models\User::factory()->create(),
        App\Services\Games\GameContentService::GAME_JEOPARDY,
        ['visibility' => App\Services\Games\GameContentService::VISIBILITY_PUBLIC],
    );

    Illuminate\Support\Facades\Auth::logout();

    $hash = null;

    foreach ([1, 2, 3] as $attempt) {
        $boot = guestQuotaPlayBoot($this, $set->uuid, 'jeopardy');

        $this->withHeaders(guestQuotaTrustedHeaders())
            ->postJson($boot['url'], ['game' => $boot['game'], 'play_token' => $boot['token']])
            ->assertOk()
            ->assertJsonPath('data.counted', true);

        $hash ??= guestQuotaBindingHash();
    }

    $boot = guestQuotaPlayBoot($this, $set->uuid, 'jeopardy');

    $refused = $this->withHeaders(guestQuotaTrustedHeaders())
        ->postJson($boot['url'], ['game' => $boot['game'], 'play_token' => $boot['token']])
        ->assertStatus(403);

    expect($refused->json('success'))->toBeFalse()
        ->and($refused->json('code'))->toBe('guest_round_quota')
        ->and($refused->json('message'))->toBe(__('games.errors.guest_round_quota', ['limit' => 3]))
        ->and($refused->json('data.guest_gate.variant'))->toBe('hard')
        ->and($refused->json('data.guest_gate.remaining'))->toBe(0)
        ->and(guestQuotaCounterFor((string) $hash))->toBe(3);

    config(['edugames.guest_round_quota.limit' => 4]);

    $this->withHeaders(guestQuotaTrustedHeaders())
        ->postJson($boot['url'], ['game' => $boot['game'], 'play_token' => $boot['token']])
        ->assertOk()
        ->assertJsonPath('data.counted', true);
});

it('spends no unit when the round state lock times out', function () {
    guestQuotaConfig();

    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/tug-of-war/chemistry')->assertOk();
    $playToken = (string) data_get($page->viewData('gameConfig'), 'playToken');
    $hash = guestQuotaBindingHash();

    // The lock is the last step that can still refuse the round, and the client reads its
    // 429 as a cooldown and posts again until the round TTL: a unit spent here is a unit
    // the guest never played, three times over. Held for real rather than mocked, because
    // the session store shares the cache the facade would be mocked out of.
    $scope = sha1((string) session()->getId());
    $lockKey = 'games:session-state:'.$scope.':'.sprintf('tug-of-war:%s:round', sha1('demo:chemistry')).':lock';
    $held = Illuminate\Support\Facades\Cache::lock($lockKey, 30);

    expect($held->get())->toBeTrue();

    try {
        $this->withHeaders(guestQuotaHeaders((string) session()->token()))
            ->postJson('/uz/games/tug-of-war/chemistry/rounds', ['play_token' => $playToken])
            ->assertStatus(429);
    } finally {
        $held->release();
    }

    expect(guestQuotaCounterFor($hash))->toBe(0);
});

function guestQuotaExposedSketchKey(string $variant): string
{
    return app(GuestPlayExperiment::class)->sketchKey(now()->toImmutable()->startOfDay(), $variant, GuestPlayExperiment::SKETCH_EXPOSED);
}

it('adds a control guest to the exposed sketch at the start that consumes the allowance while the gate is off', function () {
    guestQuotaConfig([
        'edugames.guest_round_quota.gate_enabled' => false,
        'edugames.guest_round_quota.experiment.shares' => ['soft' => 0, 'hard' => 0],
    ]);

    Illuminate\Support\Facades\Redis::spy();

    $quota = app(App\Services\Games\GuestRoundQuota::class);
    $browser = guestQuotaBrowser(str_repeat('e', 48));
    $key = guestQuotaExposedSketchKey(GuestPlayExperiment::CONTROL);

    foreach (range(1, 2) as $attempt) {
        expect($quota->enforce(null, $browser))->toBeNull();
    }

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived('pfAdd', [$key, ['g:'.sha1(str_repeat('e', 48))]]);

    expect($quota->enforce(null, $browser))->toBeNull();

    Illuminate\Support\Facades\Redis::shouldHaveReceived('pfAdd')
        ->with($key, ['g:'.sha1(str_repeat('e', 48))])
        ->once();

    expect($quota->enforce(null, $browser))->toBeNull();

    Illuminate\Support\Facades\Redis::shouldHaveReceived('pfAdd')
        ->with($key, ['g:'.sha1(str_repeat('e', 48))])
        ->twice();
});

it('reads the crossing from the counter the start moved, not from the attempts it read', function () {
    guestQuotaConfig([
        'edugames.guest_round_quota.gate_enabled' => false,
        'edugames.guest_round_quota.experiment.shares' => ['soft' => 0, 'hard' => 0],
    ]);

    $binding = str_repeat('cd', 24);
    $browser = guestQuotaBrowser($binding);

    RateLimiter::shouldReceive('attempts')->andReturn(1);
    RateLimiter::shouldReceive('increment')->andReturn(3);

    Illuminate\Support\Facades\Redis::spy();

    expect(app(App\Services\Games\GuestRoundQuota::class)->enforce(null, $browser))->toBeNull();

    Illuminate\Support\Facades\Redis::shouldHaveReceived('pfAdd')
        ->with(guestQuotaExposedSketchKey(GuestPlayExperiment::CONTROL), ['g:'.sha1($binding)])
        ->once();

    Illuminate\Support\Facades\Redis::shouldHaveReceived('hIncrBy', [
        'guest-exp:'.now()->format('Ymd'), 'test-exp|control|limit_reached', 1,
    ]);
});

it('adds a guest to the exposed sketch on a start that arrives past the allowance', function () {
    guestQuotaConfig([
        'edugames.guest_round_quota.gate_enabled' => false,
        'edugames.guest_round_quota.experiment.shares' => ['soft' => 0, 'hard' => 0],
    ]);

    $binding = str_repeat('ab', 24);
    $browser = guestQuotaBrowser($binding);
    $quota = app(App\Services\Games\GuestRoundQuota::class);

    expect($quota->enforce(null, $browser))->toBeNull();

    $counterKey = 'guest-round-quota:test-exp:'.now()->format('Ymd').':'.sha1($binding);
    Illuminate\Support\Facades\RateLimiter::increment($counterKey, 86400);
    Illuminate\Support\Facades\RateLimiter::increment($counterKey, 86400);

    expect(guestQuotaCounterFor(sha1($binding)))->toBe(3);

    Illuminate\Support\Facades\Redis::spy();

    expect($quota->enforce(null, $browser))->toBeNull();

    Illuminate\Support\Facades\Redis::shouldHaveReceived('pfAdd')
        ->with(guestQuotaExposedSketchKey(GuestPlayExperiment::CONTROL), ['g:'.sha1($binding)])
        ->once();
});

it('exposes a control guest at the consuming start with the gate on and still never refuses it', function () {
    guestQuotaConfig(['edugames.guest_round_quota.experiment.shares' => ['soft' => 0, 'hard' => 0]]);

    Illuminate\Support\Facades\Redis::spy();

    $quota = app(App\Services\Games\GuestRoundQuota::class);
    $browser = guestQuotaBrowser(str_repeat('f', 48));
    $key = guestQuotaExposedSketchKey(GuestPlayExperiment::CONTROL);

    foreach (range(1, 2) as $attempt) {
        expect($quota->enforce(null, $browser))->toBeNull();
    }

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived('pfAdd', [$key, ['g:'.sha1(str_repeat('f', 48))]]);

    expect($quota->enforce(null, $browser))->toBeNull();

    Illuminate\Support\Facades\Redis::shouldHaveReceived('pfAdd')
        ->with($key, ['g:'.sha1(str_repeat('f', 48))])
        ->once();

    foreach (range(1, 2) as $attempt) {
        expect($quota->enforce(null, $browser))->toBeNull();
    }

    Illuminate\Support\Facades\Redis::shouldHaveReceived('pfAdd')
        ->with($key, ['g:'.sha1(str_repeat('f', 48))])
        ->times(3);

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived('hIncrBy', [
        'guest-exp:'.now()->format('Ymd'), 'test-exp|control|modal_delivered', 1,
    ]);
});

it('exposes a hard-arm guest at the consuming start and adds nothing on the refused attempt', function () {
    guestQuotaConfig();

    Illuminate\Support\Facades\Redis::spy();

    $key = guestQuotaExposedSketchKey(GuestPlayExperiment::HARD);

    foreach ([1, 2] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived('pfAdd', [$key, Mockery::type('array')]);

    guestQuotaStartArcadeRound($this)->assertOk();

    Illuminate\Support\Facades\Redis::shouldHaveReceived('pfAdd')
        ->with($key, Mockery::type('array'))
        ->once();

    guestQuotaStartArcadeRound($this)
        ->assertStatus(403)
        ->assertJsonPath('code', 'guest_round_quota');

    Illuminate\Support\Facades\Redis::shouldHaveReceived('pfAdd')
        ->with($key, Mockery::type('array'))
        ->once();
});
