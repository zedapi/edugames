<?php

namespace App\Exceptions\Billing;

use RuntimeException;

class UpgradeCreditChangedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The payment behind the upgrade credit is no longer the current one.');
    }
}
