<?php

namespace App\Services\Geoip;

use App\Support\SafeFailureReason;
use RuntimeException;
use Throwable;

final class GeoipUpdateException extends RuntimeException implements SafeFailureReason
{
    public function __construct(
        string $message,
        private readonly string $reason,
        int $httpStatus = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    public function safeReason(): string
    {
        return $this->reason;
    }
}
