<?php

namespace App\Services\Auth;

use App\Enums\MailSendResult;
use App\Models\User;
use App\Services\Mail\BrevoTransactionalMailService;
use App\Support\BrandAssets;
use App\Support\Localization;
use App\Support\SafeExternalFailure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class WelcomeMailService
{
    public function __construct(
        private readonly BrevoTransactionalMailService $mailer,
    ) {}

    public function send(User $user, ?string $locale = null): MailSendResult
    {
        $email = strtolower(trim((string) $user->email));
        if ($email === '') {
            return MailSendResult::Failed;
        }

        $locale = $locale ?: ($user->locale ?: config('app.locale'));
        $name = trim((string) ($user->name ?: $user->username ?: Str::before($email, '@')));
        $logoUrl = BrandAssets::logoWhiteUrl();
        $dashboardUrl = Localization::configuredAbsoluteUrl(Localization::path('/dashboard', $locale));
        $supportUrl = Localization::configuredAbsoluteUrl(Localization::path('/support', $locale));

        try {
            return $this->mailer->send(
                $email,
                $name,
                __('auth.mail.welcome_subject', [], $locale),
                'emails.auth.welcome',
                'emails.auth.welcome-text',
                [
                    'locale' => $locale,
                    'appName' => config('app.name', 'EduGames.uz'),
                    'logoUrl' => $logoUrl,
                    'subject' => __('auth.mail.welcome_subject', [], $locale),
                    'preheader' => __('auth.mail.welcome_preheader', [], $locale),
                    'headerCaption' => __('auth.learn_by_playing', [], $locale),
                    'headline' => __('auth.mail.welcome_headline', [], $locale),
                    'greeting' => __('auth.mail.greeting', ['name' => $name], $locale),
                    'accountReady' => __('auth.mail.welcome_account_ready', [], $locale),
                    'intro' => __('auth.mail.welcome_intro', [], $locale),
                    'featuresIntro' => __('auth.mail.welcome_features_intro', [], $locale),
                    'features' => __('auth.mail.welcome_features', [], $locale),
                    'ctaText' => __('auth.mail.welcome_cta', [], $locale),
                    'ctaUrl' => $dashboardUrl,
                    'supportText' => __('auth.mail.welcome_support', [], $locale),
                    'supportUrl' => $supportUrl,
                    'securityText' => __('auth.mail.welcome_security', [], $locale),
                    'thanksText' => __('auth.mail.welcome_thanks', [
                        'thanks' => __('notifications.common.thanks_choice', [], $locale),
                    ], $locale),
                    'signature' => __('auth.mail.welcome_signature', [], $locale),
                    'footerText' => __('auth.mail.footer', [], $locale),
                ],
            );
        } catch (Throwable $e) {
            Log::warning('welcome mail send failed', [
                'user_id' => $user->getKey(),
                ...SafeExternalFailure::context($e),
            ]);

            return MailSendResult::Failed;
        }
    }
}
