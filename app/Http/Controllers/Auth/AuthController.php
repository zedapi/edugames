<?php

namespace App\Http\Controllers\Auth;

use App\Enums\MailSendResult;
use App\Exceptions\LegalArchiveUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePendingEmailRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResendVerificationCodeRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\VerifyCodeRequest;
use App\Jobs\CheckEmailDomainJob;
use App\Models\User;
use App\Services\Audit\UserAuditLogService;
use App\Services\Auth\AuthCodeService;
use App\Services\Auth\AuthenticatedSessionService;
use App\Services\Auth\AuthEventLogger;
use App\Services\Auth\AuthRateLimiterService;
use App\Services\Auth\DeviceSessionService;
use App\Services\Auth\RegistrationAvailability;
use App\Services\Auth\UserAuthService;
use App\Services\Auth\WelcomeMailService;
use App\Services\Billing\CheckoutService;
use App\Services\Games\GuestRoundQuota;
use App\Services\Legal\ConsentContext;
use App\Services\Profile\AccountRestoreService;
use App\Support\AccountDeletionWindow;
use App\Support\AnalyticsGoals;
use App\Support\Localization;
use App\Support\QueryParam;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthCodeService $codes,
        private readonly UserAuthService $users,
        private readonly AuthEventLogger $events,
        private readonly AuthRateLimiterService $throttles,
        private readonly DeviceSessionService $devices,
        private readonly AuthenticatedSessionService $authenticatedSessions,
        private readonly WelcomeMailService $welcomeMail,
        private readonly UserAuditLogService $audit,
        private readonly RegistrationAvailability $registration,
        private readonly GuestRoundQuota $guestQuota,
        private readonly AccountRestoreService $restores,
    ) {}

    public function showSignIn(Request $request, CheckoutService $checkout): View
    {
        return view('pages.auth.signin', [
            'title' => __('auth.sign_in'),
            'checkoutIntent' => $this->checkoutIntent($request, $checkout),
        ]);
    }

    /**
     * @return array{plan: ?string}|null
     */
    private function checkoutIntent(Request $request, CheckoutService $checkout): ?array
    {
        $intended = $request->session()->get('url.intended');

        if (! is_string($intended) || preg_match('#/checkout/?$#', (string) parse_url($intended, PHP_URL_PATH)) !== 1) {
            return null;
        }

        parse_str((string) parse_url($intended, PHP_URL_QUERY), $query);
        $code = is_string($query['plan'] ?? null) ? strtolower(trim($query['plan'])) : '';
        $plan = $code !== '' ? $checkout->paidPlans()->firstWhere('code', $code) : null;

        return ['plan' => $plan?->name];
    }

    public function showSignUp(): Response|View
    {
        if ($this->registration->disabled()) {
            return $this->registration->closedResponse();
        }

        return view('pages.auth.signup', ['title' => __('auth.sign_up')]);
    }

    public function showForgotPassword(): View
    {
        return view('pages.auth.forgot-password', ['title' => __('auth.password_recovery')]);
    }

    public function showForgotPasswordVerify(): RedirectResponse|View
    {
        $user = $this->pendingUser('auth.password_reset_user_id');
        $decoy = $this->decoyResendState();

        if (! $user && ! $decoy) {
            return redirect()->to(Localization::path('/forgot-password'));
        }

        // The decoy (unknown-email) flow has no user; mimic a freshly-issued
        // code's cooldown so the page is indistinguishable from a real attempt.
        $resendAvailableAt = $user
            ? $this->codes->nextResendAvailableAt($user, AuthCodeService::PURPOSE_PASSWORD_RESET)
            : now()->timestamp + $this->codes->secondsUntilResendFromState($decoy['count'], $decoy['at']);

        return view('pages.auth.verify-code', [
            'title' => __('auth.verify_code'),
            'resendUrl' => Localization::path('/forgot-password/resend'),
            'resendAvailableAt' => $resendAvailableAt,
        ]);
    }

    public function showForgotPasswordReset(Request $request): RedirectResponse|View
    {
        $resetEmail = strtolower(trim(QueryParam::string($request, 'email')));
        $resetToken = trim(QueryParam::string($request, 'token'));
        $hasResetLink = $resetEmail !== '' && $resetToken !== '';

        if (! $hasResetLink && ! session('auth.password_reset_verified_user_id')) {
            return redirect()->to(Localization::path('/forgot-password'));
        }

        return view('pages.auth.reset-password', [
            'title' => __('auth.reset_password'),
            'backUrl' => $hasResetLink
                ? Localization::path('/login')
                : Localization::path('/forgot-password/verify'),
            'resetEmail' => $hasResetLink ? $resetEmail : null,
            'resetToken' => $hasResetLink ? $resetToken : null,
        ]);
    }

    public function showRegisterVerify(): RedirectResponse|View
    {
        if (Auth::check()) {
            $authUser = Auth::user();

            if ($authUser->email_verified_at !== null) {
                return redirect()->to($this->users->afterLoginPath());
            }

            session(['auth.pending_verification_user_id' => $authUser->id]);

            return view('pages.auth.register-verify', [
                'title' => __('auth.verify_email'),
                'pendingEmail' => $authUser->email,
                'resendAvailableAt' => $this->codes->nextResendAvailableAt($authUser, AuthCodeService::PURPOSE_EMAIL_VERIFICATION),
            ]);
        }

        $pendingUser = $this->pendingUser('auth.pending_verification_user_id');
        if (! $pendingUser || $pendingUser->email_verified_at !== null) {
            session()->forget('auth.pending_verification_user_id');

            return redirect()->to(Localization::path('/register'));
        }

        return view('pages.auth.register-verify', [
            'title' => __('auth.verify_email'),
            'pendingEmail' => $this->pendingVerificationEmail($pendingUser),
            'resendAvailableAt' => $this->codes->nextResendAvailableAt($pendingUser, AuthCodeService::PURPOSE_EMAIL_VERIFICATION),
        ]);
    }

    public function login(LoginRequest $request): RedirectResponse
    {
        $login = strtolower(trim($request->string('username')->toString()));
        $user = $this->users->findLoginUser($login);

        if ($this->throttles->accountIsLockedOut($login)) {
            throw ValidationException::withMessages([
                'username' => __('auth.messages.too_many_attempts', ['minutes' => 15]),
            ]);
        }

        if (! $user) {
            // O-134: the resolver cannot see a closed account, so this is the only place the
            // holder's own password can still open one. A wrong password falls through to the
            // failure below and is recorded exactly as today, so the branch tells an attacker
            // who does not hold the password nothing new.
            $restore = $this->offerRestore($request, $login);

            if ($restore instanceof RedirectResponse) {
                return $restore;
            }
        }

        if (! $user || ! Hash::check($request->string('password')->toString(), $user->password)) {
            $this->throttles->recordFailedLogin($login);
            $this->events->loginAttempt(
                $request,
                $user,
                $login,
                false,
                'invalid_credentials',
                'password',
            );

            throw ValidationException::withMessages([
                'username' => __('auth.messages.invalid_credentials'),
            ]);
        }

        if ($user->isBanned()) {
            $this->events->loginAttempt($request, $user, $user->email, false, 'account_banned', 'password');

            throw ValidationException::withMessages([
                'username' => __('auth.messages.account_banned'),
            ]);
        }

        if ($user->email_verified_at === null) {
            session(['auth.pending_verification_user_id' => $user->id]);
            session()->forget('auth.pending_email_candidate');

            if ($this->codes->secondsUntilResend($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION) > 0) {
                $this->events->loginAttempt($request, $user, $user->email, false, 'email_not_verified', 'password');

                return redirect()->to(Localization::path('/register/verify'))
                    ->with('status', __('auth.messages.resend_cooldown'));
            }

            $issued = $this->codes->issue($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, app()->getLocale());

            if ($issued->isBlocked()) {
                $this->events->loginAttempt($request, $user, $user->email, false, 'email_not_verified', 'password');

                return redirect()->to(Localization::path('/register/verify'))
                    ->withErrors(['email' => __('auth.messages.email_cannot_receive_mail')]);
            }

            if (! $issued->isSent()) {
                return redirect()->to(Localization::path('/register/verify'))
                    ->withErrors(['code' => __('auth.messages.mail_send_failed')]);
            }

            $this->events->loginAttempt($request, $user, $user->email, false, 'email_not_verified', 'password');

            return redirect()->to(Localization::path('/register/verify'))
                ->with('status', __('auth.messages.verification_code_sent'));
        }

        if (Hash::needsRehash($user->password)) {
            $user->forceFill([
                'password' => Hash::make($request->string('password')->toString()),
            ])->save();
        }

        $this->loginUser(
            $request,
            $user,
            $request->boolean('remember'),
            'password',
            loginIdentifier: $login,
        );
        $this->throttles->clearLogin($request, $user, $login);

        return redirect()->intended($this->users->afterLoginPath());
    }

    public function register(RegisterRequest $request): RedirectResponse
    {
        // An unpublished or drifted legal archive is an operator fault, and the Google branch
        // already answers it as one (`GoogleAuthController::callback`). Uncaught here it reached
        // the applicant as a 500 on the one path every e-mail account takes.
        try {
            $user = $this->users->createPasswordUser(
                $request->validated(),
                ConsentContext::fromRequest($request, 'registration'),
            );
        } catch (LegalArchiveUnavailableException $exception) {
            Log::warning('auth.register.legal_archive_unavailable', ['exception' => $exception::class]);

            // A form-level key, not `email`: the fault is the operator's and names no field, and
            // the day this view gains an `@error` slot a field key would render under the address
            // the applicant typed. `google` is the same pseudo-field on the sibling path.
            return back()
                ->withInput($request->except(['password', 'password2']))
                ->withErrors(['registration' => __('auth.messages.registration_unavailable')]);
        }

        session(['auth.pending_verification_user_id' => $user->id]);
        session()->forget('auth.pending_email_candidate');

        CheckEmailDomainJob::dispatchFor((string) $user->email);

        $issued = $this->codes->issue($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, app()->getLocale());

        if ($issued->isBlocked()) {
            return redirect()->to(Localization::path('/register/verify'))
                ->withErrors(['email' => __('auth.messages.email_cannot_receive_mail')]);
        }

        if (! $issued->isSent()) {
            return redirect()->to(Localization::path('/register/verify'))
                ->withErrors(['code' => __('auth.messages.verification_send_failed')]);
        }

        $this->throttles->clearRegister($request, $user);

        return redirect()->to(Localization::path('/register/verify'))
            ->with('status', __('auth.messages.verification_code_sent'));
    }

    public function resendRegisterCode(ResendVerificationCodeRequest $request): RedirectResponse
    {
        $user = $this->pendingUser('auth.pending_verification_user_id');

        if (! $user || $user->email_verified_at !== null) {
            return redirect()->to(Localization::path('/register'));
        }

        $wait = $this->codes->secondsUntilResend($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION);
        if ($wait > 0) {
            return back()
                ->with('auth_resend_until', now()->addSeconds($wait)->timestamp)
                ->withErrors(['code' => __('auth.messages.resend_cooldown')]);
        }

        $issued = $this->codes->issueToRecipient($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, $this->pendingVerificationEmail($user), (string) $user->name, app()->getLocale());

        if ($issued->isBlocked()) {
            return back()->withErrors(['email' => __('auth.messages.email_cannot_receive_mail')]);
        }

        if (! $issued->isSent()) {
            return back()->withErrors(['code' => __('auth.messages.mail_send_failed')]);
        }

        return back()->with('status', __('auth.messages.verification_code_sent'));
    }

    public function changeRegisterEmail(ChangePendingEmailRequest $request): RedirectResponse
    {
        $user = $this->pendingUser('auth.pending_verification_user_id');

        if (! $user || $user->email_verified_at !== null) {
            return redirect()->to(Localization::path('/register'));
        }

        $candidate = $request->string('email')->toString();

        $wait = $this->codes->secondsUntilResend($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION);
        if ($wait > 0) {
            return back()
                ->withInput()
                ->with('auth_resend_until', now()->addSeconds($wait)->timestamp)
                ->withErrors(['email' => __('auth.messages.resend_cooldown')]);
        }

        CheckEmailDomainJob::dispatchFor($candidate);

        $issued = $this->codes->issueToRecipient($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, $candidate, (string) $user->name, app()->getLocale());

        if ($issued->isBlocked()) {
            return back()->withInput()->withErrors(['email' => __('auth.messages.email_cannot_receive_mail')]);
        }

        if (! $issued->isSent()) {
            return back()->withInput()->withErrors(['email' => __('auth.messages.mail_send_failed')]);
        }

        if ($candidate === strtolower((string) $user->email)) {
            session()->forget('auth.pending_email_candidate');
        } else {
            session(['auth.pending_email_candidate' => ['user_id' => (int) $user->getKey(), 'email' => $candidate]]);
            $this->audit->recordAction($user, 'register.email_change.requested', $request, [
                'target_email_hash' => hash('sha256', $candidate),
            ]);
        }

        return back()->with('status', __('auth.messages.verification_code_sent'));
    }

    public function resendForgotPasswordCode(ResendVerificationCodeRequest $request): RedirectResponse
    {
        $user = $this->pendingUser('auth.password_reset_user_id');

        if (! $user) {
            $decoy = $this->decoyResendState();

            if (! $decoy) {
                return redirect()->to(Localization::path('/forgot-password'));
            }

            // Decoy resend: enforce the same progressive cooldown and reply with
            // the same neutral "code sent" message as the real flow, but without
            // sending anything — the resend step must not leak email existence.
            $wait = $this->codes->secondsUntilResendFromState($decoy['count'], $decoy['at']);
            if ($wait > 0) {
                return back()
                    ->with('auth_resend_until', now()->addSeconds($wait)->timestamp)
                    ->withErrors(['code' => __('auth.messages.resend_cooldown')]);
            }

            session(['auth.password_reset_decoy' => [
                'count' => $decoy['count'] + 1,
                'at' => now()->timestamp,
            ]]);

            return back()->with('status', __('auth.messages.password_reset_code_sent'));
        }

        $wait = $this->codes->secondsUntilResend($user, AuthCodeService::PURPOSE_PASSWORD_RESET);
        if ($wait > 0) {
            return back()
                ->with('auth_resend_until', now()->addSeconds($wait)->timestamp)
                ->withErrors(['code' => __('auth.messages.resend_cooldown')]);
        }

        if ($this->codes->issue($user, AuthCodeService::PURPOSE_PASSWORD_RESET, app()->getLocale()) === MailSendResult::Failed) {
            return back()->withErrors(['code' => __('auth.messages.mail_send_failed')]);
        }

        return back()->with('status', __('auth.messages.password_reset_code_sent'));
    }

    public function verifyRegister(VerifyCodeRequest $request): RedirectResponse
    {
        $user = $this->pendingUser('auth.pending_verification_user_id');

        if (! $user) {
            return redirect()->to(Localization::path('/register'))
                ->withErrors(['code' => __('auth.messages.verification_session_expired')]);
        }

        $email = $this->pendingVerificationEmail($user);
        $previousEmail = strtolower((string) $user->email);

        if (! $this->codes->consume($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION, $request->string('code')->toString(), $email)) {
            return back()->withErrors(['code' => __('auth.messages.invalid_or_expired_code')]);
        }

        try {
            $user->forceFill([
                'email' => $email,
                'email_verified_at' => now(),
            ])->save();
        } catch (QueryException) {
            session()->forget('auth.pending_email_candidate');

            return back()->withErrors(['email' => __('auth.validation.email_taken_at_verify')]);
        }

        if ($email !== $previousEmail) {
            $this->audit->recordAction($user, 'register.email_change.verified', $request, [
                'previous_email_hash' => hash('sha256', $previousEmail),
                'target_email_hash' => hash('sha256', $email),
            ]);
        }

        session()->forget(['auth.pending_verification_user_id', 'auth.pending_email_candidate']);

        $this->loginUser($request, $user, false, 'registration', true);
        $this->throttles->clearRegister($request, $user);
        $this->welcomeMail->send($user->refresh(), app()->getLocale());

        $this->guestQuota->recordRegistration($request);
        AnalyticsGoals::queue(AnalyticsGoals::REGISTER_COMPLETE);

        return redirect()->intended($this->users->afterLoginPath())
            ->with('status', __('auth.messages.email_verified'));
    }

    public function forgotPassword(ForgotPasswordRequest $request): RedirectResponse
    {
        session()->forget([
            'auth.password_reset_user_id',
            'auth.password_reset_verified_user_id',
            'auth.password_reset_decoy',
        ]);

        $user = $this->users->findPasswordResetUser($request->string('email')->toString());

        if ($user) {
            session(['auth.password_reset_user_id' => $user->id]);

            // Best-effort delivery. A failure is deliberately NOT surfaced to the
            // client so the response is byte-for-byte identical whether or not the
            // account exists — this is what prevents account enumeration.
            $this->codes->issue($user, AuthCodeService::PURPOSE_PASSWORD_RESET, app()->getLocale());
        } else {
            // Unknown email: walk an identical-looking decoy flow (same redirect,
            // message, verify page, cooldown and "invalid code" behaviour) so a
            // response never reveals which emails are registered.
            session(['auth.password_reset_decoy' => ['count' => 1, 'at' => now()->timestamp]]);
        }

        return redirect()->to(Localization::path('/forgot-password/verify'))
            ->with('status', __('auth.messages.password_reset_code_sent'));
    }

    public function verifyForgotPassword(VerifyCodeRequest $request): RedirectResponse
    {
        $user = $this->pendingUser('auth.password_reset_user_id');

        if (! $user) {
            // Decoy flow (unknown email): behave exactly like a wrong code so the
            // outcome never discloses whether the email is registered. A decoy can
            // never produce a verified user, so a reset is impossible here.
            if ($this->decoyResendState()) {
                return back()->withErrors(['code' => __('auth.messages.invalid_or_expired_code')]);
            }

            return redirect()->to(Localization::path('/forgot-password'))
                ->withErrors(['code' => __('auth.messages.verification_session_expired')]);
        }

        if (! $this->codes->consume($user, AuthCodeService::PURPOSE_PASSWORD_RESET, $request->string('code')->toString())) {
            return back()->withErrors(['code' => __('auth.messages.invalid_or_expired_code')]);
        }

        // The verified grant is a one-time, short-lived capability: it must not
        // outlive the OTP's own TTL and must die with the pre-verification session ID.
        $request->session()->regenerate();
        session([
            'auth.password_reset_verified_user_id' => $user->id,
            'auth.password_reset_grant' => [
                'nonce' => Str::random(40),
                'expires_at' => now()->addMinutes($this->passwordResetGrantTtlMinutes())->getTimestamp(),
            ],
        ]);
        session()->forget('auth.password_reset_decoy');

        return redirect()->to(Localization::path('/forgot-password/reset'))
            ->with('status', __('auth.messages.password_reset_code_verified'));
    }

    public function resetPassword(ResetPasswordRequest $request): RedirectResponse
    {
        $resetEmail = strtolower(trim($request->string('email')->toString()));
        $resetToken = trim($request->string('token')->toString());

        if ($resetEmail !== '' && $resetToken !== '') {
            $status = Password::broker(config('auth.defaults.passwords'))->reset(
                [
                    'email' => $resetEmail,
                    'token' => $resetToken,
                    'password' => $request->string('password')->toString(),
                ],
                function (User $user, string $password) use ($request): void {
                    $this->users->updatePassword($user, $password);
                    $this->devices->revokeAllSessionsForUser($user);
                    $this->audit->recordAction($user, 'auth.password.changed', $request, [
                        'flow' => 'reset_link',
                    ]);
                },
            );

            if ($status !== Password::PASSWORD_RESET) {
                return back()
                    ->withInput($request->except(['password', 'password2', 'g-recaptcha-response']))
                    ->withErrors([
                        'email' => match ($status) {
                            Password::INVALID_TOKEN, Password::INVALID_USER => __('auth.messages.invalid_or_expired_reset_link'),
                            default => __('auth.messages.mail_send_failed'),
                        },
                    ]);
            }

            $user = User::query()->where('email', $resetEmail)->firstOrFail();

            session()->forget(['auth.password_reset_user_id', 'auth.password_reset_verified_user_id']);
            $this->loginUser($request, $user->refresh(), false, 'password_reset_link');
            $this->throttles->clearPasswordReset($request, $user);

            return redirect()->to($this->users->afterLoginPath())
                ->with('status', __('auth.messages.password_updated'));
        }

        $user = $this->pendingUser('auth.password_reset_verified_user_id');

        if (! $user || ! $this->consumePasswordResetGrant()) {
            session()->forget(['auth.password_reset_user_id', 'auth.password_reset_verified_user_id', 'auth.password_reset_grant']);

            return redirect()->to(Localization::path('/forgot-password'))
                ->withErrors(['password' => __('auth.messages.verification_session_expired')]);
        }

        $this->users->updatePassword($user, $request->string('password')->toString());
        $this->devices->revokeAllSessionsForUser($user);
        $this->audit->recordAction($user, 'auth.password.changed', $request, [
            'flow' => 'reset_code',
        ]);
        session()->forget(['auth.password_reset_user_id', 'auth.password_reset_verified_user_id', 'auth.password_reset_grant']);

        // Do NOT auto-login after a self-service reset — send the user to the login
        // page so they sign in with the new password.
        $this->throttles->clearPasswordReset($request, $user);

        return redirect()->to(Localization::path('/login'))
            ->with('status', __('auth.messages.password_updated'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->authenticatedSessions->signOut($request);

        return redirect()->to(Localization::path('/login'))
            ->with('status', __('auth.messages.logged_out'));
    }

    private function pendingVerificationEmail(User $user): string
    {
        $candidate = session('auth.pending_email_candidate');

        if (is_array($candidate)
            && (int) ($candidate['user_id'] ?? 0) === (int) $user->getKey()
            && is_string($candidate['email'] ?? null)
            && $candidate['email'] !== '') {
            return $candidate['email'];
        }

        return strtolower((string) $user->email);
    }

    private function pendingUser(string $sessionKey): ?User
    {
        $id = (int) session($sessionKey, 0);

        return $id > 0 ? User::find($id) : null;
    }

    private function passwordResetGrantTtlMinutes(): int
    {
        return max(1, (int) config('edugames.auth.verification_code_ttl_minutes', 15));
    }

    /**
     * Atomically consume the one-time verified-reset grant. Cache::add() succeeds
     * for exactly one caller per nonce, so a replayed or parallel reset request
     * (even reusing a hijacked session) cannot pass twice.
     */
    private function consumePasswordResetGrant(): bool
    {
        $grant = session('auth.password_reset_grant');
        $nonce = is_array($grant) ? (string) ($grant['nonce'] ?? '') : '';
        $expiresAt = is_array($grant) ? (int) ($grant['expires_at'] ?? 0) : 0;

        if ($nonce === '' || $expiresAt <= now()->getTimestamp()) {
            return false;
        }

        return Cache::add(
            'auth.password_reset_grant:'.$nonce,
            1,
            now()->addMinutes($this->passwordResetGrantTtlMinutes()),
        );
    }

    /**
     * Normalised decoy resend state for the unknown-email password-reset flow.
     *
     * @return array{count:int,at:int}|null
     */
    private function decoyResendState(): ?array
    {
        $state = session('auth.password_reset_decoy');

        if (! is_array($state)) {
            return null;
        }

        return [
            'count' => max(1, (int) ($state['count'] ?? 1)),
            'at' => (int) ($state['at'] ?? 0),
        ];
    }

    public function showAccountRestore(): RedirectResponse|View
    {
        $user = $this->pendingRestoreUser();

        if (! $user instanceof User) {
            return redirect()->to(Localization::path('/login'));
        }

        $viaGoogle = is_array(session('auth.pending_restore_google'));

        return view('pages.auth.restore-account', [
            'title' => __('auth.restore_account'),
            'viaGoogle' => $viaGoogle,
            'expiresAt' => $this->restores->expiresAt($user),
            'resendAvailableAt' => $viaGoogle
                ? 0
                : $this->codes->nextResendAvailableAt($user, AuthCodeService::PURPOSE_ACCOUNT_RESTORE),
        ]);
    }

    public function verifyAccountRestore(VerifyCodeRequest $request): RedirectResponse
    {
        $user = $this->pendingRestoreUser();

        if (! $user instanceof User) {
            return redirect()->to(Localization::path('/login'))
                ->withErrors(['code' => __('auth.messages.verification_session_expired')]);
        }

        if (! $this->codes->consume($user, AuthCodeService::PURPOSE_ACCOUNT_RESTORE, $request->string('code')->toString())) {
            return back()->withErrors(['code' => __('auth.messages.invalid_or_expired_code')]);
        }

        $restored = $this->restores->restore($user, AccountRestoreService::VIA_PASSWORD);

        if (! $restored instanceof User) {
            session()->forget(['auth.pending_restore_user_id', 'auth.pending_restore_google']);

            return redirect()->to(Localization::path('/login'))
                ->withErrors(['username' => __('auth.messages.account_restore_expired')]);
        }

        session()->forget(['auth.pending_restore_user_id', 'auth.pending_restore_google']);

        // SEC-03: the account comes back either way, but a banned or unverified one gets no
        // session from this door; `login()` refuses the same two states inline.
        $this->users->ensureCanLogin($restored);

        $request->session()->regenerate();

        $this->loginUser($request, $restored, false, 'password');
        $this->audit->recordAction($restored, 'profile.account.restored', $request, [
            'via' => AccountRestoreService::VIA_PASSWORD,
        ]);

        return redirect()->to($this->users->afterLoginPath())
            ->with('status', __('auth.messages.account_restored'));
    }

    public function resendAccountRestoreCode(ResendVerificationCodeRequest $request): RedirectResponse
    {
        $user = $this->pendingRestoreUser();

        if (! $user instanceof User) {
            return redirect()->to(Localization::path('/login'));
        }

        if ($this->codes->secondsUntilResend($user, AuthCodeService::PURPOSE_ACCOUNT_RESTORE) > 0) {
            return back()->with('status', __('auth.messages.resend_cooldown'));
        }

        $issued = $this->codes->issue($user, AuthCodeService::PURPOSE_ACCOUNT_RESTORE, app()->getLocale());

        if (! $issued->isSent()) {
            return back()->withErrors(['code' => __('auth.messages.mail_send_failed')]);
        }

        return back()->with('status', __('auth.messages.account_restore_code_sent'));
    }

    /**
     * The Google door: the OAuth flow already proved control of the address, so the restore is
     * confirmed here and the sign-in starts again, where the service that owns linking creates
     * the `social_accounts` row the close removed.
     */
    public function confirmGoogleRestore(Request $request): RedirectResponse
    {
        $user = $this->pendingRestoreUser();

        if (! $user instanceof User || ! is_array(session('auth.pending_restore_google'))) {
            return redirect()->to(Localization::path('/login'));
        }

        $restored = $this->restores->restore($user, AccountRestoreService::VIA_GOOGLE);

        session()->forget(['auth.pending_restore_user_id', 'auth.pending_restore_google']);

        if (! $restored instanceof User) {
            return redirect()->to(Localization::path('/login'))
                ->withErrors(['username' => __('auth.messages.account_restore_expired')]);
        }

        $this->audit->recordAction($restored, 'profile.account.restored', $request, [
            'via' => AccountRestoreService::VIA_GOOGLE,
        ]);

        return redirect()->to('/auth/google/redirect?action=login')
            ->with('status', __('auth.messages.account_restored_sign_in'));
    }

    /**
     * Issues a restore code when the login names a closed account inside its window and the
     * password verifies. Null for every other case, so the caller's own failure path answers.
     */
    private function offerRestore(Request $request, string $login): ?RedirectResponse
    {
        if (! AccountDeletionWindow::enabled()) {
            return null;
        }

        $closed = $this->users->findClosedLoginUser($login);

        if (! $this->restores->restorable($closed)
            || ! Hash::check($request->string('password')->toString(), (string) $closed?->password)) {
            return null;
        }

        // SEC-04: a fixated session must not carry a grant that un-deletes someone's account.
        session()->migrate(true);
        session(['auth.pending_restore_user_id' => $closed->getKey()]);
        session()->forget('auth.pending_restore_google');

        if ($this->codes->secondsUntilResend($closed, AuthCodeService::PURPOSE_ACCOUNT_RESTORE) > 0) {
            return redirect()->to(Localization::path('/account/restore'))
                ->with('status', __('auth.messages.resend_cooldown'));
        }

        $issued = $this->codes->issue($closed, AuthCodeService::PURPOSE_ACCOUNT_RESTORE, app()->getLocale());

        if (! $issued->isSent()) {
            return redirect()->to(Localization::path('/account/restore'))
                ->withErrors(['code' => __('auth.messages.mail_send_failed')]);
        }

        return redirect()->to(Localization::path('/account/restore'))
            ->with('status', __('auth.messages.account_restore_code_sent'));
    }

    private function pendingRestoreUser(): ?User
    {
        $id = (int) session('auth.pending_restore_user_id', 0);

        if ($id < 1) {
            return null;
        }

        $user = User::onlyTrashed()->whereKey($id)->first();

        return $this->restores->restorable($user) ? $user : null;
    }

    private function loginUser(
        Request $request,
        User $user,
        bool $remember,
        string $authMethod,
        bool $initialRegistration = false,
        ?string $loginIdentifier = null,
    ): void {
        $this->authenticatedSessions->login(
            $request,
            $user,
            $remember,
            $authMethod,
            $initialRegistration,
            $loginIdentifier,
        );
    }
}
