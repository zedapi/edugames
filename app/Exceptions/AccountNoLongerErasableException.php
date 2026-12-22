<?php

namespace App\Exceptions;

use RuntimeException;

class AccountNoLongerErasableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The account left the closed window between its selection and the erasure.');
    }
}
