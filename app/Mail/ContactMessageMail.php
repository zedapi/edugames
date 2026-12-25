<?php

namespace App\Mail;

use App\Mail\Concerns\RetriesThroughMailOutage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ContactMessageMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesThroughMailOutage, SerializesModels;

    public function __construct(
        public string $senderName,
        public string $senderEmail,
        public string $body,
        public string $contentLocale = 'uz',
        public string $clientIp = '',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('contact.email.subject', ['name' => $this->senderName], $this->contentLocale),
            replyTo: [$this->senderEmail],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.contact.message',
            with: [
                'senderName' => $this->senderName,
                'senderEmail' => $this->senderEmail,
                'body' => $this->body,
                'locale' => $this->contentLocale,
                'clientIp' => $this->clientIp,
            ],
        );
    }
}
