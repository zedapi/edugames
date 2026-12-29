<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\CheckUsernameAvailabilityRequest;
use App\Http\Requests\Profile\DeleteAccountRequest;
use App\Http\Requests\Profile\RequestEmailChangeRequest;
use App\Http\Requests\Profile\UpdateCountryRequest;
use App\Http\Requests\Profile\UpdateLocaleRequest;
use App\Http\Requests\Profile\UpdatePasswordRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Requests\Profile\VerifyEmailChangeRequest;
use App\Jobs\CheckEmailDomainJob;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Audit\UserAuditLogService;
use App\Services\Auth\AuthCodeService;
use App\Services\Auth\DeviceSessionService;
use App\Services\Auth\PlaceholderEmailReminderService;
use App\Services\Auth\UserAuthService;
use App\Services\Auth\UsernameService;
use App\Services\Mail\Auth\EmailRebindAlertService;
use App\Services\Organizations\InviteService;
use App\Services\Profile\AccountDeletionService;
use App\Services\Profile\ProfileSettingsService;
use App\Support\ApiResponse;
use App\Support\Localization;
use App\Support\PlaceholderEmail;
use App\Support\UserProfileData;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProfileSettingsController extends Controller
{
    public function __construct(
        private readonly ProfileSettingsService $settings,
        private readonly AuthCodeService $codes,
        private readonly DailyAnalyticsService $analytics,
        private readonly UserAuditLogService $audit,
    ) {}

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        try {
            $user = $this->settings->update($request->user(), $request->validated());
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);

            if (in_array($sqlState, ['23000', '23505'], true) || $driverCode === 1062) {
                $message = __('validation.unique', ['attribute' => __('auth.username')]);

                return ApiResponse::error(
                    'validation_failed',
                    'validation.failed',
                    422,
                    ApiResponse::validationErrors(['username' => [$message]]),
                );
            }

            throw $exception;
        }

        $this->analytics->recordUserEvent(DailyAnalyticsService::EVENT_PROFILE_UPDATE, $user);
        $this->audit->recordAction($user, 'profile.details.updated', $request, [
            'flow' => 'profile',
        ]);

        return ApiResponse::success(
            'profile_updated',
            'profile.details_updated',
            [
                'profile' => UserProfileData::toArray(
                    $user,
                    $this->settings->emailChangeRemainingDays($user),
                    $this->pendingEmail($request)
                ),
            ],
        );
    }

    public function updateLocale(UpdateLocaleRequest $request): JsonResponse
    {
        $locale = $request->validated('locale');
        $user = $this->settings->updateLocale($request->user(), $locale);
        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_PROFILE_LOCALE_UPDATE,
            $user,
            $locale,
        );

        app()->setLocale($locale);
        URL::defaults(['locale' => $locale]);

        // The sanctioned write: `SetLocale` records a language only on a navigation, which this is not.
        return ApiResponse::success(
            'locale_updated',
            'profile.locale_updated',
            [
                'locale' => $user->locale,
            ],
        )->withCookie(cookie('locale', (string) $user->locale, 60 * 24 * 365));
    }

    public function updateCountry(UpdateCountryRequest $request): JsonResponse
    {
        $user = $this->settings->updateCountry(
            $request->user(),
            (int) $request->validated('country_id')
        );

        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_PROFILE_UPDATE,
            $user,
            'country'
        );

        return ApiResponse::success(
            'country_updated',
            'dashboard.country_prompt_saved',
            [
                'country' => UserProfileData::countryData($user->profile?->country),
            ],
        );
    }

    public function updatePassword(
        UpdatePasswordRequest $request,
        UserAuthService $users,
        DeviceSessionService $devices,
    ): JsonResponse {
        $user = $request->user();

        $users->updatePassword($user, $request->string('password')->toString());
        $devices->revokeOtherSessions($user, $request);
        $request->session()->regenerate(true);

        $user = $user->fresh();
        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_PROFILE_PASSWORD_UPDATE,
            $user,
        );
        $this->audit->recordAction($user, 'auth.password.changed', $request, [
            'flow' => 'profile',
        ]);

        return ApiResponse::success(
            'password_updated',
            'profile.password_updated',
            [
                'security' => UserProfileData::securityData($user),
                'devices' => $devices->listForUser($user, $request),
            ],
        );
    }

    public function destroyAccount(DeleteAccountRequest $request, AccountDeletionService $accounts): JsonResponse
    {
        $user = $request->user();

        if ($user->hasAdminAccess()) {
            return ApiResponse::error('account_delete_forbidden', 'profile.account_delete_admin_forbidden', 403);
        }

        if ((string) $user->getAttribute('registered_via') === 'google') {
            return ApiResponse::error(
                'google_confirmation_required',
                'profile.account_delete_google_required',
                409
            );
        }

        if ($accounts->ownsOrganization((int) $user->getKey())) {
            return ApiResponse::error('account_delete_organization_owner', 'profile.account_delete_organization_owner', 409);
        }

        $this->logAccountDeletionEvent($request, 'profile.account_deletion.confirmed');
        $this->audit->recordAction($user, 'profile.account.deleted', $request);

        try {
            $accounts->delete($user);
        } catch (Throwable $exception) {
            report($exception);

            if ($accounts->isOpen($user)) {
                $this->audit->recordAction($user, 'profile.account.delete_failed', $request, [
                    'failure_reason' => class_basename($exception),
                ]);

                if ($exception instanceof ValidationException) {
                    throw $exception;
                }

                return ApiResponse::error('account_delete_failed', 'profile.account_delete_failed', 500);
            }
        }

        Auth::logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ApiResponse::success(
            'account_deleted',
            'profile.account_deleted',
            [
                'redirect_url' => Localization::path('/'),
            ],
        );
    }

    public function usernameAvailability(CheckUsernameAvailabilityRequest $request, UsernameService $usernames): JsonResponse
    {
        $username = (string) $request->validated('username');

        return ApiResponse::success(
            'username_availability_checked',
            'profile.username_checked',
            $usernames->availabilityData(
                $username,
                (int) $request->user()->getAuthIdentifier()
            ),
        );
    }

    public function requestEmailChange(RequestEmailChangeRequest $request): JsonResponse
    {
        $user = $request->user();
        $email = strtolower(trim($request->string('email')->toString()));
        $ttlMinutes = max(5, (int) config('edugames.auth.verification_code_ttl_minutes', 15));
        $expiresAt = now()->addMinutes($ttlMinutes);

        $this->settings->ensureEmailCanBeChanged($user, $email);

        CheckEmailDomainJob::dispatchFor($email);

        $issued = $this->codes->issueToRecipient(
            $user,
            AuthCodeService::PURPOSE_EMAIL_CHANGE,
            $email,
            (string) $user->name,
            app()->getLocale()
        );

        if ($issued->isBlocked()) {
            $this->logEmailChangeEvent($request, 'profile.email_change.recipient_blocked', $email);

            return ApiResponse::error(
                'validation_failed',
                'validation.failed',
                422,
                ApiResponse::validationErrors(['email' => [__('auth.messages.email_cannot_receive_mail')]]),
            );
        }

        if (! $issued->isSent()) {
            $this->logEmailChangeEvent($request, 'profile.email_change.mail_failed', $email);

            return ApiResponse::error('mail_send_failed', 'auth.messages.mail_send_failed', 500);
        }

        $request->session()->put('profile.email_change', [
            'email' => $email,
            'expires_at' => $expiresAt->timestamp,
        ]);
        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_PROFILE_EMAIL_CHANGE_REQUEST,
            $user,
            'email_change',
        );
        $this->logEmailChangeEvent($request, 'profile.email_change.requested', $email);
        $this->audit->recordAction($user, 'profile.email_change.requested', $request, [
            'target_email_hash' => hash('sha256', $email),
        ]);

        $remainingDays = $this->settings->emailChangeRemainingDays($user);

        return ApiResponse::success(
            'email_change_verification_sent',
            'profile.email_code_sent',
            [
                'email_change' => $this->emailChangeData($email, $remainingDays, 'pending_verification', $ttlMinutes * 60),
            ],
        );
    }

    public function verifyEmailChange(
        VerifyEmailChangeRequest $request,
        EmailRebindAlertService $alerts,
        PlaceholderEmailReminderService $placeholderEmails,
        InviteService $invites,
    ): JsonResponse {
        $user = $request->user();
        $pendingEmail = $this->pendingEmail($request);
        $previousEmail = (string) $user->getAttribute('email');
        $previousVerified = $user->email_verified_at !== null;

        if (! $pendingEmail) {
            $this->logEmailChangeEvent($request, 'profile.email_change.session_expired');

            return ApiResponse::error('email_change_session_expired', 'profile.email_change_session_expired', 410);
        }

        $this->settings->ensureEmailCanBeChanged($user, $pendingEmail);

        if (! $this->codes->consume(
            $user,
            AuthCodeService::PURPOSE_EMAIL_CHANGE,
            $request->string('code')->toString(),
            $pendingEmail
        )) {
            $this->logEmailChangeEvent($request, 'profile.email_change.invalid_code', $pendingEmail);

            return ApiResponse::error('invalid_or_expired_code', 'auth.messages.invalid_or_expired_code', 422);
        }

        $this->codes->voidRecovery($user);

        try {
            $user->forceFill([
                'email' => $pendingEmail,
                'email_verified_at' => now(),
            ])->save();
        } catch (QueryException) {
            $this->logEmailChangeEvent($request, 'profile.email_change.email_unavailable', $pendingEmail);

            $message = __('validation.unique', ['attribute' => __('auth.email')]);

            return ApiResponse::error(
                'email_unavailable',
                'validation.unique',
                409,
                ApiResponse::validationErrors(['email' => [$message]]),
                replace: ['attribute' => __('auth.email')],
            );
        }

        $request->session()->forget('profile.email_change');

        if ($previousVerified) {
            rescue(fn () => $invites->withdrawAddress($previousEmail));
        }

        if (PlaceholderEmail::isPlaceholder($previousEmail)) {
            $placeholderEmails->dismiss($user);
        }

        $user = $user->fresh();
        $remainingDays = $this->settings->emailChangeRemainingDays($user);
        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_PROFILE_EMAIL_CHANGE_VERIFY,
            $user,
            'email_change',
        );
        $this->logEmailChangeEvent($request, 'profile.email_change.verified', $pendingEmail);
        $this->audit->recordAction($user, 'profile.email_change.verified', $request, [
            'target_email_hash' => hash('sha256', $pendingEmail),
        ]);
        $alerts->alertPreviousAddress($user, $previousEmail, $pendingEmail);

        return ApiResponse::success(
            'email_change_verified',
            'profile.email_updated',
            [
                'email_change' => $this->emailChangeData(null, $remainingDays, 'verified', email: (string) $user->email),
            ],
        );
    }

    private function emailChangeData(
        ?string $pendingEmail,
        int $remainingDays,
        string $status,
        ?int $expiresInSeconds = null,
        ?string $email = null,
    ): array {
        $data = [
            'status' => $status,
            'remaining_days' => $remainingDays,
        ];

        if ($pendingEmail !== null || $status === 'pending_verification') {
            $data['pending_email'] = $pendingEmail;
        }

        if ($email !== null) {
            $data['email'] = $email;
        }

        if ($expiresInSeconds !== null) {
            $data['expires_in_seconds'] = $expiresInSeconds;
        }

        return $data;
    }

    private function logEmailChangeEvent(Request $request, string $event, ?string $email = null): void
    {
        $email = strtolower(trim((string) $email));
        $ip = trim((string) ($request->ip() ?: ''));
        $context = [
            'user_id' => (int) $request->user()->getAuthIdentifier(),
        ];

        if ($email !== '') {
            $context['email_hash'] = hash('sha256', $email);
        }

        if ($ip !== '') {
            $context['ip_hash'] = hash('sha256', $ip);
        }

        Log::info($event, $context);
    }

    private function logAccountDeletionEvent(Request $request, string $event): void
    {
        $user = $request->user();
        $email = $user instanceof User
            ? strtolower(trim((string) $user->getAttribute('email')))
            : '';
        $ip = trim((string) ($request->ip() ?: ''));
        $context = [];

        if ($user instanceof User) {
            $context['user_id'] = (int) $user->getAuthIdentifier();
        }

        if ($email !== '') {
            $context['email_hash'] = hash('sha256', $email);
        }

        if ($ip !== '') {
            $context['ip_hash'] = hash('sha256', $ip);
        }

        Log::info($event, $context);
    }

    private function pendingEmail(Request $request): ?string
    {
        $pending = $request->session()->get('profile.email_change');

        if (! is_array($pending)) {
            return null;
        }

        $email = strtolower(trim((string) ($pending['email'] ?? '')));
        $expiresAt = (int) ($pending['expires_at'] ?? 0);

        if ($email === '' || ($expiresAt > 0 && now()->timestamp > $expiresAt)) {
            $request->session()->forget('profile.email_change');

            return null;
        }

        return $email;
    }
}
