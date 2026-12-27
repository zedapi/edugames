<?php

namespace App\Services\Lessons;

use App\Models\Lesson;
use App\Models\User;

class LessonCatalog
{
    public const LANGUAGE = 'uz';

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
}
