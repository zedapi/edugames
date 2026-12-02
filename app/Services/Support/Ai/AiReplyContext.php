<?php

namespace App\Services\Support\Ai;

final readonly class AiReplyContext
{
    public function __construct(
        public bool $eligible,
        public ?string $ineligibleReason = null,
    ) {}

    public static function ineligible(string $reason): self
    {
        return new self(false, $reason);
    }

    public static function eligible(): self
    {
        return new self(true);
    }
}
