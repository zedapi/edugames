<?php

namespace App\Jobs;

use App\Services\Notifications\TelegramBotApiClient;
use App\Support\AdminSupport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendLiveBroadcastAlertJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        private readonly int $sessionId,
    ) {}

    public function handle(TelegramBotApiClient $client): void
    {
        $chatId = trim((string) config('edugames.contact.telegram_chat_id'));

        if ($chatId === '') {
            return;
        }

        $sent = $client->sendMessage($chatId, __('admin.live_broadcast.telegram_alert', [
            'id' => $this->sessionId,
            'url' => AdminSupport::panelUrl('live-broadcast'),
        ], config('app.locale')));

        if ($sent) {
            return;
        }

        Log::error('live.telegram_alert.rejected', [
            'session_id' => $this->sessionId,
            'status' => $client->lastStatus(),
        ]);

        $this->fail(new RuntimeException('live_alert_rejected'));
    }
}
