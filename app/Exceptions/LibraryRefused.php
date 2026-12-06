<?php

namespace App\Exceptions;

use App\Support\SafeFailureReason;
use RuntimeException;

/**
 * A library write the application itself refused. The message is one of the module's own
 * closed set of codes, never text that came back from the CDN, so it is safe to show an
 * operator. It extends RuntimeException so every caller that already catches that keeps
 * working, and carries the code through SafeFailureReason so a bulk importer can print it
 * without reaching for the raw message.
 */
class LibraryRefused extends RuntimeException implements SafeFailureReason
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function safeReason(): string
    {
        return $this->reason;
    }
}
