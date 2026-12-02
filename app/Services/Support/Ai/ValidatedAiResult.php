<?php

namespace App\Services\Support\Ai;

final readonly class ValidatedAiResult
{
    /**
     * @param  list<string>  $links
     * @param  list<array{type: string, value: string, unit: string, source_id: string}>  $claims
     * @param  array<string, int|string|null>  $diagnostics
     */
    public function __construct(
        public ?string $errorCode,
        public string $action = 'escalate',
        public string $intent = 'unknown',
        public string $risk = 'high',
        public string $answer = '',
        public array $links = [],
        public array $claims = [],
        public ?string $escalationReason = null,
        public ?string $staffSummary = null,
        public array $diagnostics = [],
    ) {}

    /**
     * @param  array<string, int|string|null>  $diagnostics
     */
    public static function rejected(string $errorCode, array $diagnostics = []): self
    {
        return new self($errorCode, diagnostics: $diagnostics);
    }

    public function isValid(): bool
    {
        return $this->errorCode === null;
    }
}
