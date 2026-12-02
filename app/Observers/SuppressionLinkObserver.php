<?php

namespace App\Observers;

use App\Models\User;
use App\Services\Notifications\EmailAudienceResolver;

/**
 * The suppression list is keyed on the address. `email_suppressions.user_id` is only a
 * projection of "which account currently holds this address", kept here so the bulk
 * audience query can exclude without hashing in SQL.
 *
 * It lives on the model rather than on the profile e-mail-change controller because the
 * address is written from several paths — the verified change, a Google rebind, an admin
 * edit, registration — and a projection maintained on one of them drifts on the rest.
 */
class SuppressionLinkObserver
{
    public function __construct(
        private readonly EmailAudienceResolver $audience,
    ) {}

    public function created(User $user): void
    {
        $this->audience->relinkSuppressions($user);
    }

    public function updated(User $user): void
    {
        if (! $user->wasChanged('email')) {
            return;
        }

        $this->audience->relinkSuppressions($user, (string) $user->getOriginal('email'));
    }
}
