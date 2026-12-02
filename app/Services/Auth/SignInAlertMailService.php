<?php

namespace App\Services\Auth;

use App\Enums\MailSendResult;
use App\Models\User;
use App\Services\Mail\BrevoTransactionalMailService;
use App\Support\BrandAssets;
use App\Support\Localization;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SignInAlertMailService
{
    public function __construct(
        private readonly BrevoTransactionalMailService $mailer,
    ) {}

    /**
     * @param  array<string, string>  $context
     */
    public function send(User $user, array $context, bool $isNewDevice): MailSendResult
    {
        $email = strtolower(trim((string) $user->email));

        if ($email === '' || $user->email_verified_at === null) {
            return MailSendResult::Failed;
        }

        $locale = Localization::normalize($user->preferredLocale()) ?? Localization::defaultLocale();
        $name = trim((string) ($user->name ?: $user->username ?: Str::before($email, '@')));
        $variant = $isNewDevice ? 'new_device' : 'new_location';
        $subject = __('auth.mail.sign_in_alert.'.$variant.'_subject', [], $locale);
        $sessionsUrl = Localization::configuredAbsoluteUrl(Localization::path('/profile', $locale)).'#sessions';

        try {
            return $this->mailer->send(
                $email,
                $name,
                $subject,
                'emails.auth.sign-in-alert',
                'emails.auth.sign-in-alert-text',
                [
                    'locale' => $locale,
                    'appName' => config('app.name', 'EduGames.uz'),
                    'logoUrl' => BrandAssets::logoWhiteUrl(),
                    'subject' => $subject,
                    'preheader' => __('auth.mail.sign_in_alert.'.$variant.'_preheader', [], $locale),
                    'headerCaption' => __('auth.learn_by_playing', [], $locale),
                    'badge' => __('auth.mail.sign_in_alert.badge', [], $locale),
                    'headline' => __('auth.mail.sign_in_alert.'.$variant.'_headline', [], $locale),
                    'greeting' => __('auth.mail.greeting', ['name' => $name], $locale),
                    'intro' => __('auth.mail.sign_in_alert.'.$variant.'_intro', [], $locale),
                    'rows' => [
                        ['label' => __('auth.mail.sign_in_alert.browser_label', [], $locale), 'value' => (string) ($context['device'] ?? '')],
                        ['label' => __('auth.mail.sign_in_alert.location_label', [], $locale), 'value' => (string) ($context['location'] ?? '')],
                        ['label' => __('auth.mail.sign_in_alert.time_label', [], $locale), 'value' => (string) ($context['time'] ?? '')],
                    ],
                    'recognizedText' => __('auth.mail.sign_in_alert.recognized', [], $locale),
                    'securityNotice' => __('auth.mail.sign_in_alert.security_notice', [], $locale),
                    'ctaText' => __('auth.mail.sign_in_alert.cta', [], $locale),
                    'ctaUrl' => $sessionsUrl,
                    'footerText' => __('auth.mail.footer', [], $locale),
                ],
            );
        } catch (Throwable $e) {
            Log::warning('auth.sign_in_alert_mail_failed', [
                'user_id' => $user->getKey(),
                'exception' => $e::class,
            ]);

            return MailSendResult::Failed;
        }
    }
}
