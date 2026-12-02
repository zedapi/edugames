<?php

namespace App\Exceptions;

use App\Models\User;
use RuntimeException;

class GoogleIdentityMismatchException extends RuntimeException
{
    public function __construct(public readonly User $user)
    {
        parent::__construct('google_identity_mismatch');
    }
}
