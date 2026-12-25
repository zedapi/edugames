<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use RuntimeException;
use Throwable;

class AnalyticsGoals
{
    public const REGISTER_COMPLETE = 'register_complete';

    public const CHECKOUT_PAID = 'checkout_paid';

    private const KEY = 'analytics.goals';

    private const PENDING_INTENTS_KEY = 'analytics.checkout_paid_pending';

    private const COUNTED_INTENT_DAYS = 30;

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

    public static function queueCheckoutPaid(string $intentPublicId): void
    {
        if ($intentPublicId === '') {
            return;
        }

        if (CredentialPages::requestCarriesCredential()) {
            return;
        }

        if (self::intentCounted($intentPublicId)) {
            return;
        }

        Session::flash(
            self::PENDING_INTENTS_KEY,
            array_values(array_unique([...self::pendingIntents(), $intentPublicId])),
        );

        self::queue(self::CHECKOUT_PAID);
    }

    /**
     * The goal is marked counted here and not where it was queued: a request that
     * queues one may never render the partial that delivers it, and a marker written
     * ahead of delivery refuses every later request that would have delivered it.
     *
     * @return list<string>
     */
    public static function pull(): array
    {
        $goals = self::read();

        Session::forget(self::KEY);

        if (in_array(self::CHECKOUT_PAID, $goals, true)) {
            self::markIntentsCounted(self::pendingIntents());
        }

        Session::forget(self::PENDING_INTENTS_KEY);

        return $goals;
    }

    /**
     * The marker outlives the session the purchase was made in, so reopening a paid
     * intent from a new browser does not count it again. A store that cannot answer
     * reads as uncounted, so a standing fault counts the goal on every open rather
     * than failing the billing page; the fault is reported so that it is visible.
     */
    private static function intentCounted(string $intentPublicId): bool
    {
        try {
            return Cache::has(self::intentKey($intentPublicId));
        } catch (Throwable $exception) {
            self::reportFault('read', $exception);

            return false;
        }
    }

    /** @param list<string> $intentPublicIds */
    private static function markIntentsCounted(array $intentPublicIds): void
    {
        try {
            foreach ($intentPublicIds as $intentPublicId) {
                Cache::put(
                    self::intentKey($intentPublicId),
                    true,
                    now()->addDays(self::COUNTED_INTENT_DAYS),
                );
            }
        } catch (Throwable $exception) {
            self::reportFault('write', $exception);

            return;
        }
    }

    /**
     * A throw from inside a catch is not caught by the same try, and the stack channel
     * rethrows when its target cannot be written, so an unguarded report() would 500 the
     * billing page on the very fault the catch exists to absorb.
     */
    private static function reportFault(string $step, Throwable $exception): void
    {
        try {
            report(new RuntimeException('analytics.checkout_paid_marker_'.$step.'_failed: '.$exception::class));
        } catch (Throwable) {
            return;
        }
    }

    private static function intentKey(string $intentPublicId): string
    {
        return 'analytics:checkout_paid:'.$intentPublicId;
    }

    /** @return list<string> */
    private static function pendingIntents(): array
    {
        $pending = Session::get(self::PENDING_INTENTS_KEY, []);

        if (! is_array($pending)) {
            return [];
        }

        return array_values(array_filter(
            $pending,
            static fn ($intentPublicId): bool => is_string($intentPublicId) && $intentPublicId !== '',
        ));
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
