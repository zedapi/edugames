<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Support\SafeExternalFailure;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Log;
use Throwable;

class EnsureFreeSubscription
{
    public function __construct(
        private readonly FreeSubscriptionService $freeSubscriptions,
    ) {}

    public function handle(Login $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }

        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        try {
            $this->freeSubscriptions->ensure($user);
        } catch (Throwable $exception) {
            // Free-tier provisioning must never block a login.
            Log::warning('Free subscription provisioning failed at login.', [
                'user_id' => $user->getKey(),
                ...SafeExternalFailure::context($exception),
            ]);
        }
    }
}
