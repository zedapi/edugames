<?php

namespace App\Services\Speech;

final class SpeechRetention
{
    public const FLOOR_DAYS = 30;

    public static function days(): int
    {
        $days = config('speech.retention_days');

        if (! is_numeric($days)) {
            return self::FLOOR_DAYS;
        }

        return max(self::FLOOR_DAYS, (int) $days);
    }
}
