<?php

namespace App\Mail\Auth;

use App\Mail\Concerns\RetriesThroughMailOutage;
use App\Support\BrandAssets;
use App\Support\Localization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class EmailRebindAlertMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesThroughMailOutage, SerializesModels;

    /**
     * Only the masked new address is carried: the previous inbox is not proven
     * to still belong to the owner, so it never receives the full address.
     */
    public function __construct(
        public string $recipientName,
        public string $maskedEmail,
        public string $contentLocale,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('auth.mail.email_rebind_alert_subject', [], $this->contentLocale),
        );
    }

    public function content(): Content
    {
        $locale = $this->contentLocale;

        return new Content(
            view: 'emails.auth.email-rebind-alert',
            text: 'emails.auth.email-rebind-alert-text',
            with: [
                'locale' => $locale,
                'appName' => config('app.name', 'EduGames.uz'),
                'logoUrl' => BrandAssets::logoWhiteUrl(),
                'subject' => __('auth.mail.email_rebind_alert_subject', [], $locale),
                'preheader' => __('auth.mail.email_rebind_alert_preheader', [], $locale),
                'headerCaption' => __('auth.account_security', [], $locale),
                'badge' => __('auth.mail.email_rebind_alert_badge', [], $locale),
                'headline' => __('auth.mail.email_rebind_alert_headline', [], $locale),
                'greeting' => __('auth.mail.password_reset_link_greeting', ['name' => $this->recipientName], $locale),
                'intro' => __('auth.mail.email_rebind_alert_intro', ['email' => $this->maskedEmail], $locale),
                'securityNotice' => __('auth.mail.email_rebind_alert_security_notice', [], $locale),
                'nextStep' => __('auth.mail.email_rebind_alert_next_step', [], $locale),
                'supportLabel' => __('auth.support', [], $locale),
                'supportUrl' => Localization::configuredAbsoluteUrl(Localization::path('/support', $locale)),
                'footerText' => __('auth.mail.footer', [], $locale),
            ],
        );
    }
}
