<?php

namespace App\Mail\Auth;

use App\Mail\Concerns\RetriesThroughMailOutage;
use App\Models\User;
use App\Support\BrandAssets;
use App\Support\Localization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class AdminAccountStateChangedMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesThroughMailOutage, SerializesModels;

    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public User $target,
        public string $titleKey,
        public string $messageKey,
        public array $params,
    ) {}

    public function envelope(): Envelope
    {
        $locale = $this->target->preferredLocale();

        return new Envelope(
            subject: __($this->titleKey, $this->params, $locale),
        );
    }

    public function content(): Content
    {
        $locale = $this->target->preferredLocale();
        $name = trim((string) ($this->target->name ?: $this->target->username ?: Str::before((string) $this->target->email, '@')));

        return new Content(
            view: 'emails.auth.admin-account-state-changed',
            text: 'emails.auth.admin-account-state-changed-text',
            with: [
                'locale' => $locale,
                'appName' => config('app.name', 'EduGames.uz'),
                'logoUrl' => BrandAssets::logoWhiteUrl(),
                'subject' => __($this->titleKey, $this->params, $locale),
                'preheader' => __($this->messageKey, $this->params, $locale),
                'headerCaption' => __('auth.account_security', [], $locale),
                'headline' => __($this->titleKey, $this->params, $locale),
                'greeting' => __('auth.mail.password_reset_link_greeting', ['name' => $name], $locale),
                'body' => __($this->messageKey, $this->params, $locale),
                'supportLabel' => __('auth.support', [], $locale),
                'supportUrl' => Localization::configuredAbsoluteUrl(Localization::path('/support', $locale)),
                'footerText' => __('auth.mail.footer', [], $locale),
            ],
        );
    }
}
