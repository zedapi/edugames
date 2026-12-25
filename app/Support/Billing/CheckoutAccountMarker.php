<?php

namespace App\Support\Billing;

use App\Models\User;

final class CheckoutAccountMarker
{
    public const FIELD = 'account_marker';

    public static function for(User $user): string
    {
        return hash_hmac('sha256', 'checkout-account|'.$user->getKey(), (string) config('app.key'));
    }

    public static function matches(User $user, mixed $marker): bool
    {
        return is_string($marker) && hash_equals(self::for($user), $marker);
    }
}
