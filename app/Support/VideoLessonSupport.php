<?php

namespace App\Support;

use App\Models\VideoLesson;

final class VideoLessonSupport
{
    public static function hasPublished(?string $locale = null): bool
    {
        $locale ??= app()->getLocale();
        $key = 'video_lessons.has_published.'.$locale;
        $attributes = request()->attributes;

        if (! $attributes->has($key)) {
            $attributes->set($key, DatabaseReadiness::tables(['video_lessons'])
                && VideoLesson::query()->forLocale($locale)->published()->exists());
        }

        return $attributes->get($key);
    }
}
