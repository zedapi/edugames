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
