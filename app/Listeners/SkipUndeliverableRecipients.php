<?php

namespace App\Listeners;

use App\Notifications\Auth\AdminPanelSignInCodeNotification;
use App\Services\Mail\EmailDomainGuard;
use App\Support\PlaceholderEmail;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;

class SkipUndeliverableRecipients
{
    public function __construct(
        private readonly EmailDomainGuard $domainGuard = new EmailDomainGuard,
    ) {}

    public function handle(MessageSending $event): ?bool
    {
        $message = $event->message;
        $recipients = [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()];

        if ($recipients === []) {
            return null;
        }

        $placeholders = 0;
        $blocked = null;

        foreach ($recipients as $recipient) {
            $address = $recipient->getAddress();

            if (PlaceholderEmail::isUndeliverable($address)) {
                $placeholders++;

                continue;
            }

            $verdict = $this->domainGuard->verdictFor($address);

            if ($verdict->isBlocked() && $blocked === null) {
                $blocked = $verdict->reasonCode();
            }
        }

        if ($blocked === null && $placeholders !== count($recipients)) {
            return null;
        }

        $reason = $blocked ?? 'placeholder';

        if ($this->isAdminSignInCode($event)) {
            Log::warning('mail.admin_sign_in_code_recipient_blocked', [
                'reason' => $reason,
            ]);

            return null;
        }

        Log::info('mail.skipped_undeliverable_recipient', [
            'reason' => $reason,
            'subject' => $message->getSubject(),
        ]);

        return false;
    }

    private function isAdminSignInCode(MessageSending $event): bool
    {
        return ($event->data['__laravel_notification'] ?? null) === AdminPanelSignInCodeNotification::class;
    }
}
