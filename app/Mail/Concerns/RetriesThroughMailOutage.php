<?php

namespace App\Mail\Concerns;

trait RetriesThroughMailOutage
{
    public int $tries = 6;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 10800];
    }
}
