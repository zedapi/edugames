<?php

namespace App\Services\Media;

use App\Support\SafeFailureReason;
use RuntimeException;

final class CdnMediaException extends RuntimeException implements SafeFailureReason
{
    private function __construct(
        string $message,
        private readonly ?int $httpStatus,
    ) {
        parent::__construct($message, $httpStatus ?? 0);
    }

    public static function http(int $status): self
    {
        return new self('cdn_media_http_'.$status, $status);
    }

    public static function transport(): self
    {
        return new self('cdn_media_transport_failed', null);
    }

    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function isClientRejection(): bool
    {
        return $this->httpStatus >= 400 && $this->httpStatus < 500;
    }

    public function safeReason(): string
    {
        return $this->httpStatus === null ? 'cdn_media_transport_failed' : 'cdn_media_http_'.$this->httpStatus;
    }
}
