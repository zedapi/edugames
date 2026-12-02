<?php

namespace App\Notifications\Auth;

use App\Support\BrandAssets;
use App\Support\Localization;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

class AdminPanelSignInCodeNotification extends Notification
{
    public function __construct(
        #[SensitiveParameter]
        public string $code,
        public int $codeExpiryMinutes,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = Localization::normalize((string) ($this->locale ?? app()->getLocale())) ?? Localization::defaultLocale();
        $subject = __('auth.mail.admin_sign_in_code_subject', [], $locale);
        $intro = __('auth.mail.admin_sign_in_code_intro', [], $locale);
        $data = [
            'appName' => config('app.name', 'EduGames.uz'),
            'logoUrl' => BrandAssets::logoWhiteUrl(),
            'locale' => $locale,
            'subject' => $subject,
            'preheader' => $intro,
            'headerStyle' => 'purple',
            'headerCaption' => __('auth.account_security', [], $locale),
            'headline' => $subject,
            'purposeBadge' => __('auth.security_check', [], $locale),
            'greeting' => __('auth.mail.greeting', ['name' => (string) ($notifiable->name ?? '')], $locale),
            'intro' => $intro,
            'highlights' => [],
            'codeLabel' => __('auth.mail.code_label', [], $locale),
            'code' => $this->code,
            'expiresText' => __('auth.mail.code_expires', ['minutes' => $this->codeExpiryMinutes], $locale),
            'supportLabel' => __('auth.support', [], $locale),
            'supportUrl' => Localization::configuredAbsoluteUrl(Localization::path('/support', $locale)),
            'ignoreText' => __('auth.mail.admin_sign_in_code_ignore', [], $locale),
            'footerText' => __('auth.mail.footer', [], $locale),
        ];

        return (new MailMessage)
            ->subject($subject)
            ->view('emails.auth.code', $data)
            ->text('emails.auth.code-text', $data);
    }
}
