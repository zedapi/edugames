<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Auth\AuthenticatedSessionService;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

class NotifyNewDeviceSignIn
{
    public const IMPERSONATION_ATTRIBUTE = AuthenticatedSessionService::IMPERSONATION_ATTRIBUTE;

    public const FINALIZED_GUARDS = ['web', 'admin'];

    public function __construct(
        private readonly Request $request,
        private readonly AuthenticatedSessionService $sessions,
    ) {}

    public function handle(Login $event): void
    {
        $user = $event->user;

        if (! in_array($event->guard, self::FINALIZED_GUARDS, true) || ! $user instanceof User) {
            return;
        }

        if (
            $this->request->attributes->getBoolean(self::IMPERSONATION_ATTRIBUTE)
            || $this->request->attributes->getBoolean(AuthenticatedSessionService::EXPLICIT_LOGIN_ATTRIBUTE)
            || Context::get(AuthenticatedSessionService::EXPLICIT_LOGIN_CONTEXT, false) === true
        ) {
            return;
        }

        $this->sessions->restoreRememberedLogin($this->request, $user, $event->guard);
    }
}
