<?php

namespace App\Services\Speech;

use RuntimeException;

final class SpeechRefused extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $status,
        public readonly int $retryAfter = 0,
    ) {
        parent::__construct($reason);
    }
}
