<?php

namespace App\Support;

use Illuminate\Support\Str;

class GoogleOneTap
{
    private const SESSION_KEY = 'auth.google_one_tap_nonces';

    public static function clientId(): string
    {
        return trim((string) config('edugames.google.client_id'));
    }

    public static function context(string $context): string
    {
        $context = strtolower(trim($context));

        return in_array($context, ['signin', 'signup', 'use'], true) ? $context : 'signin';
    }

    public static function createNonce(int $ttlSeconds = 600): string
    {
        $nonces = session(self::SESSION_KEY, []);
        $now = time();

        if (! is_array($nonces)) {
            $nonces = [];
        }

        foreach ($nonces as $nonce => $expiresAt) {
            if ((int) $expiresAt <= $now) {
                unset($nonces[$nonce]);
            }
        }

        if (count($nonces) > 50) {
            $nonces = array_slice($nonces, -50, null, true);
        }

        do {
            $nonce = Str::random(32);
        } while (array_key_exists($nonce, $nonces));

        $nonces[$nonce] = $now + max(60, $ttlSeconds);
        session([self::SESSION_KEY => $nonces]);

        return $nonce;
    }

    public static function consumeNonce(string $nonce): bool
    {
        $nonce = trim($nonce);
        $nonces = session(self::SESSION_KEY, []);

        if ($nonce === '' || ! is_array($nonces)) {
            return false;
        }

        $expiresAt = (int) ($nonces[$nonce] ?? 0);
        unset($nonces[$nonce]);
        session([self::SESSION_KEY => $nonces]);

        return $expiresAt >= time();
    }
}
