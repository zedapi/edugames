<?php

namespace App\Exceptions;

use RuntimeException;

class LiveBroadcastRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('live_broadcast_refused:'.$reason);
    }
}
