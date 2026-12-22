<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\GoogleAccountRestoreOfferedException;
use App\Exceptions\GoogleIdentityMismatchException;
use App\Exceptions\GoogleRegistrationRequiredException;
use App\Exceptions\LegalArchiveUnavailableException;
use App\Exceptions\RegistrationClosedException;
use App\Http\Controllers\Controller;
use App\Jobs\ImportGoogleProfileAvatar;
use App\Models\User;
use App\Services\Audit\UserAuditLogService;
use App\Services\Auth\AuthenticatedSessionService;
use App\Services\Auth\AuthEventLogger;
use App\Services\Auth\AuthRateLimiterService;
use App\Services\Auth\GoogleProfileAvatarService;
use App\Services\Auth\RegistrationAvailability;
use App\Services\Auth\UserAuthService;
use App\Services\Auth\WelcomeMailService;
use App\Services\Games\GuestRoundQuota;
use App\Services\Legal\ConsentContext;
use App\Services\Profile\AccountDeletionService;
use App\Support\AnalyticsGoals;
use App\Support\GoogleOneTap;
use App\Support\Localization;
use App\Support\QueryParam;
use App\Support\RecentAuthentication;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class GoogleAuthController extends Controller
{
    private const ACCOUNT_DELETE_INTENT = 'auth.google_delete_intent';

    public function __construct(
        private readonly UserAuthService $users,
        private readonly AuthEventLogger $events,
        private readonly AuthRateLimiterService $throttles,
        private readonly AuthenticatedSessionService $authenticatedSessions,
        private readonly GoogleProfileAvatarService $avatars,
        private readonly WelcomeMailService $welcomeMail,
        private readonly UserAuditLogService $audit,
        private readonly RegistrationAvailability $registration,
        private readonly GuestRoundQuota $guestQuota,
    ) {}

    public function redirect(Request $request): RedirectResponse
    {
        $clientId = trim((string) config('edugames.google.client_id'));
        $redirectUri = trim((string) config('edugames.google.redirect_uri'));
        $action = $this->googleAction(QueryParam::string($request, 'action', 'login'));
        $accountDeleteUser = null;
        $reauthUser = null;

        if ($action === 'reauth') {
            $reauthUser = $request->user();

            if (! $reauthUser || ! $this->linkedGoogleAccountExists($reauthUser)) {
                return redirect()->to(Localization::path('/login'))
                    ->withErrors(['google' => __('auth.messages.google_state_invalid')]);
            }
        }

        if ($action === 'account_delete') {
            $accountDeleteUser = $request->user();

            if (! $accountDeleteUser) {
                return redirect()->to(Localization::path('/login'))
                    ->withErrors(['google' => __('auth.messages.google_state_invalid')]);
            }

            // The redirect is a GET a hostile page can trigger; only the CSRF-checked POST arms it.
            if (! $request->session()->pull(self::ACCOUNT_DELETE_INTENT, false)) {
                return redirect()->to(Localization::path('/profile'))
                    ->withErrors(['account' => __('auth.messages.google_state_invalid')]);
            }

            if ($accountDeleteUser->hasAdminAccess()) {
                return redirect()->to(Localization::path('/profile'))
                    ->withErrors(['account' => __('profile.account_delete_admin_forbidden')]);
            }

            if ((string) $accountDeleteUser->getAttribute('registered_via') !== 'google') {
                return redirect()->to(Localization::path('/profile'))
                    ->withErrors(['account' => __('profile.account_delete_password_required')]);
            }
        }

        if ($action === 'register' && $this->registration->disabled()) {
            return redirect()->to($this->registration->closedRedirectUrl());
        }

        if ($clientId === '' || $redirectUri === '') {
            return $this->googleErrorRedirect($action, ['google' => __('auth.messages.google_not_configured')]);
        }

        $state = Str::random(40);
        $session = [
            'auth.google_state' => $state,
            'auth.google_action' => $action,
        ];

        if ($accountDeleteUser) {
            $session['auth.google_delete_user_id'] = (int) $accountDeleteUser->getAuthIdentifier();
        }

        if ($reauthUser) {
            $session['auth.google_reauth_user_id'] = (int) $reauthUser->getAuthIdentifier();
            $session['auth.google_reauth_intended'] = $this->safeReauthIntendedUrl($request);
        }

        session($session);

        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', config('edugames.google.scopes', ['openid', 'email', 'profile'])),
            'state' => $state,
            'access_type' => 'online',
            'include_granted_scopes' => 'true',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);

        $hintUser = $accountDeleteUser ?: $reauthUser;

        if ($hintUser) {
            $email = strtolower(trim((string) $hintUser->getAttribute('email')));

            if ($email !== '') {
                $query .= '&'.http_build_query(['login_hint' => $email], '', '&', PHP_QUERY_RFC3986);
            }
        }

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.$query);
    }

    public function startAccountDeletion(Request $request): RedirectResponse|JsonResponse
    {
        $request->session()->put(self::ACCOUNT_DELETE_INTENT, true);
        $target = route('auth.google.redirect', ['action' => 'account_delete']);

        return $request->expectsJson()
            ? response()->json(['redirect' => $target])
            : redirect()->to($target);
    }

    public function callback(Request $request, AccountDeletionService $accounts): RedirectResponse
    {
        $expectedState = (string) session()->pull('auth.google_state', '');
        $action = $this->googleAction((string) session()->pull('auth.google_action', 'login'));
        $accountDeleteUserId = (int) session()->pull('auth.google_delete_user_id', 0);
        $reauthUserId = (int) session()->pull('auth.google_reauth_user_id', 0);
        $reauthIntended = (string) session()->pull('auth.google_reauth_intended', '');
        $state = QueryParam::string($request, 'state');

        if ($expectedState === '' || ! hash_equals($expectedState, $state)) {
            if (! $this->isAccountOwnerAction($action)) {
                $this->recordGoogleLoginFailure($request, 'google_oauth', 'google_state_invalid');
            }

            return $this->googleErrorRedirect($action, ['google' => __('auth.messages.google_state_invalid')]);
        }

        $providerError = trim(QueryParam::string($request, 'error'));
        if ($providerError !== '') {
            $providerErrorCode = $this->googleProviderErrorCode($providerError);

            if ($providerError === 'access_denied') {
                if (! $this->isAccountOwnerAction($action)) {
                    $this->recordGoogleLoginFailure($request, 'google_oauth', 'google_access_denied');
                }

                return $this->googleNeutralRedirect($action, __('auth.messages.google_cancelled'));
            }

            if (! $this->isAccountOwnerAction($action)) {
                $this->recordGoogleLoginFailure(
                    $request,
                    'google_oauth',
                    'google_provider_'.$providerErrorCode,
                );
            }

            Log::warning('google.oauth.provider_error', ['action' => $action, 'error_code' => $providerErrorCode]);

            return $this->googleErrorRedirect($action, ['google' => __('auth.messages.google_failed')]);
        }

        $code = trim(QueryParam::string($request, 'code'));
        if ($code === '') {
            if (! $this->isAccountOwnerAction($action)) {
                $this->recordGoogleLoginFailure($request, 'google_oauth', 'google_code_missing');
            }

            return $this->googleErrorRedirect($action, ['google' => __('auth.messages.google_failed')]);
        }

        $auditUser = null;
        $auditIdentifier = null;
        $failureReason = 'google_callback_failed';

        try {
            $profile = $this->fetchGoogleProfile($code);
            $auditIdentifier = is_string($profile['email'] ?? null) ? $profile['email'] : null;

            if ($action === 'account_delete') {
                return $this->deleteGoogleConfirmedAccount($request, $accounts, $profile, $accountDeleteUserId);
            }

            if ($action === 'reauth') {
                return $this->stampGoogleReauthentication($request, $profile, $reauthUserId, $reauthIntended);
            }

            $failureReason = 'google_profile_invalid';
            $user = $this->users->findOrCreateGoogleUser(
                $profile,
                ConsentContext::fromRequest($request, 'google_notice'),
            );
            $created = $user->wasRecentlyCreated;
            $auditUser = $user;
        } catch (ValidationException $exception) {
            if (! $this->isAccountOwnerAction($action)) {
                $this->recordGoogleLoginFailure(
                    $request,
                    'google_oauth',
                    $failureReason,
                    $auditUser,
                    $auditIdentifier,
                );
            }

            return $this->googleErrorRedirect($action, $exception->errors());
        } catch (GoogleAccountRestoreOfferedException) {
            $this->recordGoogleLoginFailure(
                $request,
                'google_oauth',
                'account_restore_offered',
                $auditUser,
                $auditIdentifier,
            );

            return $this->accountRestoreRedirect();
        } catch (GoogleIdentityMismatchException $exception) {
            $this->recordGoogleLoginFailure(
                $request,
                'google_oauth',
                'google_identity_mismatch',
                $exception->user,
                $auditIdentifier,
            );

            return $this->googleIdentityMismatchRedirect($request);
        } catch (RegistrationClosedException) {
            if (! $this->isAccountOwnerAction($action)) {
                $this->recordGoogleLoginFailure(
                    $request,
                    'google_oauth',
                    'registration_closed',
                    $auditUser,
                    $auditIdentifier,
                );
            }

            return redirect()
                ->to($this->registration->closedRedirectUrl())
                ->withErrors(['google' => __('auth.messages.registration_closed')]);
        } catch (LegalArchiveUnavailableException $e) {
            // An unpublished archive is an operator fault; recorded as one, it must not be audited
            // under the reason the enclosing try set for the subject's own Google profile.
            if (! $this->isAccountOwnerAction($action)) {
                $this->recordGoogleLoginFailure(
                    $request,
                    'google_oauth',
                    'legal_archive_unavailable',
                    $auditUser,
                    $auditIdentifier,
                );
            }

            Log::warning('google.oauth.callback_failed', ['action' => $action, 'exception' => $e::class]);

            // `seals()` is reached only where this path creates an account (`UserAuthService:240`),
            // so the applicant is told registration is unavailable rather than that Google failed —
            // the same message the e-mail branch gives for the same operator fault.
            return $this->googleErrorRedirect($action, ['google' => __('auth.messages.registration_unavailable')]);
        } catch (Throwable $e) {
            if (! $this->isAccountOwnerAction($action)) {
                $this->recordGoogleLoginFailure(
                    $request,
                    'google_oauth',
                    $failureReason,
                    $auditUser,
                    $auditIdentifier,
                );
            }

            Log::warning('google.oauth.callback_failed', ['action' => $action, 'exception' => $e::class]);

            return $this->googleErrorRedirect($action, ['google' => __('auth.messages.google_failed')]);
        }

        if ($user->isBanned()) {
            $this->events->loginAttempt($request, $user, $user->email, false, 'account_banned', 'google_oauth');

            return redirect()->to(Localization::path('/login'))
                ->withErrors(['google' => __('auth.messages.account_banned')]);
        }

        $this->authenticatedSessions->login(
            $request,
            $user,
            false,
            'google_oauth',
            $created,
        );

        try {
            $this->throttles->clearLogin($request, $user);
            if ($created) {
                $this->welcomeMail->send($user->refresh(), app()->getLocale());
            }
            ImportGoogleProfileAvatar::dispatch((int) $user->getKey(), $this->avatars->pictureUrlFromProfile($profile), $this->avatars->providerIdFromProfile($profile));
        } catch (Throwable $e) {
            Log::warning('google.oauth.post_login_side_effect_failed', ['user_id' => $user->getKey(), 'exception' => $e::class]);
        }

        if ($created) {
            $this->guestQuota->recordRegistration($request);
            AnalyticsGoals::queue(AnalyticsGoals::REGISTER_COMPLETE);
        }

        return redirect()->intended($this->users->afterLoginPath());
    }

    private function deleteGoogleConfirmedAccount(
        Request $request,
        AccountDeletionService $accounts,
        array $profile,
        int $expectedUserId,
    ): RedirectResponse {
        $user = $request->user();

        if (! $user || ($expectedUserId > 0 && (int) $user->getAuthIdentifier() !== $expectedUserId)) {
            return $this->googleErrorRedirect('account_delete', ['account' => __('auth.messages.google_state_invalid')]);
        }

        if ($user->hasAdminAccess()) {
            return $this->googleErrorRedirect('account_delete', ['account' => __('profile.account_delete_admin_forbidden')]);
        }

        if ((string) $user->getAttribute('registered_via') !== 'google') {
            return $this->googleErrorRedirect('account_delete', ['account' => __('profile.account_delete_password_required')]);
        }

        $providerId = trim((string) ($profile['sub'] ?? ''));
        $social = $providerId !== ''
            ? $user->socialAccounts()
                ->where('provider', 'google')
                ->where('provider_id', $providerId)
                ->first()
            : null;

        if (! $social) {
            $this->logAccountDeletionEvent($request, 'profile.account_deletion.google_mismatch');

            return $this->googleErrorRedirect('account_delete', ['account' => __('profile.account_delete_google_mismatch')]);
        }

        try {
            $this->logAccountDeletionEvent($request, 'profile.account_deletion.google_confirmed');
            Auth::logout();
            $accounts->delete($user);
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        } catch (Throwable) {
            return $this->googleErrorRedirect('account_delete', ['account' => __('profile.account_delete_failed')]);
        }

        return redirect()->to(Localization::path('/'));
    }

    public function oneTap(Request $request): JsonResponse
    {
        $clientId = trim((string) config('edugames.google.client_id'));

        if ($clientId === '') {
            $this->recordGoogleLoginFailure($request, 'google_one_tap', 'google_not_configured');

            throw ValidationException::withMessages([
                'google' => __('auth.messages.google_not_configured'),
            ]);
        }

        try {
            $validated = $request->validate([
                'credential' => ['required', 'string', 'max:20000'],
                'locale' => ['nullable', 'string', Rule::in(Localization::enabledLocales())],
            ]);
        } catch (ValidationException $exception) {
            $this->recordGoogleLoginFailure($request, 'google_one_tap', 'google_request_invalid');

            throw $exception;
        }

        if (! empty($validated['locale'])) {
            app()->setLocale($validated['locale']);
            URL::defaults(['locale' => $validated['locale']]);
        }

        $auditUser = null;
        $auditIdentifier = null;
        $failureReason = 'google_token_invalid';
        $registrationAllowed = (bool) config('edugames.google.one_tap_registration', false);
        $registrationKey = 'google-one-tap.registrations|'.($request->ip() ?: 'unknown');
        $registrationThrottled = $registrationAllowed && RateLimiter::tooManyAttempts($registrationKey, 60);

        try {
            $profile = $this->verifyGoogleIdToken($validated['credential'], $clientId);

            if (! $profile) {
                throw ValidationException::withMessages([
                    'google' => __('auth.messages.google_failed'),
                ]);
            }

            $auditIdentifier = is_string($profile['email'] ?? null) ? $profile['email'] : null;
            $failureReason = 'google_nonce_invalid';
            $nonce = trim((string) ($profile['nonce'] ?? ''));
            if ($nonce === '' || ! GoogleOneTap::consumeNonce($nonce)) {
                throw ValidationException::withMessages([
                    'google' => __('auth.messages.google_state_invalid'),
                ]);
            }

            $failureReason = 'google_profile_invalid';
            $user = $registrationAllowed && ! $registrationThrottled
                ? $this->users->findOrCreateGoogleUser($profile, ConsentContext::fromRequest($request, 'google_one_tap'))
                : $this->users->findGoogleUserForSignIn($profile);
            $created = $user->wasRecentlyCreated;
            $auditUser = $user;
        } catch (ValidationException $exception) {
            $this->recordGoogleLoginFailure(
                $request,
                'google_one_tap',
                $failureReason,
                $auditUser,
                $auditIdentifier,
            );

            throw $exception;
        } catch (GoogleIdentityMismatchException $exception) {
            $this->recordGoogleLoginFailure(
                $request,
                'google_one_tap',
                'google_identity_mismatch',
                $exception->user,
                $auditIdentifier,
            );

            return response()->json([
                'code' => 'google_identity_mismatch',
                'message' => $this->flashGoogleIdentityMismatch($request),
                'redirect' => Localization::path('/login'),
            ], 403);
        } catch (RegistrationClosedException) {
            $this->recordGoogleLoginFailure(
                $request,
                'google_one_tap',
                'registration_closed',
                $auditUser,
                $auditIdentifier,
            );

            $message = __('auth.messages.registration_closed');
            $request->session()->flash('error', $message);
            $request->session()->flash('google_one_tap_paused', true);

            return response()->json([
                'code' => 'registration_closed',
                'message' => $message,
                'redirect' => $this->registration->closedRedirectUrl(),
            ], 403);
        } catch (GoogleAccountRestoreOfferedException) {
            $this->recordGoogleLoginFailure(
                $request,
                'google_one_tap',
                'account_restore_offered',
                $auditUser,
                $auditIdentifier,
            );

            return response()->json([
                'code' => 'account_restore_offered',
                'message' => __('auth.messages.google_account_restore_offered'),
                'redirect' => Localization::path('/account/restore'),
            ], 403);
        } catch (GoogleRegistrationRequiredException) {
            if ($registrationThrottled) {
                $this->recordGoogleLoginFailure(
                    $request,
                    'google_one_tap',
                    'registration_throttled',
                    $auditUser,
                    $auditIdentifier,
                );

                $retryAfter = RateLimiter::availableIn($registrationKey);
                $message = (string) __('auth.messages.too_many_attempts', ['minutes' => max(1, (int) ceil($retryAfter / 60))]);

                return response()->json([
                    'message' => $message,
                    'errors' => ['google' => [$message]],
                ], 429, ['Retry-After' => $retryAfter]);
            }

            $this->recordGoogleLoginFailure(
                $request,
                'google_one_tap',
                'registration_required',
                $auditUser,
                $auditIdentifier,
            );

            $message = __('auth.messages.google_registration_required');
            $request->session()->flash('error', $message);
            $request->session()->flash('google_one_tap_paused', true);

            return response()->json([
                'code' => 'registration_required',
                'message' => $message,
                'redirect' => Localization::path('/register'),
            ], 403);
        } catch (LegalArchiveUnavailableException $e) {
            $this->recordGoogleLoginFailure(
                $request,
                'google_one_tap',
                'legal_archive_unavailable',
                $auditUser,
                $auditIdentifier,
            );

            Log::warning('google.one_tap.registration_failed', ['exception' => $e::class]);

            $message = __('auth.messages.registration_unavailable');
            $request->session()->flash('error', $message);
            $request->session()->flash('google_one_tap_paused', true);

            return response()->json([
                'code' => 'registration_unavailable',
                'message' => $message,
                'redirect' => Localization::path('/register'),
            ], 403);
        } catch (UniqueConstraintViolationException) {
            $this->recordGoogleLoginFailure(
                $request,
                'google_one_tap',
                'registration_conflict',
                $auditUser,
                $auditIdentifier,
            );

            throw ValidationException::withMessages([
                'google' => __('auth.messages.google_failed'),
            ]);
        } catch (RuntimeException $e) {
            $this->recordGoogleLoginFailure(
                $request,
                'google_one_tap',
                'registration_failed',
                $auditUser,
                $auditIdentifier,
            );

            Log::warning('google.one_tap.registration_failed', ['exception' => $e::class]);

            $message = __('auth.messages.registration_unavailable');
            $request->session()->flash('error', $message);
            $request->session()->flash('google_one_tap_paused', true);

            return response()->json([
                'code' => 'registration_unavailable',
                'message' => $message,
                'redirect' => Localization::path('/register'),
            ], 403);
        } catch (Throwable $e) {
            $this->recordGoogleLoginFailure(
                $request,
                'google_one_tap',
                $failureReason,
                $auditUser,
                $auditIdentifier,
            );

            Log::warning('google.oauth.one_tap_failed', ['exception' => $e::class]);

            throw ValidationException::withMessages([
                'google' => __('auth.messages.google_failed'),
            ]);
        }

        if ($user->isBanned()) {
            $this->events->loginAttempt($request, $user, $user->email, false, 'account_banned', 'google_one_tap');

            throw ValidationException::withMessages([
                'google' => __('auth.messages.account_banned'),
            ]);
        }

        $this->authenticatedSessions->login(
            $request,
            $user,
            false,
            'google_one_tap',
            $created,
        );

        try {
            $this->throttles->clearLogin($request, $user);
        } catch (Throwable $e) {
            Log::warning('google.oauth.post_login_side_effect_failed', ['user_id' => $user->getKey(), 'exception' => $e::class]);
        }

        return response()->json([
            'redirect' => session()->pull('url.intended', $this->users->afterLoginPath()),
        ]);
    }

    public function showOneTapRegistration(Request $request): View|RedirectResponse
    {
        $claim = $this->currentOneTapClaim($request);

        if ($claim === null) {
            return redirect()->to(Localization::path('/register'));
        }

        return view('pages.auth.google-one-tap-register', [
            'title' => __('auth.one_tap_register_title'),
            'claimId' => $claim['id'],
            'googleEmail' => $claim['profile']['email'],
        ]);
    }

    public function completeOneTapRegistration(Request $request): RedirectResponse
    {
        $claimId = $request->input('claim');
        $claim = $this->currentOneTapClaim($request);
        $request->session()->forget(self::ONE_TAP_CLAIM_KEY);
        $request->session()->migrate(true);

        if ($claim === null
            || ! is_string($claimId)
            || $claimId === ''
            || ! hash_equals($claim['id'], $claimId)
            || ! Cache::add('one-tap-claim-used:'.hash('sha256', $claim['id']), true, now()->addMinutes(self::ONE_TAP_CLAIM_MINUTES + 1))) {
            $this->recordGoogleLoginFailure($request, 'google_one_tap', 'google_state_invalid');

            return redirect()->to(Localization::path('/register'))
                ->withErrors(['google' => __('auth.messages.google_state_invalid')]);
        }

        $profile = $claim['profile'];
        $identifier = (string) $profile['email'];
        $lock = Cache::lock('one-tap-register:'.$profile['sub'], 10);

        if (! $lock->get()) {
            $this->recordGoogleLoginFailure($request, 'google_one_tap', 'google_state_invalid', null, $identifier);

            return redirect()->to(Localization::path('/register'))
                ->withErrors(['google' => __('auth.messages.google_state_invalid')]);
        }

        try {
            $user = $this->users->findOrCreateGoogleUser(
                $profile,
                ConsentContext::fromRequest($request, 'google_one_tap'),
            );
            $created = $user->wasRecentlyCreated;
            $this->avatars->sync($user, $profile);
        } catch (ValidationException $exception) {
            $this->recordGoogleLoginFailure($request, 'google_one_tap', 'google_profile_invalid', null, $identifier);

            return redirect()->to(Localization::path('/register'))->withErrors($exception->errors());
        } catch (GoogleAccountRestoreOfferedException) {
            $this->recordGoogleLoginFailure($request, 'google_one_tap', 'account_restore_offered', null, $identifier);

            return $this->accountRestoreRedirect();
        } catch (GoogleIdentityMismatchException $exception) {
            $this->recordGoogleLoginFailure($request, 'google_one_tap', 'google_identity_mismatch', $exception->user, $identifier);

            return $this->googleIdentityMismatchRedirect($request);
        } catch (RegistrationClosedException) {
            $this->recordGoogleLoginFailure($request, 'google_one_tap', 'registration_closed', null, $identifier);

            return redirect()
                ->to($this->registration->closedRedirectUrl())
                ->withErrors(['google' => __('auth.messages.registration_closed')]);
        } catch (LegalArchiveUnavailableException $e) {
            $this->recordGoogleLoginFailure($request, 'google_one_tap', 'legal_archive_unavailable', null, $identifier);
            Log::warning('google.one_tap.registration_failed', ['exception' => $e::class]);

            return redirect()->to(Localization::path('/register'))
                ->withErrors(['google' => __('auth.messages.registration_unavailable')]);
        } catch (Throwable $e) {
            $this->recordGoogleLoginFailure($request, 'google_one_tap', 'google_callback_failed', null, $identifier);
            Log::warning('google.one_tap.registration_failed', ['exception' => $e::class]);

            return redirect()->to(Localization::path('/register'))
                ->withErrors(['google' => __('auth.messages.google_failed')]);
        } finally {
            $lock->release();
        }

        if ($user->isBanned()) {
            $this->events->loginAttempt($request, $user, $user->email, false, 'account_banned', 'google_one_tap');

            return redirect()->to(Localization::path('/login'))
                ->withErrors(['google' => __('auth.messages.account_banned')]);
        }

        $this->authenticatedSessions->login($request, $user, false, 'google_one_tap', $created);

        try {
            $this->throttles->clearLogin($request, $user);
            if ($created) {
                $this->welcomeMail->send($user->refresh(), app()->getLocale());
            }
            ImportGoogleProfileAvatar::dispatch((int) $user->getKey(), $this->avatars->pictureUrlFromProfile($profile), $this->avatars->providerIdFromProfile($profile));
        } catch (Throwable $e) {
            Log::warning('google.oauth.post_login_side_effect_failed', ['user_id' => $user->getKey(), 'exception' => $e::class]);
        }

        if ($created) {
            RateLimiter::hit($registrationKey, 3600);
            $this->guestQuota->recordRegistration($request);
            AnalyticsGoals::queue(AnalyticsGoals::REGISTER_COMPLETE);
        }

        return response()->json([
            'redirect' => session()->pull('url.intended', $this->users->afterLoginPath()),
        ]);
    }

    /**
     * Re-proves the signed-in owner's identity for accounts that hold no password
     * of their own. It refreshes the recent-authentication stamp only: no session
     * is created, no user is switched, and no login audit is written.
     */
    private function stampGoogleReauthentication(
        Request $request,
        array $profile,
        int $expectedUserId,
        string $intendedUrl,
    ): RedirectResponse {
        $user = $request->user();

        if (! $user || $expectedUserId <= 0 || (int) $user->getAuthIdentifier() !== $expectedUserId) {
            return $this->googleErrorRedirect('reauth', ['recent_auth' => __('auth.messages.google_state_invalid')]);
        }

        $providerId = trim((string) ($profile['sub'] ?? ''));

        if ($providerId === '' || ! $this->linkedGoogleAccountExists($user, $providerId)) {
            return $this->googleErrorRedirect('reauth', ['recent_auth' => __('auth.messages.google_reauth_mismatch')]);
        }

        RecentAuthentication::stamp($request);

        $this->audit->recordAction($user, 'auth.recent.google_confirmed', $request, [
            'flow' => 'reauth',
        ]);

        return redirect()
            ->to($intendedUrl !== '' ? $intendedUrl : Localization::path('/profile'))
            ->with('recent_auth_confirmed', true);
    }

    private function linkedGoogleAccountExists(User $user, ?string $providerId = null): bool
    {
        return $user->socialAccounts()
            ->where('provider', 'google')
            ->when($providerId !== null, fn ($query) => $query->where('provider_id', $providerId))
            ->exists();
    }

    /**
     * Only same-origin application paths survive, so the OAuth round trip can
     * never be steered into an open redirect.
     */
    private function safeReauthIntendedUrl(Request $request): string
    {
        $fallback = Localization::path('/profile');
        $candidate = trim(QueryParam::string($request, 'return'));

        if ($candidate === '' || ! str_starts_with($candidate, '/') || str_starts_with($candidate, '//')) {
            return $fallback;
        }

        if (preg_match('/[\x00-\x1f\x7f\\\\]/', $candidate) === 1) {
            return $fallback;
        }

        $origin = Localization::appOrigin();
        $parts = $origin !== '' ? parse_url($origin.$candidate) : false;

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return $fallback;
        }

        $resolvedOrigin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return strcasecmp($resolvedOrigin, $origin) === 0 ? $candidate : $fallback;
    }

    private function isAccountOwnerAction(string $action): bool
    {
        return in_array($this->googleAction($action), ['account_delete', 'reauth'], true);
    }

    private function googleAction(string $action): string
    {
        $action = strtolower(trim($action));

        return in_array($action, ['login', 'register', 'account_delete', 'reauth'], true) ? $action : 'login';
    }

    private function googleRedirectPath(string $action): string
    {
        return match ($this->googleAction($action)) {
            'register' => '/register',
            'account_delete', 'reauth' => '/profile',
            default => '/login',
        };
    }

    private function googleErrorRedirect(string $action, array $errors): RedirectResponse
    {
        return redirect()->to(Localization::path($this->googleRedirectPath($action)))->withErrors($errors);
    }

    private function accountRestoreRedirect(): RedirectResponse
    {
        return redirect()->to(Localization::path('/account/restore'))
            ->with('info', __('auth.messages.google_account_restore_offered'));
    }

    private function googleIdentityMismatchRedirect(Request $request): RedirectResponse
    {
        $this->flashGoogleIdentityMismatch($request);

        return redirect()->to(Localization::path('/login'));
    }

    private function flashGoogleIdentityMismatch(Request $request): string
    {
        $message = (string) __('auth.messages.google_identity_mismatch');

        $request->session()->flash('error', $message);
        $request->session()->flash('error_action', [
            'label' => (string) __('auth.messages.google_identity_mismatch_contact'),
            'url' => Localization::path('/contact'),
        ]);
        $request->session()->flash('google_one_tap_paused', true);

        return $message;
    }

    private function googleNeutralRedirect(string $action, string $message): RedirectResponse
    {
        return redirect()->to(Localization::path($this->googleRedirectPath($action)))->with('info', $message);
    }

    private function recordGoogleLoginFailure(
        Request $request,
        string $authMethod,
        string $failureReason,
        ?User $user = null,
        ?string $loginIdentifier = null,
    ): void {
        $this->events->loginAttempt(
            $request,
            $user,
            $loginIdentifier,
            false,
            $failureReason,
            $authMethod,
        );
    }

    private function googleProviderErrorCode(string $error): string
    {
        return in_array($error, [
            'invalid_request',
            'unauthorized_client',
            'unsupported_response_type',
            'invalid_scope',
            'server_error',
            'temporarily_unavailable',
        ], true) ? $error : 'unknown';
    }

    private function logAccountDeletionEvent(Request $request, string $event): void
    {
        $user = $request->user();
        $email = $user ? strtolower(trim((string) $user->getAttribute('email'))) : '';
        $ip = trim((string) ($request->ip() ?: ''));
        $context = [];

        if ($user) {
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

    private function fetchGoogleProfile(string $code): array
    {
        $response = Http::asForm()
            ->timeout(15)
            ->post('https://oauth2.googleapis.com/token', [
                'code' => $code,
                'client_id' => config('edugames.google.client_id'),
                'client_secret' => config('edugames.google.client_secret'),
                'redirect_uri' => config('edugames.google.redirect_uri'),
                'grant_type' => 'authorization_code',
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Google token exchange failed.');
        }

        $accessToken = (string) ($response->json('access_token') ?? '');
        if ($accessToken === '') {
            throw new \RuntimeException('Google access token missing.');
        }

        $profileResponse = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(15)
            ->get('https://www.googleapis.com/oauth2/v3/userinfo');

        if (! $profileResponse->successful()) {
            throw new \RuntimeException('Google profile fetch failed.');
        }

        $profile = $profileResponse->json();
        if (! is_array($profile) || empty($profile['email']) || empty($profile['sub'])) {
            throw new \RuntimeException('Google profile invalid.');
        }

        $emailVerified = filter_var($profile['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $emailVerified) {
            throw ValidationException::withMessages([
                'google' => __('auth.messages.google_email_unverified'),
            ]);
        }

        $grantedScopes = trim((string) ($response->json('scope') ?? ''));
        if ($grantedScopes !== '') {
            $profile['granted_scopes'] = $grantedScopes;
        }

        return $profile;
    }

    private function verifyGoogleIdToken(string $idToken, string $clientId): ?array
    {
        $idToken = trim($idToken);
        $clientId = trim($clientId);

        if ($idToken === '' || $clientId === '' || strlen($idToken) > 20000) {
            return null;
        }

        return $this->verifyGoogleIdTokenLocally($idToken, $clientId)
            ?? $this->verifyGoogleIdTokenWithTokenInfo($idToken, $clientId);
    }

    private function verifyGoogleIdTokenLocally(string $idToken, string $clientId): ?array
    {
        if (! function_exists('openssl_verify')) {
            return null;
        }

        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            return null;
        }

        $header = $this->decodeJwtJsonSegment($parts[0]);
        $claims = $this->decodeJwtJsonSegment($parts[1]);
        $signature = $this->base64UrlDecode($parts[2]);

        if (! is_array($header) || ! is_array($claims) || $signature === null) {
            return null;
        }

        if (trim((string) ($header['alg'] ?? '')) !== 'RS256') {
            return null;
        }

        $keyId = trim((string) ($header['kid'] ?? ''));
        if ($keyId === '') {
            return null;
        }

        $certificate = (string) ($this->googlePublicCertificates()[$keyId] ?? '');
        if ($certificate === '') {
            return null;
        }

        $verified = @openssl_verify($parts[0].'.'.$parts[1], $signature, $certificate, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            return null;
        }

        return $this->validateGoogleIdTokenClaims($claims, $clientId);
    }

    private function verifyGoogleIdTokenWithTokenInfo(string $idToken, string $clientId): ?array
    {
        $response = Http::acceptJson()
            ->timeout(10)
            ->get('https://oauth2.googleapis.com/tokeninfo', [
                'id_token' => $idToken,
            ]);

        if (! $response->successful()) {
            return null;
        }

        $claims = $response->json();
        if (! is_array($claims)) {
            return null;
        }

        return $this->validateGoogleIdTokenClaims($claims, $clientId);
    }

    private function validateGoogleIdTokenClaims(array $claims, string $clientId): ?array
    {
        $audience = $claims['aud'] ?? '';

        if (is_array($audience)) {
            if (! in_array($clientId, array_map('strval', $audience), true)) {
                return null;
            }
        } elseif (! hash_equals($clientId, trim((string) $audience))) {
            return null;
        }

        $issuer = trim((string) ($claims['iss'] ?? ''));
        if (! in_array($issuer, ['https://accounts.google.com', 'accounts.google.com'], true)) {
            return null;
        }

        $expiresAt = (int) ($claims['exp'] ?? 0);
        if ($expiresAt < (time() - 60)) {
            return null;
        }

        $issuedAt = (int) ($claims['iat'] ?? 0);
        if ($issuedAt > 0 && $issuedAt > (time() + 300)) {
            return null;
        }

        $providerId = trim((string) ($claims['sub'] ?? ''));
        $email = strtolower(trim((string) ($claims['email'] ?? '')));
        $emailVerified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($providerId === '' || $email === '' || ! $emailVerified) {
            return null;
        }

        $claims['sub'] = $providerId;
        $claims['email'] = $email;

        return $claims;
    }

    private function googlePublicCertificates(): array
    {
        $cached = Cache::get('auth.google_public_certs');
        if (is_array($cached)) {
            return $cached;
        }

        $response = Http::acceptJson()
            ->timeout(10)
            ->get('https://www.googleapis.com/oauth2/v1/certs');

        if (! $response->successful()) {
            return [];
        }

        $certificates = [];
        foreach ($response->json() ?? [] as $keyId => $certificate) {
            $keyId = trim((string) $keyId);
            $certificate = trim((string) $certificate);

            if ($keyId === '' || $certificate === '' || ! str_contains($certificate, 'BEGIN CERTIFICATE')) {
                continue;
            }

            $certificates[$keyId] = $certificate;
        }

        if ($certificates !== []) {
            Cache::put('auth.google_public_certs', $certificates, now()->addHour());
        }

        return $certificates;
    }

    private function decodeJwtJsonSegment(string $segment): ?array
    {
        $decoded = $this->base64UrlDecode($segment);
        if ($decoded === null) {
            return null;
        }

        $payload = json_decode($decoded, true);

        return is_array($payload) ? $payload : null;
    }

    private function base64UrlDecode(string $value): ?string
    {
        $value = strtr($value, '-_', '+/');
        $padding = strlen($value) % 4;

        if ($padding > 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($value, true);

        return is_string($decoded) ? $decoded : null;
    }
}
