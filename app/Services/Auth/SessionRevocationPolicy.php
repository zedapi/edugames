<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Support\RecentAuthentication;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Freshness gate for ending other people's sessions, mirroring Telegram's
 * FRESH_RESET_AUTHORISATION_FORBIDDEN rule: whoever just signed in cannot
 * immediately lock the real owner out of their older sessions. The clock is
 * the current session's own age, so trusting the browser profile earlier does
 * not shorten it.
 */
class SessionRevocationPolicy
{
    public function __construct(
        private readonly DeviceSessionService $devices,
    ) {}

    public function allowsRevokingOtherSessions(Request $request, User $user): bool
    {
        return $this->availableAt($request, $user) === null;
    }

    /**
     * When the current session becomes allowed to end other sessions, or null
     * when it already is.
     */
    public function availableAt(Request $request, User $user): ?Carbon
    {
        // A password or Google re-authentication is the stronger proof. Do not
        // make the owner wait out the anti-takeover delay after that proof.
        if (RecentAuthentication::isRecent($request)) {
            return null;
        }

        $hours = $this->freshnessHours();

        if ($hours <= 0) {
            return null;
        }

        $signedInAt = $this->devices->currentDeviceForRequest($request, $user)?->signed_in_at;

        // No recorded sign-in time means the session predates sign-in tracking
        // or its projection failed; blocking there would strand the owner
        // instead of an attacker, who always has a stamped sign-in time.
        if (! $signedInAt instanceof Carbon) {
            return null;
        }

        $availableAt = $signedInAt->copy()->addHours($hours);

        return $availableAt->isFuture() ? $availableAt : null;
    }

    public function freshnessHours(): int
    {
        return max(0, (int) config('edugames.security.session_revocation_freshness_hours', 24));
    }
}
