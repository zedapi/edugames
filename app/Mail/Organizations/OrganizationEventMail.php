<?php

namespace App\Mail\Organizations;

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

/**
 * One mailable for every keyed organization event. The copy lives entirely in
 * `organization.notifications.*`, so the in-app notification and the e-mail always
 * say the same thing in the recipient's own locale.
 */
class OrganizationEventMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesThroughMailOutage, SerializesModels;

    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public User $target,
        public string $eventKey,
        public array $params,
        public string $ctaPath,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('organization.notifications.'.$this->eventKey.'_title', [], $this->resolvedLocale()),
        );
    }

    public function content(): Content
    {
        $locale = $this->resolvedLocale();
        $title = __('organization.notifications.'.$this->eventKey.'_title', [], $locale);

        return new Content(
            view: 'emails.organizations.event',
            text: 'emails.organizations.event-text',
            with: [
                'locale' => $locale,
                'appName' => config('app.name', 'EduGames.uz'),
                'logoUrl' => BrandAssets::logoWhiteUrl(),
                'subject' => $title,
                'preheader' => $title,
                'headerCaption' => __('billing.receipt.brand_tagline', [], $locale),
                'headline' => $title,
                'intro' => __('organization.notifications.'.$this->eventKey, $this->params, $locale),
                'ctaText' => __('organization.mail.event_cta', [], $locale),
                'ctaUrl' => Localization::configuredAbsoluteUrl(Localization::path($this->ctaPath, $locale)),
                'supportLabel' => __('billing.receipt.support', [], $locale),
                'supportUrl' => Localization::configuredAbsoluteUrl(Localization::path('/support', $locale)),
                'footerText' => __('auth.mail.footer', [], $locale),
            ],
        );
    }

    private function resolvedLocale(): string
    {
        return $this->target->preferredLocale();
    }
}
