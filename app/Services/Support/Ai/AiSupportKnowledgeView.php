<?php

namespace App\Services\Support\Ai;

final readonly class AiSupportKnowledgeView
{
    /**
     * @param  array<string, list<string>>  $registry
     */
    public function __construct(
        public string $version,
        public string $text,
        public array $registry,
    ) {}
}
