<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Notifications\Auth\AdminPanelPasswordResetNotification;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use SensitiveParameter;
use Throwable;

class AdminRequestPasswordReset extends RequestPasswordReset
{
    public function request(): void
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return;
        }

        $data = $this->form->getState();
        $failed = false;

        try {
            $status = Password::broker(Filament::getAuthPasswordBroker())->sendResetLink(
                $this->getCredentialsFromFormData($data),
                function (CanResetPassword $user, #[SensitiveParameter] string $token) use (&$failed): void {
                    if (! $user instanceof User || ! $user->canAccessPanel(Filament::getCurrentOrDefaultPanel())) {
                        return;
                    }

                    try {
                        $user->notify(new AdminPanelPasswordResetNotification(
                            $token,
                            Filament::getResetPasswordUrl($token, $user),
                            $user->preferredLocale(),
                        ));
                    } catch (Throwable $exception) {
                        // The notification is sent synchronously, so a transport
                        // failure lands here. Reporting success would leave the
                        // admin waiting for a link that was never sent.
                        report($exception);
                        $failed = true;
                    }
                },
            );
        } catch (Throwable $exception) {
            report($exception);
            $this->getMailFailureNotification()->send();

            return;
        }

        if ($failed) {
            $this->getMailFailureNotification()->send();

            return;
        }

        // Filament answers INVALID_USER with "we can't find a user with that
        // email address", which tells an anonymous caller which addresses hold
        // panel access. Every outcome except a transport failure and the rate
        // limit answers the same way; the real status goes to the log.
        if ($status !== Password::RESET_LINK_SENT) {
            Log::info('admin.password_reset.not_sent', ['status' => $status]);
        }

        $this->getSentNotification(Password::RESET_LINK_SENT)?->send();

        $this->form->fill();
    }

    private function getMailFailureNotification(): Notification
    {
        return Notification::make()
            ->title(__('auth.messages.mail_send_failed'))
            ->danger();
    }
}
