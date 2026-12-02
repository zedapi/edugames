<?php

namespace App\Support;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cookie;

/**
 * The one durable guest identity in this application. A session id is renewable, so a
 * client that stores nothing gets a fresh identity on every request and any counter,
 * bucket or de-duplication key built on it bounds nothing.
 */
class GuestBinding
{
    public const COOKIE = 'free_games_guest';

    private const SESSION_KEY = 'free_games.session_binding';

    public static function hash(Session $session): string
    {
        $binding = self::readBinding($session);

        if ($binding === null) {
            $binding = bin2hex(random_bytes(24));
        }

        if ((string) $session->get(self::SESSION_KEY, '') !== $binding) {
            $session->put(self::SESSION_KEY, $binding);
        }

        Cookie::queue(Cookie::forever(self::COOKIE, $binding));

        return sha1($binding);
    }

    /**
     * Mint the binding once and never re-issue it: re-queueing the cookie on every
     * response resets its lifetime and, on a client that already carries one, would
     * replace a binding the free-game leaderboard still points at.
     */
    public static function ensureIssued(Session $session, int $lifetimeMinutes): string
    {
        $binding = self::readBinding($session);

        if ($binding !== null) {
            return sha1($binding);
        }

        $binding = bin2hex(random_bytes(24));
        $session->put(self::SESSION_KEY, $binding);

        Cookie::queue(
            self::COOKIE,
            $binding,
            max(1, $lifetimeMinutes),
            null,
            null,
            null,
            true,
            false,
            'Lax',
        );

        return sha1($binding);
    }

    /**
     * The read-only half. A limiter must never mint a binding: minting one per request
     * hands every request its own bucket, which is the failure the durable cookie exists
     * to prevent.
     */
    public static function existingHash(?Session $session): ?string
    {
        $binding = $session === null ? null : self::readBinding($session);

        return $binding === null ? null : sha1($binding);
    }

    private static function readBinding(Session $session): ?string
    {
        $binding = (string) Cookie::get(self::COOKIE, '');

        if (! self::isUsable($binding)) {
            $binding = (string) $session->get(self::SESSION_KEY, '');
        }

        return self::isUsable($binding) ? $binding : null;
    }

    private static function isUsable(string $binding): bool
    {
        return strlen($binding) >= 24 && preg_match('/^[a-f0-9]{24,128}$/', $binding) === 1;
    }
}
