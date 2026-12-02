<?php

use App\Models\FreeGameRanking;
use App\Services\Games\FreeGameLeaderboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // The accelerator lives in a Redis database every test writes to, so drop this game's
    // board and let it rebuild from the seeded rows.
    rescue(fn () => Redis::del('free-games:colors:leaders'), null, false);
});

function redisIsReachable(): bool
{
    return rescue(fn (): bool => (bool) Redis::ping(), false, false);
}

function seedRanking(string $identityKey, string $username, int $score): FreeGameRanking
{
    return FreeGameRanking::query()->create([
        'game_slug' => 'colors',
        'identity_key' => $identityKey,
        'username' => $username,
        'level' => 5,
        'score' => $score,
        'duration_seconds' => 30,
    ]);
}

it('stops serving a leaderboard entry once it is forgotten', function (): void {
    if (! redisIsReachable()) {
        $this->markTestSkipped('Redis is not reachable; the accelerator path cannot be exercised.');
    }

    $service = app(FreeGameLeaderboardService::class);

    seedRanking('g:abusive', 'Abusive', 900);
    seedRanking('g:honest', 'Honest', 100);

    expect(collect($service->leaderboard('colors'))->pluck('username')->all())
        ->toContain('Abusive');

    FreeGameRanking::query()->where('identity_key', 'g:abusive')->delete();
    $service->forgetLeaderboardEntry('colors', 'g:abusive');

    expect(collect($service->leaderboard('colors'))->pluck('username')->all())
        ->not->toContain('Abusive')
        ->and(collect($service->leaderboard('colors'))->pluck('username')->all())
        ->toContain('Honest');
});

it('gives the cached board and its entries a bounded lifetime', function (): void {
    if (! redisIsReachable()) {
        $this->markTestSkipped('Redis is not reachable; the accelerator path cannot be exercised.');
    }

    config()->set('games.free_game_rankings.cache_ttl_days', 7);

    seedRanking('g:ttl', 'Ttl', 400);

    app(FreeGameLeaderboardService::class)->leaderboard('colors');

    expect(Redis::ttl('free-games:colors:leaders'))->toBeGreaterThan(0)
        ->and(Redis::ttl('free-games:colors:entry:g:ttl'))->toBeGreaterThan(0)
        ->and(Redis::ttl('free-games:colors:entry:g:ttl'))->toBeLessThanOrEqual(7 * 86400);
});

it('rebuilds the whole board rather than serving a short one when an entry has expired', function (): void {
    if (! redisIsReachable()) {
        $this->markTestSkipped('Redis is not reachable; the accelerator path cannot be exercised.');
    }

    $service = app(FreeGameLeaderboardService::class);

    seedRanking('g:first', 'First', 900);
    seedRanking('g:second', 'Second', 500);

    expect($service->leaderboard('colors'))->toHaveCount(2);

    Redis::del('free-games:colors:entry:g:second');

    expect(collect($service->leaderboard('colors'))->pluck('username')->all())
        ->toContain('First')
        ->and(collect($service->leaderboard('colors'))->pluck('username')->all())
        ->toContain('Second');
});

it('drops a pruned guest row out of the served leaderboard', function (): void {
    if (! redisIsReachable()) {
        $this->markTestSkipped('Redis is not reachable; the accelerator path cannot be exercised.');
    }

    config()->set('games.free_game_rankings.guest_retention_days', 365);

    $service = app(FreeGameLeaderboardService::class);

    $stale = seedRanking('g:ancient', 'Ancient', 900);
    seedRanking('g:current', 'Current', 100);
    FreeGameRanking::query()->whereKey($stale->getKey())->update([
        'updated_at' => now()->subDays(400)->toDateTimeString(),
    ]);

    expect(collect($service->leaderboard('colors'))->pluck('username')->all())->toContain('Ancient');

    $this->artisan('free-games:prune-rankings --apply')->assertSuccessful();

    expect(collect($service->leaderboard('colors'))->pluck('username')->all())
        ->not->toContain('Ancient');
});
