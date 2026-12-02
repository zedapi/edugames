<?php

namespace App\Mail\Billing;

use App\Models\Payment;
use App\Models\User;
use App\Support\Localization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class PaymentFailedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public Payment $payment,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('billing.failure.email_subject', [], $this->user->preferredLocale()),
        );
    }

    public function content(): Content
    {
        $locale = $this->user->preferredLocale();
        $this->payment->loadMissing('provider');

        return new Content(
            view: 'emails.billing.payment-failed',
            text: 'emails.billing.payment-failed-text',
            with: [
                'locale' => $locale,
                'user' => $this->user,
                'payment' => $this->payment,
                'appName' => config('app.name', 'EduGames.uz'),
                'subject' => __('billing.failure.email_subject', [], $locale),
                'preheader' => __('billing.failure.email_intro', ['name' => $this->recipientName()], $locale),
                'headerCaption' => __('billing.receipt.brand_tagline', [], $locale),
                'retryUrl' => Localization::appAbsoluteUrl(Localization::path('/pricing', $locale)),
                'supportUrl' => Localization::appAbsoluteUrl(Localization::path('/support', $locale)),
                'footerText' => __('auth.mail.footer', [], $locale),
            ],
        );
    }

    public function recipientName(): string
    {
        return trim((string) ($this->user->name ?: $this->user->username ?: Str::before((string) $this->user->email, '@')));
    }
}
