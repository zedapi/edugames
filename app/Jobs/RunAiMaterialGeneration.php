<?php

namespace App\Jobs;

use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiMaterialAttemptRunner;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class RunAiMaterialGeneration implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * Read from config, never written as a literal: the payload takes this property at
     * dispatch, so a literal would let the chain assertion pass against a stale number.
     */
    public int $timeout;

    public int $tries = 1;

    /**
     * No $retryUntil and no retryUntil(): a future value there makes the worker skip the
     * tries gate and run a re-delivery, which is a second charge for one generation.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly int $attemptId,
        public readonly array $input,
        public readonly array $context,
    ) {
        $this->timeout = AiGenerationConfig::jobTimeoutSeconds();
        $this->onConnection(AiGenerationConfig::queueConnection());
        $this->onQueue(AiGenerationConfig::queueName());
    }

    public function handle(AiMaterialAttemptRunner $runner): void
    {
        $runner->run($this->attemptId, $this->input, $this->context);
    }

    public function failed(?Throwable $exception): void
    {
        app(AiMaterialAttemptRunner::class)->failedJob($this->attemptId);
    }
}
