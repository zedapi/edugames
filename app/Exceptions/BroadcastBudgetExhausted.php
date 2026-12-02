<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Not a failure: the day's or the minute's warm-up ceiling is spent and the job must be
 * released back to the queue with the wait the budget reported.
 */
class BroadcastBudgetExhausted extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct('broadcast_budget_exhausted');
    }
}
