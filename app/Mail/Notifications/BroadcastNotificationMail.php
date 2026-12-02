<?php

namespace App\Mail\Notifications;

use App\Enums\EmailNotificationCategory;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/**
 * One admin broadcast, addressed to one recipient.
 *
 * Sent through a Mailable rather than the transactional helper because bulk
 * mail must carry List-Unsubscribe and List-Unsubscribe-Post: Gmail and Yahoo
 * require one-click unsubscribe from bulk senders, and those headers are also
 * the strongest signal that keeps the message out of the Primary tab.
 */
class BroadcastNotificationMail extends Mailable
{
    use SerializesModels;

    /**
     * @param  array<string, string>  $unsubscribeHeaders
     */
    public function __construct(
        public string $subjectLine,
        public string $preheader,
        public string $greeting,
        public string $bodyHtml,
        public string $bodyText,
        public ?string $actionUrl,
        public ?string $actionText,
        public string $unsubscribeUrl,
        public string $contentLocale,
        public EmailNotificationCategory $category,
        public string $messageId,
        public array $unsubscribeHeaders = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function headers(): Headers
    {
        return new Headers(
            // Gmail collapses messages that repeat a Message-ID into one thread
            // and clips the rest; a per-recipient reference keeps each separate.
            messageId: null,
            text: array_merge($this->unsubscribeHeaders, [
                'X-Entity-Ref-ID' => $this->messageId,
                'X-EduGames-Category' => $this->category->value,
            ]),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.notifications.broadcast',
            text: 'emails.notifications.broadcast-text',
            with: [
                'locale' => $this->contentLocale,
                'appName' => config('app.name', 'EduGames.uz'),
                'subject' => $this->subjectLine,
                'preheader' => $this->preheader,
                'headerStyle' => $this->category === EmailNotificationCategory::Promotions ? 'purple' : 'blue',
                'greeting' => $this->greeting,
                'bodyHtml' => $this->bodyHtml,
                'bodyText' => $this->bodyText,
                'actionUrl' => $this->actionUrl,
                'actionText' => $this->actionText,
                'unsubscribeUrl' => $this->unsubscribeUrl,
                'categoryLabel' => $this->category->label($this->contentLocale),
                // Nobody subscribes to an opt-out category, so the footer states
                // the account is the basis rather than claiming a subscription.
                'categoryNote' => __(
                    'notifications.email.category_note_opt_out',
                    ['category' => $this->category->label($this->contentLocale)],
                    $this->contentLocale,
                ),
                'footerText' => __('auth.mail.footer', [], $this->contentLocale),
            ],
        );
    }
}
