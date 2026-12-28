<?php

namespace App\Services\Lessons;

use App\Models\Lesson;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class LessonCatalog
{
    public const LANGUAGE = 'uz';

    private const SECTION_FROM = 3;

    private const COUNT_KEY = 'lessons:published-count';

    private const COUNT_SECONDS = 60;

    private const MORE_LESSONS = 2;

    public function enabled(): bool
    {
        return (bool) config('edugames.lessons.enabled', false);
    }

    public function find(string $slug, ?User $user): ?Lesson
    {
        if (! $this->enabled()) {
            return null;
        }

        $query = Lesson::query()->forLanguage(self::LANGUAGE)->where('slug', $slug);

        return $user?->can('manage-lessons')
            ? $query->whereIn('status', [Lesson::STATUS_DRAFT, Lesson::STATUS_PUBLISHED])->first()
            : $query->published()->first();
    }

    public function published(string $slug): ?Lesson
    {
        return $this->enabled()
            ? Lesson::query()->forLanguage(self::LANGUAGE)->where('slug', $slug)->published()->select(['id', 'status', 'published_at'])->first()
            : null;
    }

    /**
     * @return list<LessonCard>
     */
    public function listed(?User $user): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return $this->cards($user?->can('manage-lessons')
            ? Lesson::query()->whereIn('status', [Lesson::STATUS_DRAFT, Lesson::STATUS_PUBLISHED])
            : Lesson::query()->published());
    }

    public function card(Lesson $lesson): LessonCard
    {
        $lesson->loadMissing(['grade', 'subject']);
        $document = $lesson->document;

        return LessonCard::from($lesson, $document['art'] ?? null, $document['slides'][0]['art'] ?? null);
    }

    /**
     * @return list<LessonCard>
     */
    public function neighbours(Lesson $lesson): array
    {
        $cards = $this->cards(Lesson::query()
            ->where('grade_id', $lesson->grade_id)
            ->where(fn (Builder $query) => $query
                ->where('id', $lesson->getKey())
                ->orWhere(fn (Builder $other) => $other->published())));
        $at = (int) array_search($lesson->getKey(), array_column($cards, 'id'), true);

        return array_slice([...array_slice($cards, $at + 1), ...array_reverse(array_slice($cards, 0, $at))], 0, self::MORE_LESSONS);
    }

    public function forArticle(string $article): ?LessonCard
    {
        return $this->enabled()
            ? $this->cards(Lesson::query()->published()->where('article', $article))[0] ?? null
            : null;
    }

    public function sitemapVersion(): string
    {
        if (! $this->opensSection()) {
            return '';
        }

        $state = Lesson::query()->forLanguage(self::LANGUAGE)->published()->toBase()
            ->selectRaw('COUNT(*) AS total, SUM(id) AS ids, MAX(updated_at) AS changed')
            ->first();

        return substr(hash('sha256', (string) json_encode($state)), 0, 12);
    }

    public function publishedCount(): int
    {
        try {
            return (int) Cache::remember(self::COUNT_KEY, self::COUNT_SECONDS, fn (): int => $this->countPublished());
        } catch (Throwable $exception) {
            $this->logCacheFailure($exception);

            return $this->countPublished();
        }
    }

    public function forgetPublishedCount(): void
    {
        DB::afterCommit(function (): void {
            try {
                Cache::forget(self::COUNT_KEY);
            } catch (Throwable $exception) {
                $this->logCacheFailure($exception);
            }
        });
    }

    public function opensSection(): bool
    {
        return $this->enabled() && $this->publishedCount() >= self::SECTION_FROM;
    }

    public function atSectionMinimum(): bool
    {
        return $this->enabled() && $this->countPublished() === self::SECTION_FROM;
    }

    private function countPublished(): int
    {
        return Lesson::query()->forLanguage(self::LANGUAGE)->published()->count();
    }

    private function logCacheFailure(Throwable $exception): void
    {
        Log::warning('lessons.published_count.cache_failed', ['exception' => $exception::class]);
    }

    /**
     * @param  Builder<Lesson>  $query
     * @return list<LessonCard>
     */
    private function cards(Builder $query): array
    {
        return $query
            ->forLanguage(self::LANGUAGE)
            ->select(['id', 'slug', 'title', 'summary', 'grade_id', 'subject_id', 'quarter', 'position', 'minutes', 'slides_count', 'status', 'published_at'])
            ->selectRaw("JSON_EXTRACT(document, '$.art') AS art, JSON_EXTRACT(document, '$.slides[0].art') AS cover")
            ->with(['grade:id,number', 'subject:id,code,name'])
            ->get()
            ->map(fn (Lesson $lesson): LessonCard => LessonCard::from(
                $lesson,
                json_decode((string) $lesson->getAttribute('art'), true),
                trim((string) $lesson->getAttribute('cover'), '"'),
            ))
            ->sort(fn (LessonCard $first, LessonCard $second): int => $first->order() <=> $second->order())
            ->values()
            ->all();
    }
}
