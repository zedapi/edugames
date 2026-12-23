<?php

use App\Models\FreeGameRanking;
use App\Models\Profile;
use App\Models\User;
use App\Services\Games\FreeGameLeaderboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    rescue(fn () => Redis::del('free-games:memory:leaders', 'free-games:colors:leaders'), null, false);
});

it('stores a personal best even when the score is outside the top ten', function () {
    $service = app(FreeGameLeaderboardService::class);
    $session = app('session.store');

    foreach (range(0, 9) as $index) {
        FreeGameRanking::query()->create([
            'game_slug' => 'colors',
            'identity_key' => 'g:seed-'.$index,
            'username' => 'Seed '.$index,
            'level' => 30 - $index,
            'score' => 300 - ($index * 10),
            'duration_seconds' => 20 + $index,
        ]);
    }

    $playToken = $service->playToken('colors', $session);
    $round = $service->startRound('colors', null, [
        'username' => 'Guest Player',
        'play_token' => $playToken,
    ], '127.0.0.1', 'Pest Test Browser', $session);

    $service->recordProgress('colors', null, [
        'round_token' => data_get($round, 'round_token'),
        'score' => 10,
    ], '127.0.0.1', $session, 'Pest Test Browser');

    $response = $service->submit('colors', null, [
        'score' => 10,
        'level' => 2,
        'duration' => 8,
        'username' => 'Guest Player',
        'play_token' => data_get($round, 'play_token'),
        'round_token' => data_get($round, 'round_token'),
        'result_token' => bin2hex(random_bytes(16)),
    ], '127.0.0.1', $session, 'Pest Test Browser');

    // A guest row belongs to the browser that created it, not to the name typed
    // into it: keying on the name alone let any visitor overwrite a stranger's
    // score, and let anyone read it back by guessing a common first name.
    $sessionBoundKey = 'g:'.sha1('guest player|'.sha1((string) $session->get('free_games.session_binding')));

    expect(FreeGameRanking::query()->where('game_slug', 'colors')->count())->toBe(11)
        ->and(FreeGameRanking::query()->where('identity_key', $sessionBoundKey)->exists())->toBeTrue()
        ->and(FreeGameRanking::query()->where('identity_key', 'g:'.sha1('guest player'))->exists())->toBeFalse()
        ->and(data_get($response, 'updated'))->toBeTrue()
        ->and(data_get($response, 'personal_best.score'))->toBe(10);
});

it('keeps one board slot for a returning guest whose session has since expired', function () {
    $service = app(FreeGameLeaderboardService::class);
    $session = app('session.store');

    $play = function (int $score) use ($service, $session): array {
        $round = $service->startRound('colors', null, [
            'username' => 'Ali',
            'play_token' => $service->playToken('colors', $session),
        ], '127.0.0.1', 'Pest Test Browser', $session);

        $service->recordProgress('colors', null, [
            'round_token' => data_get($round, 'round_token'),
            'score' => $score,
        ], '127.0.0.1', $session, 'Pest Test Browser');

        return $service->submit('colors', null, [
            'score' => $score,
            'level' => 2,
            'duration' => 8,
            'username' => 'Ali',
            'play_token' => data_get($round, 'play_token'),
            'round_token' => data_get($round, 'round_token'),
            'result_token' => bin2hex(random_bytes(16)),
        ], '127.0.0.1', $session, 'Pest Test Browser');
    };

    $play(10);

    $binding = collect(Illuminate\Support\Facades\Cookie::getQueuedCookies())
        ->firstWhere(fn ($cookie): bool => $cookie->getName() === 'free_games_guest');

    expect($binding)->not->toBeNull();

    $original = (string) FreeGameRanking::query()->where('game_slug', 'colors')->value('identity_key');

    // `session.lifetime` is two hours, so a session-only binding handed the same
    // visitor a new identity on the next visit: a second row, a second board slot
    // under the same name, and yesterday's personal best lost.
    $session->invalidate();
    request()->cookies->set('free_games_guest', $binding->getValue());

    $play(20);

    expect(FreeGameRanking::query()->where('game_slug', 'colors')->count())->toBe(1)
        ->and((string) FreeGameRanking::query()->where('game_slug', 'colors')->value('identity_key'))->toBe($original)
        ->and((int) FreeGameRanking::query()->where('game_slug', 'colors')->value('score'))->toBe(20);
});

it('returns the database personal best for the signed-in player and never for a guessed guest name', function () {
    $user = User::factory()->create(['name' => 'Ali']);

    FreeGameRanking::query()->create([
        'game_slug' => 'memory',
        'user_id' => $user->getKey(),
        'identity_key' => 'u:'.$user->getKey(),
        'username' => 'Ali',
        'level' => 4,
        'score' => 45,
        'duration_seconds' => 22,
    ]);

    FreeGameRanking::query()->create([
        'game_slug' => 'memory',
        'identity_key' => 'g:'.sha1('guest name'),
        'username' => 'Guest Name',
        'level' => 3,
        'score' => 35,
        'duration_seconds' => 28,
    ]);

    $this->actingAs($user)
        ->getJson('/uz/api/free-games/memory/rankings')
        ->assertOk()
        ->assertJsonPath('personal_best.score', 45)
        ->assertJsonPath('personal_best.username', 'Ali');

    auth()->logout();

    // The query string is no longer an identity. Answering for an arbitrary name
    // turned this endpoint into a score oracle over first names, so a visitor who
    // did not create the row gets nothing back for it.
    $this->getJson('/uz/api/free-games/memory/rankings?username=Guest%20Name')
        ->assertOk()
        ->assertJsonPath('personal_best', null)
        ->assertJsonPath('rankings.1.username', 'Guest Name');
});

it('publishes an authenticated player under their account handle, not the submitted one', function () {
    $user = User::factory()->create(['name' => 'Ali Valiyev', 'username' => 'ali_v']);
    $service = app(FreeGameLeaderboardService::class);
    $session = app('session.store');

    $playToken = $service->playToken('colors', $session);
    $round = $service->startRound('colors', $user, [
        'username' => 'Captain Ali',
        'play_token' => $playToken,
    ], '127.0.0.1', 'Pest Test Browser', $session);

    $service->recordProgress('colors', $user, [
        'round_token' => data_get($round, 'round_token'),
        'score' => 10,
    ], '127.0.0.1', $session, 'Pest Test Browser');

    $response = $service->submit('colors', $user, [
        'score' => 10,
        'level' => 1,
        'duration' => 2,
        'username' => 'Captain Ali',
        'play_token' => data_get($round, 'play_token'),
        'round_token' => data_get($round, 'round_token'),
        'result_token' => bin2hex(random_bytes(16)),
    ], '127.0.0.1', $session, 'Pest Test Browser');

    $ranking = FreeGameRanking::query()->where('game_slug', 'colors')->firstOrFail();

    // Preferring the submitted value let any player publish another registered user's
    // exact display name, so the published value is server-owned. It is the public
    // handle, never the account's `name`: the board is guest-visible and the name is
    // often a real full name the privacy text does not disclose as published (O-71).
    expect($ranking->user_id)->toBe($user->getKey())
        ->and($ranking->identity_key)->toBe('u:'.$user->getKey())
        ->and($ranking->username)->toBe('ali_v')
        ->and($ranking->username)->not->toBe('Ali Valiyev')
        ->and(data_get($response, 'personal_best.username'))->toBe('ali_v');
});

it('publishes a player without a handle under a neutral id, never under the account name', function () {
    $user = User::factory()->create(['name' => 'Real Full Name', 'username' => null]);
    Profile::create(['user_id' => $user->getKey(), 'display_name' => 'Registered Display']);
    $service = app(FreeGameLeaderboardService::class);
    $session = app('session.store');

    $playToken = $service->playToken('colors', $session);
    $round = $service->startRound('colors', $user, [
        'username' => 'Captain Ali',
        'play_token' => $playToken,
    ], '127.0.0.1', 'Pest Test Browser', $session);

    $service->recordProgress('colors', $user, [
        'round_token' => data_get($round, 'round_token'),
        'score' => 10,
    ], '127.0.0.1', $session, 'Pest Test Browser');

    $response = $service->submit('colors', $user, [
        'score' => 10,
        'level' => 1,
        'duration' => 2,
        'username' => 'Captain Ali',
        'play_token' => data_get($round, 'play_token'),
        'round_token' => data_get($round, 'round_token'),
        'result_token' => bin2hex(random_bytes(16)),
    ], '127.0.0.1', $session, 'Pest Test Browser');

    $ranking = FreeGameRanking::query()->where('game_slug', 'colors')->firstOrFail();

    // `users.username` is nullable and imported rows carry no handle: the absent
    // value falls to a neutral public id, never to the account's real name (O-71).
    // The profile row is what makes the seam observable — registration seeds
    // `display_name` from `name`, so a `display_name` fallback republishes it.
    expect($ranking->username)->toBe('user-'.\App\Support\UserPublicId::fromInternalId($user->getKey()))
        ->and($ranking->username)->not->toContain('Real Full Name')
        ->and($ranking->username)->not->toBe('Registered Display')
        ->and(data_get($response, 'personal_best.username'))->toBe($ranking->username);
});
