<?php

use App\Models\FreeGameRanking;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    keepBrowserSession($this);
});

function gnbpHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'X-Requested-With' => 'XMLHttpRequest',
    ];
}

function gnbpStartFreeRound(object $test, string $ip): TestResponse
{
    $page = $test->withHeaders(gnbpHeaders())->get('/uz/games/flags')->assertOk();

    return $test->withHeaders(gnbpHeaders())
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Geo Player',
            'level' => 20,
            'play_token' => (string) $page->viewData('playToken'),
        ])
        ->assertOk();
}

function gnbpProgress(object $test, string $ip, string $roundToken, int $score): TestResponse
{
    return $test->withHeaders(gnbpHeaders())
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/uz/api/free-games/flags/progress', ['round_token' => $roundToken, 'score' => $score]);
}

function gnbpFreeSubmit(object $test, string $ip, string $playToken, string $roundToken, int $score): TestResponse
{
    return $test->withHeaders(gnbpHeaders())
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/uz/api/free-games/flags/rankings', [
            'username' => 'Geo Player',
            'level' => 20,
            'score' => $score,
            'duration' => 12,
            'play_token' => $playToken,
            'round_token' => $roundToken,
            'result_token' => bin2hex(random_bytes(16)),
        ]);
}

function gnbpTugPlayToken(object $test): string
{
    fakeAnalyticsRedis();

    preg_match('/playToken:\s*"([a-f0-9]{40})"/', (string) $test->get('/uz/games/tug-of-war/biology')->assertOk()->getContent(), $matches);

    return (string) ($matches[1] ?? '');
}

function gnbpTugStart(object $test, string $ip, string $playToken): TestResponse
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/uz/games/tug-of-war/biology/rounds', ['play_token' => $playToken])
        ->assertOk();
}

function gnbpTugResult(object $test, string $ip, string $playToken, string $roundToken): TestResponse
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/uz/games/tug-of-war/biology/results', [
            'play_token' => $playToken,
            'round_token' => $roundToken,
            'winner' => 'left',
            'reason' => 'rope',
            'elapsed_ms' => 0,
        ]);
}

it('accepts free-game progress and submit after a carrier moves the player to another IPv4 /24', function (): void {
    $round = gnbpStartFreeRound($this, '45.115.190.10');
    $roundToken = (string) $round->json('round_token');

    gnbpProgress($this, '185.139.138.20', $roundToken, 2)->assertOk()->assertJsonPath('progress', 2);
    gnbpProgress($this, '2001:db8:99:77::5', $roundToken, 3)->assertOk()->assertJsonPath('progress', 3);

    gnbpFreeSubmit($this, '93.39.49.30', (string) $round->json('play_token'), $roundToken, 3)
        ->assertOk()
        ->assertJsonPath('updated', true);

    expect(FreeGameRanking::query()->where('game_slug', 'flags')->count())->toBe(1);
});

it('keeps the free-game round when a submit carries a stale round token', function (): void {
    $round = gnbpStartFreeRound($this, '203.0.113.10');
    $roundToken = (string) $round->json('round_token');

    gnbpProgress($this, '203.0.113.10', $roundToken, 2)->assertOk();

    gnbpFreeSubmit($this, '203.0.113.10', (string) $round->json('play_token'), str_repeat('f', 40), 2)
        ->assertForbidden()
        ->assertJsonPath('error', 'Invalid round token');

    gnbpFreeSubmit($this, '203.0.113.10', (string) $round->json('play_token'), $roundToken, 2)
        ->assertOk()
        ->assertJsonPath('updated', true);
});

it('still refuses free-game progress from another user agent or another session', function (): void {
    $roundToken = (string) gnbpStartFreeRound($this, '203.0.113.10')->json('round_token');

    $this->withHeaders(['User-Agent' => 'Other Browser', 'X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/uz/api/free-games/flags/progress', ['round_token' => $roundToken, 'score' => 1])
        ->assertForbidden();

    keepBrowserSession($this, str_repeat('x', 40));
    app('session.store')->flush();

    gnbpProgress($this, '203.0.113.10', $roundToken, 1)->assertForbidden();
});

it('accepts a tug-of-war result after a carrier moves the player to another IPv4 /24 and never counts its replay', function (): void {
    $round = gnbpTugStart($this, '45.115.190.10', gnbpTugPlayToken($this));
    $roundToken = (string) $round->json('round_token');

    $first = gnbpTugResult($this, '185.139.138.20', (string) $round->json('play_token'), $roundToken)
        ->assertOk()
        ->assertJsonPath('counted', true);

    $this->travel(3)->seconds();

    gnbpTugResult($this, '185.139.138.20', (string) $first->json('play_token'), $roundToken)
        ->assertOk()
        ->assertJsonPath('counted', false);
});

it('accepts the result an older tab submits for the round a newer start superseded', function (): void {
    $playToken = gnbpTugPlayToken($this);
    $stale = gnbpTugStart($this, '203.0.113.10', $playToken);
    $current = gnbpTugStart($this, '203.0.113.10', $playToken);

    gnbpTugResult($this, '203.0.113.10', (string) $stale->json('play_token'), (string) $stale->json('round_token'))
        ->assertOk()
        ->assertJsonPath('counted', true);

    $this->travel(3)->seconds();

    gnbpTugResult($this, '203.0.113.10', (string) $current->json('play_token'), (string) $current->json('round_token'))
        ->assertOk()
        ->assertJsonPath('counted', true);
});

it('still refuses a tug-of-war result from another user agent or another user', function (): void {
    $round = gnbpTugStart($this, '203.0.113.10', gnbpTugPlayToken($this));
    $roundToken = (string) $round->json('round_token');
    $playToken = (string) $round->json('play_token');

    $this->withHeaders(['User-Agent' => 'Other Browser']);
    gnbpTugResult($this, '203.0.113.10', $playToken, $roundToken)
        ->assertStatus(409)
        ->assertJsonPath('error', 'Invalid round token');

    $this->withHeaders(['User-Agent' => 'Symfony']);
    $this->actingAs(User::factory()->create());
    gnbpTugResult($this, '203.0.113.10', $playToken, $roundToken)
        ->assertStatus(409)
        ->assertJsonPath('error', 'Invalid round token');
});

it('still refuses a tug-of-war result once the round has outlived its lifetime', function (): void {
    config(['session.lifetime' => 600]);
    $round = gnbpTugStart($this, '203.0.113.10', gnbpTugPlayToken($this));

    $this->travel(7201)->seconds();

    gnbpTugResult($this, '203.0.113.10', (string) $round->json('play_token'), (string) $round->json('round_token'))
        ->assertStatus(409)
        ->assertJsonPath('error', 'Round not started');
});

it('still refuses a second tug-of-war result inside the submit cooldown', function (): void {
    $playToken = gnbpTugPlayToken($this);
    $first = gnbpTugStart($this, '203.0.113.10', $playToken);

    $counted = gnbpTugResult($this, '203.0.113.10', (string) $first->json('play_token'), (string) $first->json('round_token'))
        ->assertOk()
        ->assertJsonPath('counted', true);

    $second = gnbpTugStart($this, '203.0.113.10', (string) $counted->json('play_token'));

    gnbpTugResult($this, '203.0.113.10', (string) $second->json('play_token'), (string) $second->json('round_token'))
        ->assertStatus(429)
        ->assertJsonPath('error', 'Too many requests');
});

it('still refuses free-game progress from another signed-in user in the same session', function (): void {
    $this->actingAs(User::factory()->create());
    $roundToken = (string) gnbpStartFreeRound($this, '203.0.113.10')->json('round_token');

    $this->actingAs(User::factory()->create());

    gnbpProgress($this, '203.0.113.10', $roundToken, 1)
        ->assertForbidden()
        ->assertJsonPath('error', 'Round user mismatch');
});

it('still refuses free-game progress once the round has outlived its lifetime', function (): void {
    config(['session.lifetime' => 600]);
    $roundToken = (string) gnbpStartFreeRound($this, '203.0.113.10')->json('round_token');

    $this->travel(7201)->seconds();

    $response = gnbpProgress($this, '203.0.113.10', $roundToken, 1)->assertJsonPath('ok', false);

    expect($response->status())->toBeIn([403, 409]);
});
