<?php

namespace App\Services\Auth;

use App\Enums\MailSendResult;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Services\Mail\BrevoTransactionalMailService;
use App\Support\BrandAssets;
use App\Support\Localization;
use App\Support\PlaceholderEmail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class VerificationReminderMailService
{
    public const DISOWNED_ADDRESS_ACTION = 'register.email_change.requested';

    public function __construct(
        private readonly BrevoTransactionalMailService $mailer,
    ) {}

    /**
     * Every refusal lives here and not in the caller: this is a public sender, and a
     * second caller must not be able to mail an account the reminder may never reach.
     */
    public function refusalReason(User $user): ?string
    {
        $email = strtolower(trim((string) $user->email));

        if ($email === '') {
            return 'no_address';
        }

        if (PlaceholderEmail::isUndeliverable($email)) {
            return 'undeliverable_address';
        }

        if ($user->email_verified_at !== null) {
            return 'already_verified';
        }

        if ($user->registered_via !== 'email') {
            return 'not_an_email_signup';
        }

        if ($user->isBanned() || $user->self_erased_at !== null || $user->trashed()) {
            return 'account_closed';
        }

        if (EmailSuppression::suppresses($email)) {
            return 'suppressed';
        }

        if ($user->consents()->doesntExist()) {
            return 'no_registration_consent';
        }

        if (UserAuditLog::query()
            ->where('user_id', $user->getKey())
            ->where('action', self::DISOWNED_ADDRESS_ACTION)
            ->exists()) {
            return 'address_disowned';
        }

        return null;
    }

    public function send(User $user, int $stage, ?string $locale = null): MailSendResult
    {
        if ($this->refusalReason($user) !== null) {
            return MailSendResult::Blocked;
        }

        $email = strtolower(trim((string) $user->email));
        $locale = $locale ?: ($user->locale ?: config('app.locale'));
        $name = trim((string) ($user->name ?: $user->username ?: Str::before($email, '@')));
        $loginUrl = Localization::configuredAbsoluteUrl(Localization::path('/login', $locale));
        $supportUrl = Localization::configuredAbsoluteUrl(Localization::path('/support', $locale));
        $last = $stage >= 2;
        $subject = __($last ? 'auth.mail.verify_reminder_subject_second' : 'auth.mail.verify_reminder_subject', [], $locale);

        try {
            return $this->mailer->send(
                $email,
                $name,
                $subject,
                'emails.auth.verify-reminder',
                'emails.auth.verify-reminder-text',
                [
                    'locale' => $locale,
                    'appName' => config('app.name', 'EduGames.uz'),
                    'logoUrl' => BrandAssets::logoWhiteUrl(),
                    'subject' => $subject,
                    'preheader' => __($last ? 'auth.mail.verify_reminder_preheader_second' : 'auth.mail.verify_reminder_preheader', [], $locale),
                    'headerStyle' => 'purple',
                    'headerCaption' => __('auth.learn_by_playing', [], $locale),
                    'headline' => __($last ? 'auth.mail.verify_reminder_headline_second' : 'auth.mail.verify_reminder_headline', [], $locale),
                    'greeting' => __('auth.mail.greeting', ['name' => $name], $locale),
                    'intro' => __($last ? 'auth.mail.verify_reminder_intro_second' : 'auth.mail.verify_reminder_intro', [], $locale),
                    'stepsIntro' => __('auth.mail.verify_reminder_steps_intro', [], $locale),
                    'steps' => __('auth.mail.verify_reminder_steps', [], $locale),
                    'ctaText' => __('auth.mail.verify_reminder_cta', [], $locale),
                    'ctaUrl' => $loginUrl,
                    'addressNote' => __('auth.mail.verify_reminder_address_note', ['email' => $email], $locale),
                    'supportLabel' => __('auth.support', [], $locale),
                    'supportUrl' => $supportUrl,
                    'ignoreText' => __('auth.mail.verify_reminder_ignore', [], $locale),
                    'footerText' => __('auth.mail.footer', [], $locale),
                ],
            );
        } catch (Throwable $e) {
            Log::warning('auth.verification_reminder.send_failed', [
                'user_id' => $user->getKey(),
                'stage' => $stage,
                'error_type' => $e::class,
            ]);

            return MailSendResult::Failed;
        }
    }
}
