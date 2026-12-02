<?php

namespace App\Notifications\Auth;

use App\Support\BrandAssets;
use App\Support\Localization;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

// Sent synchronously (not queued) so the admin panel can report real
// delivery failures instead of claiming success while a job sits unprocessed.
class AdminPasswordResetLinkNotification extends ResetPassword
{
    public function __construct(string $token, ?string $notificationLocale = null)
    {
        parent::__construct($token);

        if ($notificationLocale !== null) {
            $this->locale($notificationLocale);
        }
    }

    public function toMail($notifiable): MailMessage
    {
        $locale = Localization::normalize((string) ($this->locale ?? app()->getLocale())) ?? Localization::defaultLocale();
        $resetUrl = url(
            Localization::path('/forgot-password/reset', $locale)
            .'?'.http_build_query([
                'token' => $this->token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], '', '&', PHP_QUERY_RFC3986),
        );
        $subject = __('auth.mail.password_reset_link_subject', [], $locale);
        $data = [
            'locale' => $locale,
            'appName' => config('app.name', 'EduGames.uz'),
            'logoUrl' => BrandAssets::logoWhiteUrl(),
            'subject' => $subject,
            'preheader' => __('auth.mail.password_reset_link_intro', [], $locale),
            'headerStyle' => 'purple',
            'headerCaption' => __('auth.account_security', [], $locale),
            'badge' => __('auth.password_update_badge', [], $locale),
            'headline' => __('auth.reset_password', [], $locale),
            'greeting' => __('auth.mail.password_reset_link_greeting', ['name' => $notifiable->name], $locale),
            'intro' => __('auth.mail.password_reset_link_intro', [], $locale),
            'actionText' => __('auth.mail.password_reset_link_action', [], $locale),
            'resetUrl' => $resetUrl,
            'expiresText' => __('auth.mail.password_reset_link_expires', [
                'minutes' => (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60),
            ], $locale),
            'passwordTip' => __('auth.reset_password_text', [], $locale),
            'ignoreText' => __('auth.mail.password_reset_link_ignore', [], $locale),
            'highlights' => [
                __('auth.quick_recovery', [], $locale),
                __('auth.strong_password', [], $locale),
                __('auth.account_protection', [], $locale),
            ],
            'supportLabel' => __('auth.support', [], $locale),
            'supportUrl' => Localization::configuredAbsoluteUrl(Localization::path('/support', $locale)),
            'footerText' => __('auth.mail.footer', [], $locale),
        ];

        return (new MailMessage)
            ->subject($subject)
            ->view('emails.auth.password-reset-link', $data)
            ->text('emails.auth.password-reset-link-text', $data);
    }
}
