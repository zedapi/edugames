<?php

namespace App\Services\Lessons;

use App\Models\Lesson;
use App\Models\User;
use Throwable;

class LessonAccess
{
    public const FEATURE_KEY = 'lesson';

    private const OPEN_DEFAULT = 4;

    private const OPEN_MAX = 8;

    public function hasFull(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        try {
            return $user->can('manage-lessons') || $this->planCarriesLessons($user);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    public function openSlides(): int
    {
        $open = config('edugames.lessons.open_slides');

        return is_int($open) && $open >= 1 ? min($open, self::OPEN_MAX) : self::OPEN_DEFAULT;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function slides(?User $user, Lesson $lesson): array
    {
        $slides = array_values((array) ($lesson->document['slides'] ?? []));

        return $this->hasFull($user) ? $slides : array_slice($slides, 0, $this->openSlides());
    }

    private function planCarriesLessons(User $user): bool
    {
        $user->loadMissing('activeSubscription.plan.features');

        return (bool) $user->activeSubscription?->plan?->features
            ->contains(fn ($feature): bool => $feature->feature_key === self::FEATURE_KEY
                && ((bool) $feature->unlimited || (int) $feature->limit_value > 0));
    }
}
