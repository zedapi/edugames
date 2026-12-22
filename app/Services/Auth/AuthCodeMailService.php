<?php

namespace App\Services\Auth;

use App\Enums\MailSendResult;
use App\Models\User;
use App\Services\Mail\BrevoTransactionalMailService;
use App\Support\BrandAssets;
use App\Support\Localization;
use App\Support\MailType;
use Illuminate\Support\Str;

class AuthCodeMailService
{
    public function __construct(
        private readonly BrevoTransactionalMailService $mailer,
    ) {}

    public function send(User $user, string $purpose, string $code, int $ttlMinutes, ?string $locale = null): MailSendResult
    {
        return $this->sendTo(
            (string) $user->email,
            (string) $user->name,
            $purpose,
            $code,
            $ttlMinutes,
            $locale ?: ($user->locale ?: config('app.locale'))
        );
    }

    public function sendTo(
        string $email,
        string $name,
        string $purpose,
        string $code,
        int $ttlMinutes,
        ?string $locale = null
    ): MailSendResult {
        $locale = $locale ?: config('app.locale');
        $recipientName = trim($name) !== '' ? trim($name) : Str::before($email, '@');
        $copy = $this->mailCopy($purpose, $locale);
        $supportUrl = Localization::configuredAbsoluteUrl(Localization::path('/support', $locale));
        $logoUrl = BrandAssets::logoWhiteUrl();

        return $this->mailer->send(
            $email,
            $recipientName,
            $copy['subject'],
            'emails.auth.code',
            'emails.auth.code-text',
            [
                'appName' => config('app.name', 'EduGames.uz'),
                'logoUrl' => $logoUrl,
                'locale' => $locale,
                'subject' => $copy['subject'],
                'preheader' => $copy['intro'],
                'headerStyle' => 'purple',
                'headerCaption' => __('auth.promo', [], $locale),
                'headline' => $copy['headline'],
                'purposeBadge' => $copy['badge'],
                'greeting' => __('auth.mail.greeting', ['name' => $recipientName], $locale),
                'intro' => $copy['intro'],
                'highlights' => $copy['highlights'],
                'codeLabel' => __('auth.mail.code_label', [], $locale),
                'code' => $code,
                'expiresText' => __('auth.mail.code_expires', ['minutes' => $ttlMinutes], $locale),
                'supportLabel' => __('auth.support', [], $locale),
                'supportUrl' => $supportUrl,
                'ignoreText' => __('auth.mail.ignore_notice', [], $locale),
                'footerText' => __('auth.mail.footer', [], $locale),
            ],
            MailType::AUTH_CODE,
            now()->addMinutes($ttlMinutes)->timestamp,
        );
    }

    private function mailCopy(string $purpose, string $locale): array
    {
        return match ($purpose) {
            AuthCodeService::PURPOSE_PASSWORD_RESET => [
                'subject' => __('auth.mail.password_reset_subject', [], $locale),
                'headline' => __('auth.reset_password', [], $locale),
                'intro' => __('auth.mail.password_reset_intro', [], $locale),
                'badge' => __('auth.password_update_badge', [], $locale),
                'highlights' => [
                    __('auth.quick_recovery', [], $locale),
                    __('auth.password_update_option', [], $locale),
                    __('auth.account_protection', [], $locale),
                ],
            ],
            AuthCodeService::PURPOSE_ACCOUNT_RESTORE => [
                'subject' => __('auth.mail.account_restore_subject', [], $locale),
                'headline' => __('auth.restore_account', [], $locale),
                'intro' => __('auth.mail.account_restore_intro', [], $locale),
                'badge' => __('auth.account_restore_badge', [], $locale),
                'highlights' => [
                    __('auth.one_time_secure_code', [], $locale),
                    __('auth.account_protection', [], $locale),
                    __('auth.security_check', [], $locale),
                ],
            ],
            AuthCodeService::PURPOSE_EMAIL_CHANGE => [
                'subject' => __('auth.mail.email_change_subject', [], $locale),
                'headline' => __('auth.confirm_new_email', [], $locale),
                'intro' => __('auth.mail.email_change_intro', [], $locale),
                'badge' => __('auth.confirmation', [], $locale),
                'highlights' => [
                    __('auth.quick_verification', [], $locale),
                    __('auth.one_time_secure_code', [], $locale),
                    __('auth.security_check', [], $locale),
                ],
            ],
            default => [
                'subject' => __('auth.mail.email_verification_subject', [], $locale),
                'headline' => __('auth.verify_email', [], $locale),
                'intro' => __('auth.mail.email_verification_intro', [], $locale),
                'badge' => __('auth.email_check', [], $locale),
                'highlights' => [
                    __('auth.quick_activation', [], $locale),
                    __('auth.one_time_secure_code', [], $locale),
                    __('auth.security_check', [], $locale),
                ],
            ],
        };
    }
}
