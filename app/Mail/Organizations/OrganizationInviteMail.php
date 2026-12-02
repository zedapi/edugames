<?php

namespace App\Mail\Organizations;

use App\Models\OrganizationInvite;
use App\Support\BrandAssets;
use App\Support\Localization;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Deliberately not `ShouldQueue`: `SendOrganizationInviteEmailJob` already provides
 * the queue, and a queueable mailable sent from inside it would serialize the raw
 * invite token into `jobs` a second time and into `failed_jobs` indefinitely — the
 * table stores only its SHA-256 digest for exactly that reason.
 */
class OrganizationInviteMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public OrganizationInvite $invite,
        public string $token,
        public ?string $inviteLocale = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('organization.mail.invite.subject', [
                'organization' => $this->organizationName(),
            ], $this->resolvedLocale()),
        );
    }

    public function content(): Content
    {
        $locale = $this->resolvedLocale();
        $organization = $this->organizationName();
        $acceptUrl = Localization::configuredAbsoluteUrl(
            Localization::path('/organizations/join/'.$this->token, $locale),
        );

        return new Content(
            view: 'emails.organizations.invite',
            text: 'emails.organizations.invite-text',
            with: [
                'locale' => $locale,
                'appName' => config('app.name', 'EduGames.uz'),
                'logoUrl' => BrandAssets::logoWhiteUrl(),
                'subject' => __('organization.mail.invite.subject', ['organization' => $organization], $locale),
                'preheader' => __('organization.mail.invite.preheader', ['organization' => $organization], $locale),
                'headerCaption' => __('billing.receipt.brand_tagline', [], $locale),
                'badge' => __('organization.mail.invite.badge', [], $locale),
                'headline' => __('organization.mail.invite.headline', ['organization' => $organization], $locale),
                'intro' => __('organization.mail.invite.intro', ['organization' => $organization], $locale),
                'note' => __('organization.mail.invite.note', [
                    'date' => $this->invite->expires_at->format('d.m.Y'),
                ], $locale),
                'ctaText' => __('organization.mail.invite.cta', [], $locale),
                'acceptUrl' => $acceptUrl,
                'supportLabel' => __('billing.receipt.support', [], $locale),
                'supportUrl' => Localization::configuredAbsoluteUrl(Localization::path('/support', $locale)),
                'footerText' => __('auth.mail.footer', [], $locale),
            ],
        );
    }

    /**
     * The invitee may not have an account yet, so the organization admin's locale at
     * issue time is the best signal available.
     */
    private function resolvedLocale(): string
    {
        $locale = Localization::normalize($this->inviteLocale);

        return $locale !== null && Localization::isEnabled($locale)
            ? $locale
            : Localization::defaultLocale();
    }

    private function organizationName(): string
    {
        return trim((string) ($this->invite->organization->name ?? ''));
    }
}
