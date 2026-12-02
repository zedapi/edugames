<?php

namespace App\Jobs;

use App\Services\Notifications\BrowserPushDeliveryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendBrowserPushForRecipientJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        private readonly int $recipientId,
    ) {}

    public function handle(BrowserPushDeliveryService $delivery): void
    {
        $delivery->sendForRecipientId($this->recipientId);
    }
}
