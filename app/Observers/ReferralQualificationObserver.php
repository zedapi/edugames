<?php

namespace App\Observers;

use App\Models\User;
use App\Services\Referrals\ReferralService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/**
 * Qualification hangs off the model, not off the verify-email controller, because
 * `email_verified_at` is written from six paths — the verification code, a Google sign-in, a
 * Google rebind, a password reset, an admin edit and a profile e-mail change — and a reward
 * granted on one of them is a reward the other five silently skip.
 *
 * `ShouldHandleEventsAfterCommit` keeps the reward write outside the caller's transaction: a
 * referral failure must never roll back the verification that triggered it.
 */
class ReferralQualificationObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(
        private readonly ReferralService $referrals,
    ) {}

    public function updated(User $user): void
    {
        if ($user->wasChanged('is_ban')) {
            $this->referrals->syncBanState($user, (bool) $user->is_ban);
        }

        if (! $user->wasChanged('email_verified_at')) {
            return;
        }

        if ($user->getOriginal('email_verified_at') !== null || $user->email_verified_at === null) {
            return;
        }

        $this->referrals->qualify($user);
    }
}
