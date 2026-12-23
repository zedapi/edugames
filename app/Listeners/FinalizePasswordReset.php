<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Audit\UserAuditLogService;
use App\Services\Auth\AuthCodeService;
use App\Services\Auth\DeviceSessionService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;

/**
 * The admin panel resets a password through Filament, which only writes the
 * hash and a fresh remember token. Everything the web reset flow does around
 * it — the password_changed_at stamp, revoking every live session and the audit
 * entry — has to happen here or a panel reset silently leaves stolen sessions
 * alive and the account still reading as "no password ever set".
 */
class FinalizePasswordReset
{
    public function __construct(
        private readonly DeviceSessionService $devices,
        private readonly UserAuditLogService $audit,
        private readonly Request $request,
        private readonly AuthCodeService $codes,
    ) {}

    public function handle(PasswordReset $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        $promoted = $user->email_verified_at === null;

        $user->forceFill([
            'password_changed_at' => now(),
            'email_verified_at' => $user->email_verified_at ?: now(),
        ])->save();

        $this->devices->revokeAllSessionsForUser($user);
        $this->codes->voidRecovery($user);

        if ($promoted) {
            $this->codes->voidEmailVerification($user);
        }

        $this->audit->recordAction($user, 'auth.password.changed', $this->request, [
            'flow' => 'panel_reset_link',
        ]);
    }
}
