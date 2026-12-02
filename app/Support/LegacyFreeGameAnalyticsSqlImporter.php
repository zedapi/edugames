<?php

namespace App\Support;

use App\Models\DailyGameStat;
use App\Models\FreeGameRanking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class LegacyFreeGameAnalyticsSqlImporter
{
    private const COLORS_COLUMNS = [
        'id',
        'user_id',
        'username',
        'level',
        'score',
        'duration_seconds',
        'created_at',
    ];

    private const FLAGS_COLUMNS = [
        'id',
        'user_id',
        'username',
        'correct_count',
        'total_count',
        'duration_seconds',
        'created_at',
    ];

    private const MEMORY_COLUMNS = [
        'id',
        'user_id',
        'username',
        'level',
        'score',
        'duration_seconds',
        'created_at',
    ];

    private const GAME_COLUMNS = [
        'id',
        'slug',
        'name',
        'description',
        'is_active',
        'sort_order',
        'created_at',
        'updated_at',
    ];

    private const DAILY_COLUMNS = [
        'id',
        'game_id',
        'stat_date',
        'play_count',
        'last_played_at',
        'created_at',
        'updated_at',
    ];

    private const RANKING_TABLES = [
        'colors_rankings' => 'colors',
        'flags_rankings' => 'flags',
        'memory_rankings' => 'memory',
    ];

    private CarbonImmutable $capturedAt;

    private LegacySqlDumpReader $reader;

    public function __construct(
        private readonly string $sqlPath,
        ?CarbonImmutable $capturedAt = null,
    ) {
        $this->capturedAt = $capturedAt ?? CarbonImmutable::now((string) config('app.timezone'));
        $this->reader = new LegacySqlDumpReader($sqlPath);
    }

    public static function make(?string $sqlPath = null): self
    {
        return new self(LegacySqlDumpReader::resolvePath($sqlPath));
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $this->assertSchemaReady();

        return $this->analyse()['report'];
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(): array
    {
        $this->assertSchemaReady();
        $analysis = $this->analyse();

        return DB::transaction(function () use ($analysis): array {
            $report = $analysis['report'];

            foreach ($analysis['rankings'] as $ranking) {
                $this->persistRanking($ranking);
                $report['rankings']['imported']++;
            }

            foreach ($analysis['daily_stats'] as $stat) {
                $this->persistDailyStat($stat);
                $report['analytics']['imported']++;
            }

            return $report;
        }, 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyMissing(): array
    {
        $this->assertSchemaReady();
        $analysis = $this->analyse();

        return DB::transaction(function () use ($analysis): array {
            $report = $analysis['report'];
            $report['rankings']['existing'] = 0;
            $report['rankings']['inserted'] = 0;
            $report['analytics']['existing'] = 0;
            $report['analytics']['inserted'] = 0;

            foreach ($analysis['rankings'] as $ranking) {
                $exists = FreeGameRanking::query()
                    ->where('game_slug', (string) $ranking['game_slug'])
                    ->where('identity_key', (string) $ranking['identity_key'])
                    ->exists();

                if ($exists) {
                    $report['rankings']['existing']++;

                    continue;
                }

                $this->persistRanking($ranking);
                $report['rankings']['inserted']++;
            }

            foreach ($analysis['daily_stats'] as $stat) {
                $exists = DailyGameStat::query()
                    ->where('game_context', (string) $stat['game_context'])
                    ->where('game_key', (string) $stat['game_key'])
                    ->where('subject_key', (string) $stat['subject_key'])
                    ->whereDate('stat_date', (string) $stat['stat_date'])
                    ->exists();

                if ($exists) {
                    $report['analytics']['existing']++;

                    continue;
                }

                $this->persistDailyStat($stat);
                $report['analytics']['inserted']++;
            }

            return $report;
        }, 1);
    }

    /**
     * @return array{
     *     report: array<string, mixed>,
     *     rankings: list<array<string, mixed>>,
     *     daily_stats: list<array<string, mixed>>
     * }
     */
    private function analyse(): array
    {
        $this->reader->assertReadable('Legacy free game analytics SQL dump');

        $targetUsers = DB::table('users')
            ->pluck('id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
            ->all();

        $report = [
            'rankings' => [
                'rows_total' => 0,
                'best_entries' => 0,
                'imported' => 0,
                'registered_entries' => 0,
                'guest_entries' => 0,
            ],
            'analytics' => [
                'games_total' => 0,
                'daily_rows_total' => 0,
                'daily_entries' => 0,
                'imported' => 0,
            ],
            'by_game' => [
                'colors' => 0,
                'flags' => 0,
                'memory' => 0,
            ],
            'skipped' => [
                'blank_username' => 0,
                'invalid_ranking_row' => 0,
                'missing_registered_user' => 0,
                'missing_game_mapping' => 0,
                'blank_game_slug' => 0,
                'zero_play_count' => 0,
                'invalid_stat_date' => 0,
            ],
        ];

        $rankings = [];

        foreach (self::RANKING_TABLES as $table => $slug) {
            $columns = match ($table) {
                'colors_rankings' => self::COLORS_COLUMNS,
                'flags_rankings' => self::FLAGS_COLUMNS,
                'memory_rankings' => self::MEMORY_COLUMNS,
                default => throw new RuntimeException("Unsupported legacy ranking table [{$table}]."),
            };

            foreach ($this->reader->rows($table, $columns) as $row) {
                $report['rankings']['rows_total']++;

                $candidate = $this->buildRankingCandidate($slug, $row, $targetUsers, $report['skipped']);

                if ($candidate === null) {
                    continue;
                }

                $key = $candidate['game_slug'].'|'.$candidate['identity_key'];
                $current = $rankings[$key] ?? null;

                if ($current === null || $this->isBetter(
                    $candidate['score'],
                    $candidate['duration_seconds'],
                    (int) $current['score'],
                    (int) $current['duration_seconds'],
                )) {
                    $rankings[$key] = $candidate;
                }
            }
        }

        foreach ($rankings as $ranking) {
            $report['rankings']['best_entries']++;
            $report['by_game'][(string) $ranking['game_slug']]++;

            if (($ranking['user_id'] ?? null) !== null) {
                $report['rankings']['registered_entries']++;
            } else {
                $report['rankings']['guest_entries']++;
            }
        }

        $gamesById = [];

        foreach ($this->reader->rows('free_game_analytics_games', self::GAME_COLUMNS) as $row) {
            $report['analytics']['games_total']++;

            $gameId = $this->positiveInt($row['id'] ?? null, 'free game analytics game ID');
            $slug = $this->normalizeGameSlug((string) ($row['slug'] ?? ''));

            if ($slug === '') {
                $report['skipped']['blank_game_slug']++;

                continue;
            }

            $gamesById[$gameId] = [
                'slug' => $slug,
            ];
        }

        $dailyStats = [];

        foreach ($this->reader->rows('free_game_analytics_daily_stats', self::DAILY_COLUMNS) as $row) {
            $report['analytics']['daily_rows_total']++;

            $gameId = $this->positiveInt($row['game_id'] ?? null, 'free game analytics daily stat game ID');

            if (! isset($gamesById[$gameId])) {
                $report['skipped']['missing_game_mapping']++;

                continue;
            }

            $statDate = $this->nullableDate($row['stat_date'] ?? null);

            if ($statDate === null) {
                $report['skipped']['invalid_stat_date']++;

                continue;
            }

            $playCount = max(0, (int) ($row['play_count'] ?? 0));

            if ($playCount === 0) {
                $report['skipped']['zero_play_count']++;

                continue;
            }

            $slug = (string) $gamesById[$gameId]['slug'];
            $key = $slug.'|'.$statDate;
            $current = $dailyStats[$key] ?? null;

            $candidate = [
                'game_context' => 'free_game',
                'game_key' => $slug,
                'subject_key' => '',
                'content_set_id' => null,
                'stat_date' => $statDate,
                'plays_count' => $playCount,
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
            ];

            if ($current === null || $playCount > (int) $current['plays_count']) {
                $dailyStats[$key] = $candidate;
            }
        }

        $report['analytics']['daily_entries'] = count($dailyStats);

        if ($report['rankings']['rows_total'] === 0 && $report['analytics']['daily_rows_total'] === 0) {
            throw new RuntimeException('Legacy SQL dump does not contain free game ranking or analytics data.');
        }

        return [
            'report' => $report,
            'rankings' => array_values($rankings),
            'daily_stats' => array_values($dailyStats),
        ];
    }

    /**
     * @param  array<string, mixed>  $skipped
     * @param  array<int, bool>  $targetUsers
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function buildRankingCandidate(string $slug, array $row, array $targetUsers, array &$skipped): ?array
    {
        $username = $this->normalizeUsername((string) ($row['username'] ?? ''));

        if ($username === '') {
            $skipped['blank_username']++;

            return null;
        }

        $legacyUserId = $this->nullablePositiveInt($row['user_id'] ?? null);
        $targetUserId = null;

        if ($legacyUserId !== null) {
            if (isset($targetUsers[$legacyUserId])) {
                $targetUserId = $legacyUserId;
            } else {
                $skipped['missing_registered_user']++;
            }
        }

        $level = match ($slug) {
            'flags' => max(1, (int) ($row['total_count'] ?? 0)),
            default => max(1, (int) ($row['level'] ?? 0)),
        };

        $score = match ($slug) {
            'flags' => max(0, (int) ($row['correct_count'] ?? 0)),
            default => max(0, (int) ($row['score'] ?? 0)),
        };

        $duration = max(1, (int) ($row['duration_seconds'] ?? 0));

        if ($level <= 0 || $score <= 0) {
            $skipped['invalid_ranking_row']++;

            return null;
        }

        return [
            'game_slug' => $slug,
            'user_id' => $targetUserId,
            'identity_key' => $targetUserId !== null
                ? 'u:'.$targetUserId
                : 'g:'.sha1(mb_strtolower($username)),
            'username' => $username,
            'level' => $level,
            'score' => $score,
            'duration_seconds' => $duration,
            'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
            'updated_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $ranking
     */
    private function persistRanking(array $ranking): FreeGameRanking
    {
        $record = FreeGameRanking::query()->firstOrNew([
            'game_slug' => (string) $ranking['game_slug'],
            'identity_key' => (string) $ranking['identity_key'],
        ]);

        $currentScore = (int) ($record->score ?? 0);
        $currentDuration = (int) ($record->duration_seconds ?? 0);

        if ($record->exists && ! $this->isBetter(
            (int) $ranking['score'],
            (int) $ranking['duration_seconds'],
            $currentScore,
            $currentDuration,
        )) {
            return $record;
        }

        $record->forceFill([
            'user_id' => $ranking['user_id'],
            'username' => (string) $ranking['username'],
            'level' => (int) $ranking['level'],
            'score' => (int) $ranking['score'],
            'duration_seconds' => (int) $ranking['duration_seconds'],
            'created_at' => $record->exists && $record->created_at !== null
                ? min((string) $record->created_at, (string) $ranking['created_at'])
                : $ranking['created_at'],
            'updated_at' => $ranking['updated_at'],
        ])->save();

        return $record;
    }

    /**
     * @param  array<string, mixed>  $stat
     */
    private function persistDailyStat(array $stat): DailyGameStat
    {
        $record = DailyGameStat::query()
            ->where('game_context', (string) $stat['game_context'])
            ->where('game_key', (string) $stat['game_key'])
            ->where('subject_key', (string) $stat['subject_key'])
            ->whereDate('stat_date', (string) $stat['stat_date'])
            ->first();

        if ($record && (int) $record->plays_count >= (int) $stat['plays_count']) {
            return $record;
        }

        $record ??= new DailyGameStat;

        $record->forceFill([
            'game_context' => (string) $stat['game_context'],
            'game_key' => (string) $stat['game_key'],
            'subject_key' => (string) $stat['subject_key'],
            'content_set_id' => null,
            'stat_date' => (string) $stat['stat_date'],
            'plays_count' => (int) $stat['plays_count'],
            'created_at' => $record->exists && $record->created_at !== null
                ? min((string) $record->created_at, (string) $stat['created_at'])
                : $stat['created_at'],
            'updated_at' => (string) $stat['updated_at'],
        ])->save();

        return $record;
    }

    private function assertSchemaReady(): void
    {
        $contracts = [
            'users' => ['id'],
            'free_game_rankings' => [
                'game_slug',
                'user_id',
                'identity_key',
                'username',
                'level',
                'score',
                'duration_seconds',
                'created_at',
                'updated_at',
            ],
            'daily_game_stats' => [
                'game_context',
                'game_key',
                'subject_key',
                'content_set_id',
                'stat_date',
                'plays_count',
                'created_at',
                'updated_at',
            ],
        ];

        foreach ($contracts as $table => $columns) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                throw new RuntimeException("Target table {$table} is missing its required import contract.");
            }
        }
    }

    private function normalizeUsername(string $value): string
    {
        $value = trim(strip_tags($value));
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $value) ?? $value;
        $value = trim($value);

        if (mb_strlen($value) > 64) {
            $value = mb_substr($value, 0, 64);
        }

        return $value;
    }

    private function normalizeGameSlug(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9_-]+/', '-', $value) ?? $value;
        $value = trim($value, '-');

        if (strlen($value) > 64) {
            $value = substr($value, 0, 64);
        }

        return $value;
    }

    private function nullablePositiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $number = (int) $value;

        return $number > 0 ? $number : null;
    }

    private function positiveInt(mixed $value, string $label): int
    {
        $number = (int) $value;

        if ($number <= 0) {
            throw new RuntimeException("Legacy {$label} must be a positive integer.");
        }

        return $number;
    }

    private function nullableDateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($text, (string) config('app.timezone'))->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function nullableDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($text, (string) config('app.timezone'))->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function dateTimeOrCaptured(mixed $value): string
    {
        return $this->nullableDateTime($value) ?? $this->capturedAt->toDateTimeString();
    }

    private function isBetter(int $score, int $duration, int $referenceScore, int $referenceDuration): bool
    {
        return $score > $referenceScore || ($score === $referenceScore && $duration < $referenceDuration);
    }
}
