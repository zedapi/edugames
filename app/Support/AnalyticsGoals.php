<?php

namespace App\Support;

use Illuminate\Support\Facades\Session;

class AnalyticsGoals
{
    public const REGISTER_COMPLETE = 'register_complete';

    public const CHECKOUT_PAID = 'checkout_paid';

    private const KEY = 'analytics.goals';

    private const ALLOWED = [
        self::REGISTER_COMPLETE,
        self::CHECKOUT_PAID,
    ];

    public static function queue(string $goal): void
    {
        if (! in_array($goal, self::ALLOWED, true)) {
            return;
        }

        $queued = array_values(array_unique([...self::read(), $goal]));

        Session::flash(self::KEY, $queued);
    }

    /** @return list<string> */
    public static function pull(): array
    {
        $goals = self::read();

        Session::forget(self::KEY);

        return $goals;
    }

    /** @return list<string> */
    private static function read(): array
    {
        $queued = Session::get(self::KEY, []);

        if (! is_array($queued)) {
            return [];
        }

        return array_values(array_filter(
            $queued,
            static fn ($goal): bool => is_string($goal) && in_array($goal, self::ALLOWED, true),
        ));
    }
}
