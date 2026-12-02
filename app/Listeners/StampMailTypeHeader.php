<?php

namespace App\Listeners;

use App\Mail\Notifications\BroadcastNotificationMail;
use App\Support\MailType;
use Illuminate\Mail\Events\MessageSending;

class StampMailTypeHeader
{
    public function handle(MessageSending $event): void
    {
        if ($event->message->getHeaders()->has(MailType::HEADER)) {
            return;
        }

        MailType::stamp($event->message, $this->typeFor($event));
    }

    private function typeFor(MessageSending $event): string
    {
        $mailable = $event->data['__laravel_mailable'] ?? null;

        return $mailable === BroadcastNotificationMail::class ? MailType::BULK : MailType::TRANSACTIONAL;
    }
}
