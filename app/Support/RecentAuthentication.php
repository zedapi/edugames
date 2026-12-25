<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Freshness of the current session's proof of identity. Takeover-sensitive
 * actions consult this so a stolen or unattended live session cannot silently
 * rebind an account.
 */
final class RecentAuthentication
{
    public const SESSION_KEY = 'auth.authenticated_at';

    public static function stamp(Request $request): void
    {
        $request->session()->put(self::SESSION_KEY, now()->timestamp);
    }

    public static function recordFailure(Request $request, string $action): void
    {
        Log::warning('auth.step_up.failed', [
            'user_id' => $request->user()?->getAuthIdentifier(),
            'action' => $action,
        ]);
    }

    public static function forget(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }

    public static function isRecent(Request $request): bool
    {
        $confirmedAt = (int) $request->session()->get(self::SESSION_KEY, 0);

        if ($confirmedAt <= 0) {
            return false;
        }

        return (now()->timestamp - $confirmedAt) <= self::windowSeconds();
    }

    public static function windowSeconds(): int
    {
        return max(60, (int) config('edugames.security.recent_auth_seconds', 900));
    }

    /**
     * Google-only accounts carry a random server-generated password they never
     * chose, so they cannot satisfy a password challenge and must sign in again.
     */
    public static function canConfirmWithPassword(?object $user): bool
    {
        return $user !== null && $user->password_changed_at !== null;
    }
}
