<?php

namespace App\Services\Auth;

use App\Models\LoginEvent;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Audit\UserAuditLogService;
use Illuminate\Http\Request;
use Throwable;

class AuthEventLogger
{
    public function __construct(
        private readonly DailyAnalyticsService $analytics,
        private readonly UserAuditLogService $userAudit,
        private readonly DeviceSessionService $devices,
        private readonly IpLocationService $locations,
    ) {}

    public function loginAttempt(
        Request $request,
        ?User $user,
        ?string $loginIdentifier,
        bool $successful,
        ?string $failureReason = null,
        ?string $authMethod = null,
        ?UserDevice $userDevice = null,
    ): void {
        try {
            $ipHash = $request->ip() ? hash('sha256', $request->ip()) : null;
            $userAgent = trim((string) $request->userAgent());
            $userAgentHash = $userAgent !== '' ? hash('sha256', $userAgent) : null;
            $loginIdentifier = strtolower(trim((string) $loginIdentifier));

            LoginEvent::create([
                'user_id' => $user?->id,
                'email' => null,
                'login_identifier_hash' => $loginIdentifier !== ''
                    ? hash('sha256', $loginIdentifier)
                    : null,
                'ip_hash' => $ipHash,
                'user_agent_hash' => $userAgentHash,
                'device_label' => $this->deviceLabel($userAgent),
                'location_label' => $this->locationLabel((string) $request->ip()),
                'successful' => $successful,
                'auth_method' => $authMethod,
                'user_device_id' => $userDevice?->getKey(),
                'failure_reason' => $failureReason,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        $this->analytics->recordUserEvent(
            $successful
                ? DailyAnalyticsService::EVENT_LOGIN_SUCCESS
                : DailyAnalyticsService::EVENT_LOGIN_FAILURE,
            $user,
            $failureReason,
        );

        if ($user instanceof User) {
            $this->userAudit->recordAuth(
                $user,
                $this->auditAction($successful, $authMethod),
                $request,
                [
                    'result' => $successful ? 'success' : 'failure',
                    'failure_reason' => $failureReason,
                    'auth_method' => $authMethod,
                    'user_device_id' => $userDevice?->getKey(),
                ],
            );
        }
    }

    /**
     * A cookie-restored session is not an interactive sign-in: it is finalized on
     * whatever request happened to carry the cookie, so it must not read as one.
     */
    private function auditAction(bool $successful, ?string $authMethod): string
    {
        if (! $successful) {
            return 'auth.login.failure';
        }

        return match ($authMethod) {
            'remember_cookie' => 'auth.session.restored',
            'registration' => 'auth.registration.completed',
            default => 'auth.login.success',
        };
    }

    /**
     * Persist only the derived browser/platform string. Locale-dependent
     * fallbacks stay out of the row so the history renders in the reader's
     * language, and the raw user agent is never stored.
     */
    private function deviceLabel(string $userAgent): ?string
    {
        if ($userAgent === '') {
            return null;
        }

        $label = trim($this->devices->deviceNameForUserAgent($userAgent));

        return $label !== '' && $label !== __('profile.unknown_device') ? $label : null;
    }

    private function locationLabel(string $ipAddress): ?string
    {
        $details = $this->locations->details($ipAddress);

        if (($details['is_public'] ?? false) !== true) {
            return null;
        }

        $label = trim((string) ($details['label'] ?? ''));

        return $label !== '' ? $label : null;
    }
}
