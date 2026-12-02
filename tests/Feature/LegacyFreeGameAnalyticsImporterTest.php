<?php

use App\Models\DailyGameStat;
use App\Models\FreeGameRanking;
use App\Models\User;
use App\Support\LegacyFreeGameAnalyticsSqlImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('imports free game rankings and daily analytics without downgrading better existing records', function (): void {
    $user = User::factory()->create();
    $path = storage_path('framework/testing/legacy-free-games-'.Str::uuid().'.sql');

    $guestIdentity = 'g:'.sha1('alice');

    FreeGameRanking::query()->create([
        'game_slug' => 'colors',
        'user_id' => null,
        'identity_key' => $guestIdentity,
        'username' => 'Alice',
        'level' => 14,
        'score' => 150,
        'duration_seconds' => 20,
    ]);

    DailyGameStat::query()->create([
        'game_context' => 'free_game',
        'game_key' => 'colors',
        'subject_key' => '',
        'content_set_id' => null,
        'stat_date' => '2026-03-26',
        'plays_count' => 999,
    ]);

    File::put($path, <<<SQL
INSERT INTO `colors_rankings` (`id`, `user_id`, `username`, `level`, `score`, `duration_seconds`, `created_at`) VALUES
(1, NULL, 'Alice', 12, 100, 30, '2026-02-12 19:31:41'),
(2, NULL, 'Alice', 13, 120, 25, '2026-02-12 19:32:41'),
(3, {$user->getKey()}, 'Registered', 18, 170, 40, '2026-02-12 19:33:41');

INSERT INTO `flags_rankings` (`id`, `user_id`, `username`, `correct_count`, `total_count`, `duration_seconds`, `created_at`) VALUES
(1, NULL, 'Flagger', 16, 20, 71, '2026-02-12 20:12:11');

INSERT INTO `memory_rankings` (`id`, `user_id`, `username`, `level`, `score`, `duration_seconds`, `created_at`) VALUES
(1, NULL, 'Memory', 3, 60, 31, '2026-02-12 19:31:39');

INSERT INTO `free_game_analytics_games` (`id`, `slug`, `name`, `description`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
(1, 'colors', 'Colors', NULL, 1, 10, '2026-03-26 21:21:34', '2026-03-26 21:21:34');

INSERT INTO `free_game_analytics_daily_stats` (`id`, `game_id`, `stat_date`, `play_count`, `last_played_at`, `created_at`, `updated_at`) VALUES
(1, 1, '2026-03-26', 120, '2026-03-26 23:59:00', '2026-03-26 21:21:34', '2026-03-26 23:59:00'),
(2, 1, '2026-03-27', 140, '2026-03-27 23:59:57', '2026-03-27 00:00:04', '2026-03-27 23:59:57');
SQL);

    try {
        $report = LegacyFreeGameAnalyticsSqlImporter::make($path)->apply();

        expect($report['rankings']['imported'])->toBe(4)
            ->and($report['analytics']['imported'])->toBe(2);

        $guest = FreeGameRanking::query()
            ->where('game_slug', 'colors')
            ->where('identity_key', $guestIdentity)
            ->firstOrFail();

        expect((int) $guest->score)->toBe(150)
            ->and((int) $guest->duration_seconds)->toBe(20);

        $registered = FreeGameRanking::query()
            ->where('game_slug', 'colors')
            ->where('identity_key', 'u:'.$user->getKey())
            ->firstOrFail();

        expect((int) $registered->user_id)->toBe($user->getKey())
            ->and((int) $registered->score)->toBe(170)
            ->and((int) $registered->level)->toBe(18);

        // whereDate, not where: the `date` cast writes a full datetime, which
        // MySQL truncates to its DATE column but SQLite stores verbatim. The
        // importer and every production call site use whereDate for the same
        // reason (LegacyFreeGameAnalyticsSqlImporter:400, DailyAnalyticsService:262).
        $existingDay = DailyGameStat::query()
            ->where('game_context', 'free_game')
            ->where('game_key', 'colors')
            ->whereDate('stat_date', '2026-03-26')
            ->firstOrFail();

        $newDay = DailyGameStat::query()
            ->where('game_context', 'free_game')
            ->where('game_key', 'colors')
            ->whereDate('stat_date', '2026-03-27')
            ->firstOrFail();

        expect((int) $existingDay->plays_count)->toBe(999)
            ->and((int) $newDay->plays_count)->toBe(140);
    } finally {
        File::delete($path);
    }
});

it('imports only missing free game analytics without changing existing records', function (): void {
    $path = storage_path('framework/testing/legacy-free-games-missing-'.Str::uuid().'.sql');
    $guestIdentity = 'g:'.sha1('alice');

    FreeGameRanking::query()->create([
        'game_slug' => 'colors',
        'user_id' => null,
        'identity_key' => $guestIdentity,
        'username' => 'Current Alice',
        'level' => 99,
        'score' => 999,
        'duration_seconds' => 1,
    ]);

    DailyGameStat::query()->create([
        'game_context' => 'free_game',
        'game_key' => 'colors',
        'subject_key' => '',
        'content_set_id' => null,
        'stat_date' => '2026-03-26',
        'plays_count' => 999,
    ]);

    File::put($path, <<<'SQL'
INSERT INTO `colors_rankings` (`id`, `user_id`, `username`, `level`, `score`, `duration_seconds`, `created_at`) VALUES
(1, NULL, 'Alice', 12, 100, 30, '2026-02-12 19:31:41');
INSERT INTO `free_game_analytics_games` (`id`, `slug`, `name`, `description`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
(1, 'colors', 'Colors', NULL, 1, 10, '2026-03-26 21:21:34', '2026-03-26 21:21:34');
INSERT INTO `free_game_analytics_daily_stats` (`id`, `game_id`, `stat_date`, `play_count`, `last_played_at`, `created_at`, `updated_at`) VALUES
(1, 1, '2026-03-26', 120, '2026-03-26 23:59:00', '2026-03-26 21:21:34', '2026-03-26 23:59:00'),
(2, 1, '2026-03-27', 140, '2026-03-27 23:59:57', '2026-03-27 00:00:04', '2026-03-27 23:59:57');
SQL);

    try {
        $report = LegacyFreeGameAnalyticsSqlImporter::make($path)->applyMissing();

        expect($report['rankings']['existing'])->toBe(1)
            ->and($report['analytics']['existing'])->toBe(1)
            ->and(FreeGameRanking::query()->where('identity_key', $guestIdentity)->value('username'))->toBe('Current Alice')
            ->and((int) DailyGameStat::query()->whereDate('stat_date', '2026-03-26')->value('plays_count'))->toBe(999)
            ->and(DailyGameStat::query()->whereDate('stat_date', '2026-03-27')->exists())->toBeTrue();
    } finally {
        File::delete($path);
    }
});
