<?php

namespace App\Jobs;

use App\Services\Notifications\TelegramBotApiClient;
use App\Support\AdminSupport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendProviderCancellationAlertJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        private readonly int $subscriptionId,
    ) {}

    public function handle(TelegramBotApiClient $client): void
    {
        $chatId = trim((string) config('edugames.contact.telegram_chat_id'));

        if ($chatId === '') {
            return;
        }

        $sent = $client->sendMessage($chatId, __('billing.provider_cancel_alert', [
            'id' => $this->subscriptionId,
            'url' => AdminSupport::panelUrl('subscriptions'),
        ], config('app.locale')));

        if ($sent) {
            return;
        }

        Log::error('provider_cancellation.telegram_alert.rejected', [
            'subscription_id' => $this->subscriptionId,
            'status' => $client->lastStatus(),
        ]);

        $this->fail(new RuntimeException('provider_cancellation_alert_rejected'));
    }
}
