<?php

namespace App\Services\Support\Ai;

final readonly class RedactionResult
{
    public function __construct(
        public bool $blocked,
        public ?string $reason,
        public string $text,
    ) {}
}
