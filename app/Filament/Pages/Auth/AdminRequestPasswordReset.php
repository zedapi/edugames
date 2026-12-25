<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Notifications\Auth\AdminPanelPasswordResetNotification;
use App\Support\SafeExternalFailure;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use SensitiveParameter;
use Throwable;

class AdminRequestPasswordReset extends RequestPasswordReset
{
    /**
     * The account is looked up and mailed after the response, so the answer and its timing are the
     * same for every address. A link that could not be sent is therefore reported to the log only.
     */
    public function request(): void
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return;
        }

        $credentials = $this->getCredentialsFromFormData($this->form->getState());
        $panel = Filament::getCurrentOrDefaultPanel();
        $broker = Filament::getAuthPasswordBroker();

        app()->terminating(static function () use ($credentials, $panel, $broker): void {
            self::sendLink($credentials, $panel, $broker);
        });

        $this->getSentNotification(Password::RESET_LINK_SENT)?->send();

        $this->form->fill();
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private static function sendLink(array $credentials, Panel $panel, ?string $brokerName): void
    {
        try {
            $broker = Password::broker($brokerName);
            $account = $broker instanceof PasswordBroker ? $broker->getUser($credentials) : null;

            if (! $account instanceof User || ! $account->canAccessPanel($panel)) {
                return;
            }

            $status = $broker->sendResetLink(
                $credentials,
                static function (CanResetPassword $user, #[SensitiveParameter] string $token) use ($panel): void {
                    if (! $user instanceof User) {
                        return;
                    }

                    $user->notify(new AdminPanelPasswordResetNotification(
                        $token,
                        $panel->getResetPasswordUrl($token, $user),
                        $user->preferredLocale(),
                    ));
                },
            );

            if ($status !== Password::RESET_LINK_SENT) {
                Log::info('admin.password_reset.not_sent', ['status' => $status]);
            }
        } catch (Throwable $exception) {
            report($exception);
            Log::error('admin.password_reset.send_failed', SafeExternalFailure::context($exception));
        }
    }
}
