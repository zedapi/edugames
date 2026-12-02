<?php

use App\Models\DailyGameStat;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameContentService;
use App\Services\Games\GamePlayStatsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

/*
 * Demo plays land in Redis first and only reach daily_game_stats on the next
 * flush, so the hub card has to read both sources or a freshly played demo
 * keeps reading "0 marta o'ynalgan" until the next day.
 */

beforeEach(function (): void {
    Cache::flush();
});

function demoStat(string $slug, string $date, int $plays): void
{
    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_DEMO,
        'game_key' => GameContentService::GAME_TUG_OF_WAR,
        'subject_key' => $slug,
        'stat_date' => $date,
        'plays_count' => $plays,
    ]);
}

function pendingDemoField(string $slug): string
{
    return implode('|', [
        DailyAnalyticsService::CONTEXT_DEMO,
        GameContentService::GAME_TUG_OF_WAR,
        $slug,
        0,
    ]);
}

it('adds today\'s not-yet-flushed demo plays to the persisted total', function (): void {
    $today = CarbonImmutable::today();

    demoStat('math', $today->subDays(2)->toDateString(), 7);
    demoStat('math', $today->subDay()->toDateString(), 5);

    Redis::shouldReceive('hMget')
        ->once()
        ->with('analytics:daily-game:'.$today->format('Ymd'), [pendingDemoField('math')])
        ->andReturn(['3']);

    $counts = app(GamePlayStatsService::class)
        ->demoPlayCounts(['math'], GameContentService::GAME_TUG_OF_WAR);

    expect($counts['math'])->toBe(15);
});

it('reconciles an already flushed day with max, never a double count', function (): void {
    $today = CarbonImmutable::today();

    demoStat('math', $today->subDay()->toDateString(), 4);
    demoStat('math', $today->toDateString(), 6);

    // The flush writes today's row as the running daily total, so the same six
    // plays are still sitting in the hash.
    Redis::shouldReceive('hMget')
        ->once()
        ->andReturn(['6']);

    $counts = app(GamePlayStatsService::class)
        ->demoPlayCounts(['math'], GameContentService::GAME_TUG_OF_WAR);

    expect($counts['math'])->toBe(10);
});

it('reports zero for a demo nobody has played', function (): void {
    // Today's hash and yesterday's, since no persisted row says yesterday was folded.
    Redis::shouldReceive('hMget')->twice()->andReturn([null]);

    $counts = app(GamePlayStatsService::class)
        ->demoPlayCounts(['ingliz'], GameContentService::GAME_TUG_OF_WAR);

    expect($counts)->toBe(['ingliz' => 0]);
});

it('keeps counting when redis is unreachable', function (): void {
    $today = CarbonImmutable::today();

    demoStat('math', $today->subDay()->toDateString(), 9);

    Redis::shouldReceive('hMget')->once()->andThrow(new RuntimeException('down'));

    $counts = app(GamePlayStatsService::class)
        ->demoPlayCounts(['math'], GameContentService::GAME_TUG_OF_WAR);

    expect($counts['math'])->toBe(9);
});

it('reflects a folded day in the demo counter in the first request after the flush', function (): void {
    $today = CarbonImmutable::today();
    $yesterday = $today->subDay();
    $field = pendingDemoField('math');

    Redis::shouldReceive('hMget')
        ->with('analytics:daily-game:'.$today->format('Ymd'), [$field])
        ->andReturn(['0']);

    Redis::shouldReceive('hMget')
        ->with('analytics:daily-game:'.$yesterday->format('Ymd'), [$field])
        ->andReturn(['4']);

    $stats = app(GamePlayStatsService::class);

    expect($stats->demoPlayCounts(['math'], GameContentService::GAME_TUG_OF_WAR)['math'])->toBe(4);

    Redis::shouldReceive('hGetAll')
        ->with('analytics:daily-game:'.$yesterday->format('Ymd'))
        ->andReturn([$field => '4']);

    Redis::shouldReceive('hGetAll')->andReturn([]);
    Redis::shouldReceive('pipeline')->andReturnNull();

    app(DailyAnalyticsService::class)->flush($yesterday);

    expect(DailyGameStat::query()->where('subject_key', 'math')->value('plays_count'))->toBe(4);

    // The fold moved the day out of the hash and into a row the cached prior/today
    // split predates, so the counter is only whole if the cache namespace moved with it.
    expect($stats->demoPlayCounts(['math'], GameContentService::GAME_TUG_OF_WAR)['math'])->toBe(4);
});

function legacyTugStat(string $date, int $plays): void
{
    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => GameContentService::GAME_TUG_OF_WAR,
        'subject_key' => '',
        'stat_date' => $date,
        'plays_count' => $plays,
    ]);
}

it('adds the old site\'s tug-of-war plays to the math demo only', function (): void {
    $today = CarbonImmutable::today();

    demoStat('math', $today->subDay()->toDateString(), 50);
    demoStat('rus', $today->subDay()->toDateString(), 20);
    legacyTugStat('2026-03-26', 600);
    legacyTugStat('2026-10-09', 400);

    Redis::shouldReceive('hMget')->andThrow(new RuntimeException('down'));

    $counts = app(GamePlayStatsService::class)
        ->demoPlayCounts(['math', 'rus'], GameContentService::GAME_TUG_OF_WAR);

    expect($counts)->toBe(['math' => 1050, 'rus' => 20]);
});

it('never adds a free-game tug-of-war row dated after the cutover day', function (): void {
    legacyTugStat('2026-10-09', 400);
    legacyTugStat('2026-10-10', 999);

    Redis::shouldReceive('hMget')->andThrow(new RuntimeException('down'));

    $counts = app(GamePlayStatsService::class)
        ->demoPlayCounts(['math'], GameContentService::GAME_TUG_OF_WAR);

    expect($counts['math'])->toBe(400);
});

it('adds nothing when the legacy mapping is not configured', function (): void {
    config(['games.legacy_demo_plays' => []]);
    legacyTugStat('2026-10-09', 400);

    Redis::shouldReceive('hMget')->andThrow(new RuntimeException('down'));

    expect(app(GamePlayStatsService::class)->demoPlayCounts(['math'], GameContentService::GAME_TUG_OF_WAR)['math'])->toBe(0);
});
