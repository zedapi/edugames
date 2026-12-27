<?php

namespace App\Services\Lessons;

use App\Models\Lesson;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class LessonCatalog
{
    public const LANGUAGE = 'uz';

    private const SECTION_MINIMUM = 3;

    private const COUNT_KEY = 'lessons:published-count';

    private const COUNT_SECONDS = 600;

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

    public function opensSection(): bool
    {
        return $this->enabled() && $this->publishedCount() >= self::SECTION_MINIMUM;
    }

    public function publishedCount(): int
    {
        try {
            return (int) Cache::remember(self::COUNT_KEY, self::COUNT_SECONDS, fn (): int => $this->readPublishedCount());
        } catch (Throwable $exception) {
            $this->logCacheFailure($exception);

            return $this->readPublishedCount();
        }
    }

    public function forgetPublishedCount(): void
    {
        try {
            Cache::forget(self::COUNT_KEY);
        } catch (Throwable $exception) {
            $this->logCacheFailure($exception);
        }
    }

    private function readPublishedCount(): int
    {
        return Lesson::query()->forLanguage(self::LANGUAGE)->published()->count();
    }

    private function logCacheFailure(Throwable $exception): void
    {
        Log::warning('lessons.published_count.cache_failed', ['exception' => $exception::class]);
    }
}
