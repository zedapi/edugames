<?php

namespace App\Services\Materials;

use App\Models\AiMaterialAttempt;

final class AiGenerationConfig
{
    public static function queueConnection(): string
    {
        return (string) config('ai_generation.queue.connection', 'ai-generation');
    }

    public static function queueName(): string
    {
        return (string) config('ai_generation.queue.name', 'ai-generation');
    }

    public static function deadlineSeconds(string $kind): int
    {
        [$key, $default] = match ($kind) {
            AiMaterialAttempt::KIND_TOPIC => ['ai_generation.topic_deadline_seconds', 120],
            AiMaterialAttempt::KIND_PRESENTATION => ['ai_generation.presentation_deadline_seconds', 90],
            AiMaterialAttempt::KIND_READING => ['ai_generation.reading_deadline_seconds', 45],
            default => ['ai_generation.crossword_deadline_seconds', 45],
        };

        return max(1, (int) config($key, $default));
    }

    public static function presentationRepairSeconds(): int
    {
        return max(1, (int) config('ai_generation.presentation_repair_seconds', 20));
    }

    public static function longestDeadlineSeconds(): int
    {
        return max(
            self::deadlineSeconds(AiMaterialAttempt::KIND_TOPIC),
            self::deadlineSeconds(AiMaterialAttempt::KIND_CROSSWORD),
            self::deadlineSeconds(AiMaterialAttempt::KIND_PRESENTATION),
            self::deadlineSeconds(AiMaterialAttempt::KIND_READING),
        );
    }

    public static function jobTimeoutSeconds(): int
    {
        return max(1, (int) config('ai_generation.job_timeout_seconds', 130));
    }

    public static function leaseSeconds(): int
    {
        return max(1, (int) config('ai_generation.lease_seconds', 210));
    }

    public static function maxWaitSeconds(): int
    {
        return max(1, (int) config('ai_generation.max_wait_seconds', 400));
    }

    public static function retentionDays(): int
    {
        return max(1, (int) config('ai_generation.retention_days', 90));
    }

    public static function pollIntervalMs(): int
    {
        return max(500, (int) config('ai_generation.poll_interval_ms', 3000));
    }

    public static function statusLimitPerMinute(): int
    {
        return max(1, (int) config('ai_generation.status_limit_per_minute', 180));
    }

    public static function admissionLockSeconds(): int
    {
        return max(1, (int) config('ai_generation.admission_lock_seconds', 15));
    }

    public static function admissionLockWaitSeconds(): int
    {
        return max(0, (int) config('ai_generation.admission_lock_wait_seconds', 3));
    }

    public static function queueRetryAfterSeconds(): int
    {
        $connection = self::queueConnection();

        return (int) config("queue.connections.{$connection}.retry_after", 0);
    }

    /**
     * The sync driver runs the job in the caller and never re-delivers it, so it has no
     * lease race for retry_after to guard. Every other driver must satisfy the inequality.
     */
    public static function queueRedelivers(): bool
    {
        $connection = self::queueConnection();

        return (string) config("queue.connections.{$connection}.driver") !== 'sync';
    }

    /**
     * provider deadline < job timeout < lease < queue retry_after, and lease < max_wait.
     * Without the last two a redelivered job could never re-claim an expired lease, a stale
     * worker could outlive its fence, and the sweep could fail a row still legitimately held.
     */
    public static function timingChainIsValid(): bool
    {
        $deadline = self::longestDeadlineSeconds();
        $jobTimeout = self::jobTimeoutSeconds();
        $lease = self::leaseSeconds();

        return $deadline > 0
            && $deadline < $jobTimeout
            && $jobTimeout < $lease
            && (! self::queueRedelivers() || $lease < self::queueRetryAfterSeconds())
            && $lease < self::maxWaitSeconds();
    }
}
