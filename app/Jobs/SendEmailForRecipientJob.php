<?php

namespace App\Jobs;

use App\Exceptions\BroadcastBudgetExhausted;
use App\Services\Notifications\EmailNotificationDeliveryService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendEmailForRecipientJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900];

    public function __construct(
        private readonly int $recipientId,
    ) {}

    public function handle(EmailNotificationDeliveryService $delivery): void
    {
        // The budget is claimed inside the delivery service, immediately before the send
        // and after every eligibility check, so a recipient who is never mailed cannot
        // spend a slot the day's ceiling then denies to one who would have been.
        try {
            $delivery->sendForRecipientId($this->recipientId);
        } catch (BroadcastBudgetExhausted $exhausted) {
            $this->release($exhausted->retryAfterSeconds);
        }
    }

    /**
     * A release is not a failure. Without this a 33k run against a 500-a-day
     * warm-up ceiling would exhaust `$tries` on the first minute and drop the
     * rest of the list on the floor.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(14);
    }
}
