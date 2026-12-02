<?php

namespace App\Exceptions\Billing;

use RuntimeException;

/**
 * Thrown when a promo code's usage limit (global max_uses or per-user limit) is
 * exceeded at redemption time, after being re-validated atomically under a row lock.
 */
class PromoLimitReachedException extends RuntimeException
{
    public function __construct(public readonly string $reason = 'promo_limit')
    {
        parent::__construct('Promo code usage limit reached: '.$reason);
    }

    public static function global(): self
    {
        return new self('promo_limit');
    }

    public static function perUser(): self
    {
        return new self('promo_user_limit');
    }
}
