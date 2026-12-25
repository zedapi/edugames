<?php

namespace App\Mail\Billing;

use App\Mail\Concerns\RetriesThroughMailOutage;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Support\BrandAssets;
use App\Support\Localization;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class AdminSubscriptionGrantedMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesThroughMailOutage, SerializesModels;

    public function __construct(
        public User $target,
        public Subscription $subscription,
        public ?User $actor = null,
        public ?Payment $payment = null,
    ) {}

    public function envelope(): Envelope
    {
        $locale = $this->target->preferredLocale();
        $planName = $this->planName($locale);

        return new Envelope(
            subject: __('billing.admin_grant_mail.'.$this->copyPrefix().'subject', ['plan' => $planName, 'start' => $this->startText()], $locale),
        );
    }

    public function content(): Content
    {
        $locale = $this->target->preferredLocale();
        $planName = $this->planName($locale);
        $name = trim((string) ($this->target->name ?: $this->target->username ?: Str::before((string) $this->target->email, '@')));
        $actorName = trim((string) ($this->actor?->name ?: __('notifications.senders.admin', [], $locale)));
        $expiresAt = $this->subscription->current_period_ends_at ?? $this->subscription->ends_at;
        $amount = $this->paymentAmount($locale);
        $prefix = 'billing.admin_grant_mail.'.$this->copyPrefix();
        $copy = ['plan' => $planName, 'start' => $this->startText()];

        return new Content(
            view: 'emails.billing.admin-subscription-granted',
            text: 'emails.billing.admin-subscription-granted-text',
            with: [
                'locale' => $locale,
                'appName' => config('app.name', 'EduGames.uz'),
                'logoUrl' => BrandAssets::logoWhiteUrl(),
                'subject' => __($prefix.'subject', $copy, $locale),
                'preheader' => __($prefix.'preheader', $copy, $locale),
                'headerCaption' => __('billing.receipt.brand_tagline', [], $locale),
                'badge' => __($prefix.'badge', [], $locale),
                'headline' => __($prefix.'headline', $copy, $locale),
                'greeting' => __('billing.admin_grant_mail.greeting', ['name' => $name], $locale),
                'intro' => __($prefix.'intro', ['actor' => $actorName] + $copy, $locale),
                'paymentLine' => $amount !== null
                    ? __('billing.admin_grant_mail.payment_line', ['amount' => $amount], $locale)
                    : null,
                'periodLine' => __($prefix.'period_line', ['date' => $expiresAt?->format('d.m.Y') ?: '-'] + $copy, $locale),
                'note' => __($prefix.'note', [], $locale),
                'thanks' => __('billing.admin_grant_mail.thanks', [
                    'thanks' => __('notifications.common.thanks_service', [], $locale),
                ], $locale),
                'ctaText' => __('billing.admin_grant_mail.cta', [], $locale),
                'paymentsUrl' => Localization::configuredAbsoluteUrl(Localization::path('/payments', $locale)),
                'supportLabel' => __('billing.receipt.support', [], $locale),
                'supportUrl' => Localization::configuredAbsoluteUrl(Localization::path('/support', $locale)),
                'footerText' => __('auth.mail.footer', [], $locale),
            ],
        );
    }

    private function copyPrefix(): string
    {
        return $this->subscription->current_period_starts_at?->isFuture() === true ? 'queued_' : '';
    }

    private function startText(): string
    {
        return (string) $this->subscription->current_period_starts_at?->format('d.m.Y');
    }

    private function planName(string $locale): string
    {
        return trim((string) ($this->subscription->plan?->name ?: $this->subscription->plan?->code ?: __('billing.unknown_plan', [], $locale)));
    }

    private function paymentAmount(string $locale): ?string
    {
        if (! $this->payment instanceof Payment || (int) $this->payment->amount_minor <= 0) {
            return null;
        }

        // The sentence states a money amount, so it states its unit: the in-app sibling
        // already does, and a grant paid on the international rail is not soum.
        return Money::formatLocalized(
            (int) $this->payment->amount_minor,
            (string) $this->payment->currency,
            $locale,
        );
    }
}
