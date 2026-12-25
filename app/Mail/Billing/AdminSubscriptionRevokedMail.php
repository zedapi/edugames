<?php

namespace App\Mail\Billing;

use App\Mail\Concerns\RetriesThroughMailOutage;
use App\Models\Subscription;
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

class AdminSubscriptionRevokedMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesThroughMailOutage, SerializesModels;

    public function __construct(
        public User $target,
        public Subscription $subscription,
        public ?User $actor = null,
    ) {}

    public function envelope(): Envelope
    {
        $locale = $this->target->preferredLocale();

        return new Envelope(
            subject: __('notifications.billing.subscription_revoked_title', [], $locale),
        );
    }

    public function content(): Content
    {
        $locale = $this->target->preferredLocale();
        $name = trim((string) ($this->target->name ?: $this->target->username ?: Str::before((string) $this->target->email, '@')));
        $actorName = trim((string) ($this->actor?->name ?: __('notifications.senders.admin', [], $locale)));
        $planName = trim((string) ($this->subscription->plan?->name ?: $this->subscription->plan?->code ?: __('billing.unknown_plan', [], $locale)));

        return new Content(
            view: 'emails.billing.admin-subscription-revoked',
            text: 'emails.billing.admin-subscription-revoked-text',
            with: [
                'locale' => $locale,
                'appName' => config('app.name', 'EduGames.uz'),
                'logoUrl' => BrandAssets::logoWhiteUrl(),
                'subject' => __('notifications.billing.subscription_revoked_title', [], $locale),
                'preheader' => __('notifications.billing.subscription_revoked_message', ['actor' => $actorName, 'plan' => $planName], $locale),
                'headerCaption' => __('billing.receipt.brand_tagline', [], $locale),
                'headline' => __('notifications.billing.subscription_revoked_title', [], $locale),
                'greeting' => __('billing.admin_grant_mail.greeting', ['name' => $name], $locale),
                'body' => __('notifications.billing.subscription_revoked_message', ['actor' => $actorName, 'plan' => $planName], $locale),
                'ctaText' => __('billing.failure.retry_cta', [], $locale),
                'pricingUrl' => Localization::configuredAbsoluteUrl(Localization::path('/pricing', $locale)),
                'supportLabel' => __('billing.receipt.support', [], $locale),
                'supportUrl' => Localization::configuredAbsoluteUrl(Localization::path('/support', $locale)),
                'footerText' => __('auth.mail.footer', [], $locale),
            ],
        );
    }
}
