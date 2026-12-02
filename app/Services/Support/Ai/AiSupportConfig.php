<?php

namespace App\Services\Support\Ai;

final class AiSupportConfig
{
    public const RETENTION_FLOOR_DAYS = 30;

    public static function enabled(): bool
    {
        return config('ai_support.enabled') === true;
    }

    public const PROVIDER_ANTHROPIC = 'anthropic';

    public const PROVIDER_OPENAI = 'openai';

    public static function providerFor(string $model): string
    {
        return preg_match('/^(gpt-|o\d)/', $model) === 1 ? self::PROVIDER_OPENAI : self::PROVIDER_ANTHROPIC;
    }

    public static function processorName(string $model): string
    {
        return self::providerFor($model) === self::PROVIDER_OPENAI ? 'OpenAI' : 'Anthropic';
    }

    /**
     * The key of the provider that serves the primary model.
     */
    public static function apiKey(): ?string
    {
        return self::keyFor(self::primaryModel());
    }

    public static function keyFor(string $model): ?string
    {
        $key = self::providerFor($model) === self::PROVIDER_OPENAI
            ? config('ai_support.openai.key')
            : config('ai_support.api.key');

        return is_string($key) && trim($key) !== '' ? $key : null;
    }

    public static function primaryModel(): string
    {
        return (string) config('ai_support.models.primary', 'claude-sonnet-5-5');
    }

    public static function fallbackModel(): string
    {
        return (string) config('ai_support.models.fallback', 'claude-haiku-4-5');
    }

    public static function deadlineSeconds(): int
    {
        return (int) config('ai_support.deadline_seconds', 60);
    }

    public static function jobTimeoutSeconds(): int
    {
        return (int) config('ai_support.job_timeout_seconds', 75);
    }

    public static function leaseSeconds(): int
    {
        return (int) config('ai_support.lease_seconds', 85);
    }

    public static function callTimeoutSeconds(): int
    {
        return max(1, (int) config('ai_support.call_timeout_seconds', 30));
    }

    public static function connectTimeoutSeconds(): int
    {
        return max(1, (int) config('ai_support.connect_timeout_seconds', 5));
    }

    public static function queueRetryAfterSeconds(): int
    {
        $connection = (string) config('queue.default');

        return (int) config("queue.connections.{$connection}.retry_after", 90);
    }

    /**
     * deadline < job timeout < lease < retry_after, or a redelivered job could never
     * re-claim an expired lease and a stale worker could outlive its fence.
     */
    public static function timingChainIsValid(): bool
    {
        $deadline = self::deadlineSeconds();
        $jobTimeout = self::jobTimeoutSeconds();
        $lease = self::leaseSeconds();

        return $deadline > 0
            && $deadline < $jobTimeout
            && $jobTimeout < $lease
            && $lease < self::queueRetryAfterSeconds();
    }

    public static function maxTokens(): int
    {
        return max(1, (int) config('ai_support.max_tokens', 600));
    }

    public static function maxTurns(): int
    {
        return max(1, (int) config('ai_support.max_turns', 8));
    }

    public static function maxToolRounds(): int
    {
        return max(0, (int) config('ai_support.max_tool_rounds', 2));
    }

    public static function dailyUserLimit(): int
    {
        return max(0, (int) config('ai_support.daily_user_limit', 20));
    }

    public static function maxWaitSeconds(): int
    {
        return max(30, (int) config('ai_support.max_wait_seconds', 300));
    }

    /**
     * An empty, malformed or zero budget disables the AI rather than lifting the cap.
     */
    public static function dailyBudgetMicros(): int
    {
        $budget = config('ai_support.daily_budget_usd');

        if (! is_numeric($budget) || (float) $budget <= 0) {
            return 0;
        }

        return (int) round((float) $budget * 1_000_000);
    }

    public static function retentionDays(): int
    {
        $days = config('ai_support.retention_days');

        if (! is_numeric($days)) {
            return self::RETENTION_FLOOR_DAYS;
        }

        return max(self::RETENTION_FLOOR_DAYS, (int) $days);
    }

    public static function cacheTtl(): string
    {
        return config('ai_support.cache_ttl') === '5m' ? '5m' : '1h';
    }

    public static function timezone(): string
    {
        return 'Asia/Tashkent';
    }

    /**
     * @return list<int>
     */
    public static function qaUserIds(): array
    {
        return array_values(array_filter(
            array_map('intval', (array) config('ai_support.qa_user_ids', [])),
            fn (int $id): bool => $id > 0,
        ));
    }
}
