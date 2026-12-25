<?php

namespace App\Support;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SchedulerHeartbeat
{
    public const CACHE_KEY = 'scheduler:last-finished-at';

    public function handle(CommandFinished $event): void
    {
        if ($event->command !== 'schedule:run' || $event->exitCode !== 0) {
            return;
        }

        try {
            Cache::forever(self::CACHE_KEY, now()->getTimestamp());
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function ageSeconds(): ?int
    {
        $finishedAt = Cache::get(self::CACHE_KEY);

        return is_numeric($finishedAt) ? max(0, now()->getTimestamp() - (int) $finishedAt) : null;
    }
}
