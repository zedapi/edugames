<?php

namespace App\Services\Lessons;

use App\Models\Lesson;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class LessonStats
{
    public const METRICS = ['present', 'lock', 'unlock', 'finish', 'game', 'print'];

    public const RECENT_DAYS = 30;

    private const TABLE = 'lesson_daily_stats';

    public function add(Lesson $lesson, string $metric): void
    {
        DB::table(self::TABLE)->upsert(
            [['stat_date' => now()->toDateString(), 'lesson_id' => $lesson->getKey(), 'metric' => $metric, 'total' => 1]],
            ['stat_date', 'lesson_id', 'metric'],
            ['total' => DB::raw('total + 1')],
        );
    }

    /**
     * @param  list<LessonCard>  $lessons
     * @return array<int, int>
     */
    public function opens(array $lessons): array
    {
        return DB::table(self::TABLE)
            ->whereIn('lesson_id', array_column($lessons, 'id'))
            ->where('metric', 'present')
            ->groupBy('lesson_id')
            ->selectRaw('lesson_id, SUM(total) AS opens')
            ->pluck('opens', 'lesson_id')
            ->map(fn (mixed $opens): int => (int) $opens)
            ->all();
    }

    /**
     * @param  Builder<Lesson>  $lessons
     * @return Builder<Lesson>
     */
    public function withRecent(Builder $lessons): Builder
    {
        $since = now()->subDays(self::RECENT_DAYS - 1)->toDateString();

        foreach (self::METRICS as $metric) {
            $lessons->addSelect(['recent_'.$metric => DB::table(self::TABLE)
                ->selectRaw('coalesce(sum(total), 0)')
                ->whereColumn('lesson_id', 'lessons.id')
                ->where('metric', $metric)
                ->where('stat_date', '>=', $since)]);
        }

        return $lessons;
    }
}
