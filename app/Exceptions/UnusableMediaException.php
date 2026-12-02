<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A stored upload the CDN will never serve. It travels from the claim to the caller that knows
 * which slot named it, so the refusal reaches that slot's own field instead of a generic one.
 */
class UnusableMediaException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?string $reference = null,
    ) {
        parent::__construct('media_unusable_'.$reason);
    }
}
