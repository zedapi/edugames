<?php

namespace App\Services\Home;

use App\Support\SafeFailureReason;
use RuntimeException;

class HomeCardStoreUnavailable extends RuntimeException implements SafeFailureReason
{
    public function safeReason(): string
    {
        return $this->getMessage();
    }
}
