<?php

namespace App\Services\Support\Ai;

final readonly class ProviderResult
{
    public const ERROR_TIMEOUT = 'provider_timeout';

    public const ERROR_5XX = 'provider_5xx';

    public const ERROR_429 = 'provider_429';

    public const ERROR_OVERLOADED = 'provider_overloaded';

    public const ERROR_4XX = 'provider_4xx';

    /**
     * @param  list<array<string, mixed>>  $content
     */
    public function __construct(
        public string $model,
        public ?int $httpStatus,
        public ?string $stopReason,
        public array $content,
        public ?ProviderUsage $usage,
        public ?string $errorCode,
        public int $latencyMs,
        public ?string $refusalCategory = null,
    ) {}

    public function failed(): bool
    {
        return $this->errorCode !== null;
    }

    public function retryable(): bool
    {
        return in_array($this->errorCode, [self::ERROR_TIMEOUT, self::ERROR_5XX, self::ERROR_429, self::ERROR_OVERLOADED], true);
    }
}
