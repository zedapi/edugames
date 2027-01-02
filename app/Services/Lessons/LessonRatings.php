<?php

namespace App\Services\Lessons;

use App\Models\Lesson;
use App\Models\LessonRating;
use App\Models\User;
use Illuminate\Support\Str;

class LessonRatings
{
    public const COMMENT_MAX = 200;

    private const SHOWN_FROM = 5;

    public function __construct(
        private readonly LessonCatalog $catalog,
        private readonly LessonAccess $access,
    ) {}

    public function enabled(): bool
    {
        return $this->catalog->enabled() && (bool) config('edugames.lessons.rating_enabled', false);
    }

    public function accepts(?User $user, Lesson $lesson): bool
    {
        return $this->enabled()
            && $lesson->status === Lesson::STATUS_PUBLISHED
            && $lesson->published_at !== null
            && $this->access->hasFull($user);
    }

    public function offers(?User $user, Lesson $lesson): bool
    {
        return $this->accepts($user, $lesson)
            && LessonRating::query()->where('lesson_id', $lesson->getKey())->where('user_id', $user?->getKey())->doesntExist();
    }

    public function store(User $user, Lesson $lesson, int $stars, ?string $comment): void
    {
        $comment = Str::squish((string) preg_replace('/\p{Cc}+/u', ' ', (string) $comment));

        LessonRating::query()->upsert(
            [[
                'lesson_id' => $lesson->getKey(),
                'user_id' => $user->getKey(),
                'stars' => $stars,
                'comment' => $comment === '' ? null : $comment,
            ]],
            ['lesson_id', 'user_id'],
            ['stars', 'comment'],
        );
    }

    /**
     * @return array{average: float, votes: int}|null
     */
    public function forLesson(Lesson $lesson): ?array
    {
        return $this->forLessons([(int) $lesson->getKey()])[$lesson->getKey()] ?? null;
    }

    /**
     * @param  list<int>  $lessonIds
     * @return array<int, array{average: float, votes: int}>
     */
    public function forLessons(array $lessonIds): array
    {
        if ($lessonIds === [] || ! $this->enabled()) {
            return [];
        }

        return LessonRating::query()
            ->toBase()
            ->selectRaw('lesson_id, avg(stars) as average, count(*) as votes')
            ->whereIn('lesson_id', $lessonIds)
            ->groupBy('lesson_id')
            ->havingRaw('count(*) >= ?', [self::SHOWN_FROM])
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->lesson_id => [
                'average' => round((float) $row->average, 1),
                'votes' => (int) $row->votes,
            ]])
            ->all();
    }
}
