<?php

namespace App\Services\Materials;

use App\Models\AiMaterialAttempt;

final class AiGenerationAdmissionResult
{
    /**
     * @param  array<string, mixed>|null  $usage
     */
    private function __construct(
        public readonly ?AiMaterialAttempt $attempt,
        public readonly ?array $usage,
        public readonly ?string $message,
        public readonly int $status,
    ) {}

    /**
     * @param  array<string, mixed>  $usage
     */
    public static function accepted(AiMaterialAttempt $attempt, array $usage): self
    {
        return new self($attempt, $usage, null, 202);
    }

    public static function refused(string $message, int $status): self
    {
        return new self(null, null, $message, $status);
    }

    public function wasRefused(): bool
    {
        return $this->attempt === null;
    }
}
