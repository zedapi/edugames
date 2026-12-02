<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserDevice;
use App\Services\Audit\UserAuditLogService;
use App\Support\RecentAuthentication;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuthenticatedSessionService
{
    public const EXPLICIT_LOGIN_ATTRIBUTE = 'auth.explicit_login';

    public const IMPERSONATION_ATTRIBUTE = 'auth.impersonation';

    public const EXPLICIT_LOGIN_CONTEXT = 'auth.explicit_login_in_progress';

    public function __construct(
        private readonly DeviceSessionService $devices,
        private readonly AuthEventLogger $events,
        private readonly KnownDeviceSignInService $knownDevices,
        private readonly RememberCookieLifetime $rememberCookies,
        private readonly UserAuditLogService $audit,
        private readonly PlaceholderEmailReminderService $placeholderEmails,
    ) {}

    /**
     * The only path that ends a signed-in session. A caller that reports a sign-out
     * without running this leaves the remember cookie able to re-authenticate.
     */
    public function signOut(Request $request): void
    {
        $user = $request->user();

        if ($user instanceof User) {
            $this->audit->recordAction($user, 'auth.logout', $request);
        }

        $this->devices->revokeCurrentSession($request, $user instanceof User ? $user : null);

        Auth::logout();

        $session = $request->hasSession() ? $request->session() : null;

        if ($session !== null) {
            $session->invalidate();
            $session->regenerateToken();
        }
    }

    public function login(
        Request $request,
        User $user,
        bool $remember,
        string $authMethod,
        bool $initialRegistration = false,
        ?string $loginIdentifier = null,
    ): ?UserDevice {
        $containerRequest = request();
        $request->attributes->set(self::EXPLICIT_LOGIN_ATTRIBUTE, true);
        $containerRequest->attributes->set(self::EXPLICIT_LOGIN_ATTRIBUTE, true);
        Context::add(self::EXPLICIT_LOGIN_CONTEXT, true);

        try {
            $guard = Auth::guard('web');

            if ($guard instanceof SessionGuard) {
                $guard->setRememberDuration($this->rememberDurationMinutes());
            }

            $guard->login($user, $remember);

            if ($remember && $guard instanceof SessionGuard && ! $this->rememberCookies->issue(
                $guard,
                $user,
                $this->rememberDurationMinutes(),
            )) {
                Log::warning('auth.remember_lifetime_marker_failed', [
                    'user_id' => $user->getKey(),
                ]);
            }

            $request->session()->regenerate();
            AdminImpersonationService::forgetSessionState($request);
        } finally {
            $request->attributes->remove(self::EXPLICIT_LOGIN_ATTRIBUTE);
            $containerRequest->attributes->remove(self::EXPLICIT_LOGIN_ATTRIBUTE);
            Context::forget(self::EXPLICIT_LOGIN_CONTEXT);
        }

        RecentAuthentication::stamp($request);

        return $this->finalize(
            $request,
            $user,
            $authMethod,
            $initialRegistration,
            $loginIdentifier,
        );
    }

    public function restoreRememberedLogin(Request $request, User $user, string $guard = 'web'): ?UserDevice
    {
        return $this->finalize($request, $user, 'remember_cookie', guard: $guard);
    }

    public function finalizePanelLogin(Request $request, User $user, ?string $loginIdentifier = null): ?UserDevice
    {
        return $this->finalize($request, $user, 'admin_panel', loginIdentifier: $loginIdentifier);
    }

    private function finalize(
        Request $request,
        User $user,
        string $authMethod,
        bool $initialRegistration = false,
        ?string $loginIdentifier = null,
        string $guard = 'web',
    ): ?UserDevice {
        if ($request->attributes->getBoolean(self::IMPERSONATION_ATTRIBUTE)) {
            return null;
        }

        $session = null;

        try {
            $this->devices->clearRevokedFingerprintForCurrentRequest($request, $user);
            $session = $this->devices->syncCurrentSession($request, $user, true, now());
        } catch (Throwable $exception) {
            Log::warning('auth.session_projection_failed', [
                'user_id' => $user->getKey(),
                'auth_method' => $authMethod,
                'exception' => $exception::class,
            ]);
        }

        if (! $this->claimRememberedRestore($request, $authMethod, $guard)) {
            return $session;
        }

        $user->forceFill(['last_login_at' => now()])->save();

        $this->events->loginAttempt(
            $request,
            $user,
            $loginIdentifier ?? $user->email,
            true,
            authMethod: $authMethod,
            userDevice: $session,
        );

        $this->placeholderEmails->remindOnce($user);

        if (! $session instanceof UserDevice) {
            return null;
        }

        try {
            $this->knownDevices->review($request, $user, $session, $initialRegistration, $authMethod);
        } catch (Throwable $exception) {
            Log::warning('auth.known_device_review_failed', [
                'user_id' => $user->getKey(),
                'user_device_id' => $session->getKey(),
                'exception' => $exception::class,
            ]);
        }

        return $session;
    }

    private function claimRememberedRestore(Request $request, string $authMethod, string $guardName): bool
    {
        if ($authMethod !== 'remember_cookie') {
            return true;
        }

        $guard = Auth::guard($guardName);
        $fingerprint = $guard instanceof SessionGuard
            ? $this->rememberCookies->requestFingerprint($request, $guard)
            : null;

        if ($fingerprint === null) {
            return true;
        }

        try {
            return Cache::add('auth:remember-restore:'.$fingerprint, true, now()->addMinute());
        } catch (Throwable $exception) {
            Log::warning('auth.remember_restore_claim_failed', [
                'user_id' => $request->user()?->getAuthIdentifier(),
                'exception' => $exception::class,
            ]);

            return true;
        }
    }

    private function rememberDurationMinutes(): int
    {
        $days = max(1, (int) config('edugames.security.remember_me_days', 30));

        return $days * 24 * 60;
    }
}
