<?php

use App\Models\ContentSet;
use App\Models\DailyGameCountryStat;
use App\Models\DailyGameStat;
use App\Models\DailyUserActivityStat;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * The fold queues one PFCOUNT per field in a single pipeline before it opens its
 * transaction, so the double answers in queue order rather than per key.
 *
 * @param  array<string, int>  $countsByKey
 */
function flushSketchPipeline(array $countsByKey = []): void
{
    Redis::shouldReceive('pipeline')->andReturnUsing(function (Closure $commands) use ($countsByKey): array {
        $queued = [];

        $pipe = Mockery::mock();
        $pipe->shouldReceive('pfCount')->andReturnUsing(function (string $key) use (&$queued): void {
            $queued[] = $key;
        });
        $pipe->shouldReceive('hIncrBy', 'expire', 'pfAdd')->andReturnNull();

        $commands($pipe);

        return array_map(static fn (string $key): int => $countsByKey[$key] ?? 0, $queued);
    });
}

it('flushes redis-backed daily analytics into the database', function () {
    $user = User::factory()->create();

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'type' => 'tug-of-war',
        'title' => 'Physics sprint',
        'slug' => 'physics-sprint',
        'visibility' => 'public',
        'status' => 'published',
        'items_count' => 0,
        'plays_count' => 5,
    ]);

    $date = now()->toImmutable()->startOfDay();
    $dateKey = $date->format('Ymd');

    Redis::shouldReceive('hGetAll')
        ->once()
        ->with('analytics:daily-game:'.$dateKey)
        ->andReturn([
            'content_set|tug-of-war|'.$set->getKey().'|'.$set->getKey() => '9',
            'free_game|flags||0' => '4',
        ]);

    Redis::shouldReceive('hGetAll')
        ->once()
        ->with('analytics:user-activity:'.$dateKey)
        ->andReturn([
            'u:'.$user->getKey().'|'.$user->getKey().'|gameplay_submit|flags' => '3',
            'guest|0|login_failure|' => '2',
        ]);

    Redis::shouldReceive('hGetAll')
        ->once()
        ->with('analytics:daily-country:'.$dateKey)
        ->andReturn([]);
    Redis::shouldReceive('hGetAll')->with('analytics:user-country:'.$dateKey)->andReturn([]);

    flushSketchPipeline();

    $result = app(DailyAnalyticsService::class)->flush($date);

    expect($result)->toBe([
        'game_stats' => 13,
        'user_activities' => 5,
        'country_stats' => 0,
        'user_countries' => 0,
        'guest_countries' => 0,
        'guest_experiments' => 0,
    ]);

    expect($set->fresh()->plays_count)->toBe(14);

    $contentSetStat = DailyGameStat::query()
        ->where('game_context', DailyAnalyticsService::CONTEXT_CONTENT_SET)
        ->where('game_key', 'tug-of-war')
        ->where('content_set_id', $set->getKey())
        ->first();

    $freeGameStat = DailyGameStat::query()
        ->where('game_context', DailyAnalyticsService::CONTEXT_FREE_GAME)
        ->where('game_key', 'flags')
        ->first();

    $userActivity = DailyUserActivityStat::query()
        ->where('actor_key', 'u:'.$user->getKey())
        ->where('event_key', DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT)
        ->first();

    $guestActivity = DailyUserActivityStat::query()
        ->where('actor_key', 'guest')
        ->where('event_key', DailyAnalyticsService::EVENT_LOGIN_FAILURE)
        ->first();

    expect($contentSetStat?->plays_count)->toBe(9)
        ->and($contentSetStat?->subject_key)->toBe((string) $set->getKey())
        ->and($freeGameStat?->plays_count)->toBe(4)
        ->and($userActivity?->total_count)->toBe(3)
        ->and($userActivity?->context_key)->toBe('flags')
        ->and($guestActivity?->total_count)->toBe(2);
});

it('leaves every counter where it was when the same day is flushed twice', function (): void {
    $user = User::factory()->create();

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'type' => 'tug-of-war',
        'title' => 'Physics sprint',
        'slug' => 'physics-sprint-repeat',
        'visibility' => 'public',
        'status' => 'published',
        'items_count' => 0,
        'plays_count' => 5,
    ]);

    $date = now()->toImmutable()->startOfDay();
    $dateKey = $date->format('Ymd');
    $gameField = 'content_set|tug-of-war|'.$set->getKey().'|'.$set->getKey();

    Redis::shouldReceive('hGetAll')->with('analytics:daily-game:'.$dateKey)->andReturn([$gameField => '9']);
    Redis::shouldReceive('hGetAll')->with('analytics:user-activity:'.$dateKey)->andReturn([
        'u:'.$user->getKey().'|'.$user->getKey().'|gameplay_submit|flags' => '3',
    ]);
    Redis::shouldReceive('hGetAll')->with('analytics:daily-country:'.$dateKey)->andReturn([
        'content_set|tug-of-war|UZ' => '9',
    ]);
    Redis::shouldReceive('hGetAll')->with('analytics:user-country:'.$dateKey)->andReturn([]);
    flushSketchPipeline([
        'analytics:daily-visitors:'.$dateKey.':'.$gameField => 4,
        'analytics:daily-country-visitors:'.$dateKey.':content_set|tug-of-war|UZ' => 4,
    ]);

    $analytics = app(DailyAnalyticsService::class);

    expect($analytics->flush($date))->toBe([
        'game_stats' => 9,
        'user_activities' => 3,
        'country_stats' => 9,
        'user_countries' => 0,
        'guest_countries' => 0,
        'guest_experiments' => 0,
    ]);

    // The Redis hash holds the running daily total, so a second fold of the same day
    // must apply a delta of zero rather than adding the total again.
    expect($analytics->flush($date))->toBe([
        'game_stats' => 0,
        'user_activities' => 0,
        'country_stats' => 0,
        'user_countries' => 0,
        'guest_countries' => 0,
        'guest_experiments' => 0,
    ]);

    $gameStat = DailyGameStat::query()
        ->where('game_context', DailyAnalyticsService::CONTEXT_CONTENT_SET)
        ->where('game_key', 'tug-of-war')
        ->firstOrFail();

    $countryStat = DailyGameCountryStat::query()
        ->where('game_context', DailyAnalyticsService::CONTEXT_CONTENT_SET)
        ->firstOrFail();

    expect($gameStat->plays_count)->toBe(9)
        ->and($gameStat->unique_visitors)->toBe(4)
        ->and($countryStat->plays_count)->toBe(9)
        ->and($countryStat->unique_visitors)->toBe(4)
        ->and($set->fresh()->plays_count)->toBe(14)
        ->and(DailyGameStat::query()->count())->toBe(1)
        ->and(DailyGameCountryStat::query()->count())->toBe(1);
});

it('keeps a persisted unique visitor count when the sketch behind it has expired', function (): void {
    $date = now()->toImmutable()->startOfDay();
    $dateKey = $date->format('Ymd');
    $field = 'free_game|flags||0';

    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => 'flags',
        'subject_key' => '',
        'stat_date' => $date->toDateString(),
        'plays_count' => 12,
        'unique_visitors' => 7,
    ]);

    DailyGameCountryStat::query()->create([
        'stat_date' => $date->toDateString(),
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => 'flags',
        'country_code' => 'UZ',
        'plays_count' => 12,
        'unique_visitors' => 7,
    ]);

    Redis::shouldReceive('hGetAll')->with('analytics:daily-game:'.$dateKey)->andReturn([$field => '12']);
    Redis::shouldReceive('hGetAll')->with('analytics:user-activity:'.$dateKey)->andReturn([]);
    Redis::shouldReceive('hGetAll')->with('analytics:daily-country:'.$dateKey)->andReturn(['free_game|flags|UZ' => '12']);
    Redis::shouldReceive('hGetAll')->with('analytics:user-country:'.$dateKey)->andReturn([]);

    // The 8-day sketch is gone; PFCOUNT on a missing key is 0, which must never
    // overwrite a figure an earlier fold already wrote.
    flushSketchPipeline();

    app(DailyAnalyticsService::class)->flush($date);

    $gameStat = DailyGameStat::query()->where('game_key', 'flags')->firstOrFail();
    $countryStat = DailyGameCountryStat::query()->where('country_code', 'UZ')->firstOrFail();

    expect($gameStat->unique_visitors)->toBe(7)
        ->and($gameStat->plays_count)->toBe(12)
        ->and($countryStat->unique_visitors)->toBe(7)
        ->and($countryStat->plays_count)->toBe(12);
});

it('refuses to roll the visitor analytics migration back', function (): void {
    $migration = require database_path('migrations/2026_09_09_100000_add_visitor_analytics_to_daily_game_stats.php');

    expect(fn () => $migration->down())
        ->toThrow(RuntimeException::class, 'forward-only');
});

it('folds the play count into the set without moving its updated_at', function (): void {
    $user = User::factory()->create();

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'type' => 'tug-of-war',
        'title' => 'Physics sprint',
        'slug' => 'physics-sprint',
        'visibility' => 'public',
        'status' => 'published',
        'items_count' => 0,
        'plays_count' => 5,
    ]);

    // Pinned to a distinct past second: a same-second fixture would hide an
    // `updated_at` the counter write touches, and the sitemap emits that column.
    $editedAt = now()->subDays(3)->startOfSecond();
    $set->forceFill(['updated_at' => $editedAt])->save();

    $date = now()->toImmutable()->startOfDay();
    $dateKey = $date->format('Ymd');

    Redis::shouldReceive('hGetAll')
        ->once()
        ->with('analytics:daily-game:'.$dateKey)
        ->andReturn([
            'content_set|tug-of-war|'.$set->getKey().'|'.$set->getKey() => '9',
        ]);

    Redis::shouldReceive('hGetAll')
        ->once()
        ->with('analytics:user-activity:'.$dateKey)
        ->andReturn([]);

    Redis::shouldReceive('hGetAll')
        ->once()
        ->with('analytics:daily-country:'.$dateKey)
        ->andReturn([]);
    Redis::shouldReceive('hGetAll')->with('analytics:user-country:'.$dateKey)->andReturn([]);

    flushSketchPipeline();

    app(DailyAnalyticsService::class)->flush($date);

    $fresh = $set->fresh();

    expect($fresh->plays_count)->toBe(14)
        ->and($fresh->updated_at?->toDateTimeString())->toBe($editedAt->toDateTimeString());
});

it('folds the whole day when a user and a set it counted were hard-deleted before the flush', function (): void {
    $owner = User::factory()->create();
    $gone = User::factory()->create();
    $kept = User::factory()->create();

    $goneSet = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'type' => 'tug-of-war',
        'title' => 'Removed sprint',
        'slug' => 'removed-sprint',
        'visibility' => 'public',
        'status' => 'published',
        'items_count' => 0,
        'plays_count' => 0,
    ]);

    $date = now()->toImmutable()->startOfDay();
    $dateKey = $date->format('Ymd');
    $goneSetId = $goneSet->getKey();
    $goneUserId = $gone->getKey();

    Redis::shouldReceive('hGetAll')->with('analytics:daily-game:'.$dateKey)->andReturn([
        'content_set|tug-of-war|'.$goneSetId.'|'.$goneSetId => '6',
        'free_game|flags||0' => '4',
    ]);
    Redis::shouldReceive('hGetAll')->with('analytics:user-activity:'.$dateKey)->andReturn([
        'u:'.$goneUserId.'|'.$goneUserId.'|login_success|' => '3',
        'u:'.$kept->getKey().'|'.$kept->getKey().'|login_success|' => '2',
    ]);
    Redis::shouldReceive('hGetAll')->with('analytics:daily-country:'.$dateKey)->andReturn([
        'free_game|flags|UZ' => '4',
    ]);
    Redis::shouldReceive('hGetAll')->with('analytics:user-country:'.$dateKey)->andReturn([]);
    flushSketchPipeline();

    $goneSet->forceDelete();
    $gone->forceDelete();

    expect(app(DailyAnalyticsService::class)->flush($date))->toBe([
        'game_stats' => 10,
        'user_activities' => 5,
        'country_stats' => 4,
        'user_countries' => 0,
        'guest_countries' => 0,
        'guest_experiments' => 0,
    ]);

    $orphanedPlays = DailyGameStat::query()
        ->where('game_context', DailyAnalyticsService::CONTEXT_CONTENT_SET)
        ->where('subject_key', (string) $goneSetId)
        ->firstOrFail();

    $orphanedLogins = DailyUserActivityStat::query()->where('actor_key', 'u:'.$goneUserId)->firstOrFail();
    $keptLogins = DailyUserActivityStat::query()->where('actor_key', 'u:'.$kept->getKey())->firstOrFail();

    expect($orphanedPlays->plays_count)->toBe(6)
        ->and($orphanedPlays->content_set_id)->toBeNull()
        ->and($orphanedLogins->total_count)->toBe(3)
        ->and($orphanedLogins->user_id)->toBeNull()
        ->and($keptLogins->user_id)->toBe($kept->getKey())
        ->and(DailyGameCountryStat::query()->where('country_code', 'UZ')->value('plays_count'))->toBe(4);
});

function outsideTheTestTransaction(Closure $run): void
{
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    DB::rollBack();

    try {
        expect(DB::transactionLevel())->toBe(0);
        $run();
    } finally {
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];
    }
}

/**
 * @return array{games: array<string, string>, activities: array<string, string>, countries: array<string, string>}
 */
function manyDailyFields(ContentSet $set): array
{
    $fields = ['games' => [], 'activities' => [], 'countries' => []];

    foreach (range(1, 230) as $number) {
        $fields['games']['free_game|game-'.$number.'||0'] = '2';
        $fields['activities']['guest-'.$number.'|0|login_failure|'] = '3';
        $fields['countries']['free_game|game-'.$number.'|UZ'] = '2';
    }

    $fields['games']['content_set|tug-of-war|'.$set->getKey().'|'.$set->getKey()] = '9';

    return $fields;
}

function fakeDailyHashes(string $dateKey, array $fields): void
{
    Redis::shouldReceive('hGetAll')->with('analytics:daily-game:'.$dateKey)->andReturn($fields['games']);
    Redis::shouldReceive('hGetAll')->with('analytics:user-activity:'.$dateKey)->andReturn($fields['activities']);
    Redis::shouldReceive('hGetAll')->with('analytics:daily-country:'.$dateKey)->andReturn($fields['countries']);
    Redis::shouldReceive('hGetAll')->with('analytics:user-country:'.$dateKey)->andReturn([]);
}

function flushTestSet(): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => User::factory()->create()->getKey(),
        'type' => 'tug-of-war',
        'title' => 'Physics sprint',
        'slug' => 'physics-sprint-'.Str::lower(Str::random(6)),
        'visibility' => 'public',
        'status' => 'published',
        'items_count' => 0,
        'plays_count' => 0,
    ]);
}

it('reaches the same totals when a batch is retried as in a run without a failure', function (): void {
    outsideTheTestTransaction(function (): void {
        $set = flushTestSet();
        $fields = manyDailyFields($set);
        $clean = now()->toImmutable()->startOfDay()->subDays(2);
        $retried = $clean->addDay();
        fakeDailyHashes($clean->format('Ymd'), $fields);
        fakeDailyHashes($retried->format('Ymd'), $fields);
        flushSketchPipeline();
        $analytics = app(DailyAnalyticsService::class);

        $expected = $analytics->flush($clean);
        $cleanPlays = (int) $set->fresh()->plays_count;

        $failures = [];
        $created = [];

        foreach ([DailyGameStat::class, DailyUserActivityStat::class, DailyGameCountryStat::class] as $model) {
            $created[$model] = 0;
            $model::created(function () use ($model, &$created, &$failures): void {
                if (++$created[$model] === 215) {
                    $failures[] = $model;

                    throw new PDOException('Deadlock found when trying to get lock; try restarting transaction');
                }
            });
        }

        expect($analytics->flush($retried))->toBe($expected)
            ->and($failures)->toHaveCount(3)
            ->and($expected['game_stats'])->toBe(469)
            ->and($expected['user_activities'])->toBe(690)
            ->and($expected['country_stats'])->toBe(460)
            ->and($cleanPlays)->toBe(9)
            ->and((int) $set->fresh()->plays_count)->toBe(18);

        foreach ([$clean, $retried] as $day) {
            expect((int) DailyGameStat::query()->where('stat_date', $day)->sum('plays_count'))->toBe(469)
                ->and((int) DailyUserActivityStat::query()->where('stat_date', $day)->sum('total_count'))->toBe(690)
                ->and((int) DailyGameCountryStat::query()->where('stat_date', $day)->sum('plays_count'))->toBe(460);
        }
    });
});

it('keeps the finished batches of a day that stops halfway and completes it on the next run', function (): void {
    outsideTheTestTransaction(function (): void {
        $set = flushTestSet();
        $date = now()->toImmutable()->startOfDay()->subDay();
        fakeDailyHashes($date->format('Ymd'), manyDailyFields($set));
        flushSketchPipeline();
        $analytics = app(DailyAnalyticsService::class);
        $broken = true;
        DailyGameStat::created(function (DailyGameStat $row) use (&$broken): void {
            if ($broken && $row->game_key === 'game-215') {
                throw new RuntimeException('stopped');
            }
        });

        expect(fn () => $analytics->flush($date))->toThrow(RuntimeException::class, 'stopped')
            ->and(DailyGameStat::query()->where('stat_date', $date)->count())->toBe(200)
            ->and((int) $set->fresh()->plays_count)->toBe(0);

        $broken = false;

        expect($analytics->flush($date)['game_stats'])->toBe(69)
            ->and((int) DailyGameStat::query()->where('stat_date', $date)->sum('plays_count'))->toBe(469)
            ->and((int) $set->fresh()->plays_count)->toBe(9);
    });
});
