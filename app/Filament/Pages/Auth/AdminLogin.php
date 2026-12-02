<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Services\Auth\AdminSecondFactorSession;
use App\Services\Auth\AuthenticatedSessionService;
use App\Services\Auth\AuthEventLogger;
use App\Services\Auth\AuthRateLimiterService;
use App\Services\Auth\RememberCookieLifetime;
use App\Services\Auth\UserAuthService;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class AdminLogin extends Login
{
    public function authenticate(): ?LoginResponse
    {
        $guard = Filament::auth();
        $rememberMinutes = max(1, (int) config('edugames.security.remember_me_days', 30)) * 24 * 60;

        // Laravel's default recaller runs for 400 days. The panel guard has to honour the
        // same remember_me_days policy the web guard already enforces.
        if ($guard instanceof SessionGuard) {
            $guard->setRememberDuration($rememberMinutes);
        }

        // The panel shares the public form's per-account failure budget: a spray from rotating
        // addresses burns no per-IP bucket, so the account bucket is the only ceiling it meets.
        $login = strtolower(trim((string) ($this->data['login'] ?? '')));
        $throttles = app(AuthRateLimiterService::class);

        if ($login !== '' && $throttles->accountIsLockedOut($login)) {
            throw ValidationException::withMessages([
                'data.login' => __('auth.messages.too_many_attempts', ['minutes' => 15]),
            ]);
        }

        Context::add(AuthenticatedSessionService::EXPLICIT_LOGIN_CONTEXT, true);

        try {
            $response = parent::authenticate();
        } catch (ValidationException $exception) {
            $failedCredentials = in_array(
                __('filament-panels::auth/pages/login.messages.failed'),
                $exception->validator->errors()->all(),
                true,
            );

            if ($login !== '' && $failedCredentials) {
                $throttles->recordFailedLogin($login);
                app(AuthEventLogger::class)->loginAttempt(
                    request(),
                    app(UserAuthService::class)->findLoginUser($login),
                    $login,
                    false,
                    'invalid_credentials',
                    'admin_panel',
                );
            } elseif ($login !== '' && $this->failedSecondFactor($exception)) {
                $throttles->recordFailedLogin($login);
                Log::warning('admin.mfa.failed', [
                    'user_id' => $this->getUserUndertakingMultiFactorAuthentication()?->getAuthIdentifier(),
                    'guard' => Filament::getAuthGuard(),
                ]);
            }

            throw $exception;
        } finally {
            Context::forget(AuthenticatedSessionService::EXPLICIT_LOGIN_CONTEXT);
        }

        // Filament answers its own rate limit (and an MFA challenge) with null and no sign-in.
        if ($response === null) {
            return null;
        }

        $user = Filament::auth()->user();

        if ($user instanceof User) {
            $secondFactor = app(AdminSecondFactorSession::class);

            if ($secondFactor->isRequired()) {
                $secondFactor->markPassed(session()->driver(), $user);
            }

            $throttles->clearLogin(request(), $user, $login);
            $markerIssued = $guard instanceof SessionGuard
                && app(RememberCookieLifetime::class)->issue($guard, $user, $rememberMinutes);

            if (! $markerIssued && (bool) ($this->data['remember'] ?? false)) {
                Log::warning('auth.remember_lifetime_marker_failed', [
                    'user_id' => $user->getKey(),
                    'guard' => Filament::getAuthGuard(),
                ]);
            }

            app(AuthenticatedSessionService::class)->finalizePanelLogin(request(), $user, $login !== '' ? $login : null);
        }

        return $response;
    }

    private function failedSecondFactor(ValidationException $exception): bool
    {
        if (blank($this->userUndertakingMultiFactorAuthentication)) {
            return false;
        }

        foreach (array_keys($exception->errors()) as $key) {
            if (str_starts_with((string) $key, 'data.multiFactor.')) {
                return true;
            }
        }

        return false;
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('login')
            ->label(__('auth.username').' / '.__('auth.email'))
            ->required()
            ->autocomplete('username')
            ->autofocus();
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.login' => __('filament-panels::auth/pages/login.messages.failed'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        $login = strtolower(trim((string) ($data['login'] ?? '')));

        return [
            str_contains($login, '@') ? 'email' : 'username' => $login,
            'password' => $data['password'],
        ];
    }
}
