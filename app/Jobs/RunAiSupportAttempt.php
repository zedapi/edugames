<?php

namespace App\Jobs;

use App\Services\Support\Ai\AiSupportAttemptRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class RunAiSupportAttempt implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    // Must stay above ai_support.deadline_seconds and below ai_support.lease_seconds.
    public int $timeout = 75;

    public int $tries = 3;

    public function __construct(
        public readonly int $attemptId,
    ) {}

    public function handle(AiSupportAttemptRunner $runner): void
    {
        $runner->run($this->attemptId);
    }

    public function failed(?Throwable $exception): void
    {
        app(AiSupportAttemptRunner::class)->failedJob($this->attemptId);
    }
}
