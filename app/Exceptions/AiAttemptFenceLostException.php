<?php

namespace App\Exceptions;

use RuntimeException;

class AiAttemptFenceLostException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('attempt_fence_lost');
    }
}
