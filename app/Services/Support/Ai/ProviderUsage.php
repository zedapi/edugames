<?php

namespace App\Services\Support\Ai;

final readonly class ProviderUsage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWrite5mTokens = 0,
        public int $cacheWrite1hTokens = 0,
        public bool $estimated = false,
    ) {}

    /**
     * @param  array<string, mixed>|null  $usage
     */
    public static function fromResponse(?array $usage): ?self
    {
        if (! is_array($usage)) {
            return null;
        }

        $creation = is_array($usage['cache_creation'] ?? null) ? $usage['cache_creation'] : [];
        $write5m = (int) ($creation['ephemeral_5m_input_tokens'] ?? 0);
        $write1h = (int) ($creation['ephemeral_1h_input_tokens'] ?? 0);
        $writeTotal = (int) ($usage['cache_creation_input_tokens'] ?? 0);

        if ($write5m + $write1h < $writeTotal) {
            $write1h += $writeTotal - $write5m - $write1h;
        }

        return new self(
            inputTokens: max(0, (int) ($usage['input_tokens'] ?? 0)),
            outputTokens: max(0, (int) ($usage['output_tokens'] ?? 0)),
            cacheReadTokens: max(0, (int) ($usage['cache_read_input_tokens'] ?? 0)),
            cacheWrite5mTokens: max(0, $write5m),
            cacheWrite1hTokens: max(0, $write1h),
        );
    }

    /**
     * A call that timed out returns no usage; it is charged as a full cold write of
     * the prompt plus the whole output allowance so the breaker never under-counts.
     */
    public static function conservativeEstimate(int $promptTokens, int $maxTokens): self
    {
        return new self(
            outputTokens: max(0, $maxTokens),
            cacheWrite1hTokens: max(0, $promptTokens),
            estimated: true,
        );
    }
}
