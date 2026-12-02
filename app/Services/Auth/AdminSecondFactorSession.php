<?php

namespace App\Services\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;

class AdminSecondFactorSession
{
    public const SESSION_KEY = 'admin_panel.second_factor';

    public function isRequired(): bool
    {
        return (bool) config('admin.second_factor.email_enabled', true);
    }

    public function markPassed(Session $session, Authenticatable $user): void
    {
        $session->put(self::SESSION_KEY, [
            'user_id' => (string) $user->getAuthIdentifier(),
            'passed_at' => now()->timestamp,
        ]);
    }

    public function passedFor(Session $session, Authenticatable $user): bool
    {
        $marker = $session->get(self::SESSION_KEY);

        return is_array($marker)
            && is_string($marker['user_id'] ?? null)
            && hash_equals($marker['user_id'], (string) $user->getAuthIdentifier());
    }

    public function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }
}
