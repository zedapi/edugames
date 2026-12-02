<?php

namespace App\Mail\Auth;

use App\Models\User;
use App\Support\BrandAssets;
use App\Support\Localization;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class AdminPasswordChangedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $target,
        public User $actor,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('auth.mail.admin_password_changed_subject', [], $this->target->preferredLocale()),
        );
    }

    public function content(): Content
    {
        $locale = $this->target->preferredLocale();
        $name = trim((string) ($this->target->name ?: $this->target->username ?: Str::before((string) $this->target->email, '@')));
        // Never the admin's email: it tells the recipient nothing they can act
        // on and hands out a staff address. users.name is NOT NULL and every
        // write path requires it, so the role label is a belt-and-braces guard
        // against a legacy row rather than an expected branch.
        $actorName = trim((string) ($this->actor->name ?: __('notifications.senders.admin', [], $locale)));
        $supportUrl = Localization::configuredAbsoluteUrl(Localization::path('/support', $locale));

        return new Content(
            view: 'emails.auth.admin-password-changed',
            text: 'emails.auth.admin-password-changed-text',
            with: [
                'locale' => $locale,
                'appName' => config('app.name', 'EduGames.uz'),
                'logoUrl' => BrandAssets::logoWhiteUrl(),
                'subject' => __('auth.mail.admin_password_changed_subject', [], $locale),
                'preheader' => __('auth.mail.admin_password_changed_preheader', [], $locale),
                'headerCaption' => __('auth.account_security', [], $locale),
                'badge' => __('auth.mail.admin_password_changed_badge', [], $locale),
                'headline' => __('auth.mail.admin_password_changed_headline', [], $locale),
                'greeting' => __('auth.mail.password_reset_link_greeting', ['name' => $name], $locale),
                'intro' => __('auth.mail.admin_password_changed_intro', ['actor' => $actorName], $locale),
                'securityNotice' => __('auth.mail.admin_password_changed_security_notice', [], $locale),
                'nextStep' => __('auth.mail.admin_password_changed_next_step', [], $locale),
                'supportLabel' => __('auth.support', [], $locale),
                'supportUrl' => $supportUrl,
                'footerText' => __('auth.mail.footer', [], $locale),
            ],
        );
    }
}
