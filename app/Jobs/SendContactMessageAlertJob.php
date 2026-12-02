<?php

namespace App\Jobs;

use App\Services\Notifications\TelegramBotApiClient;
use App\Support\AdminSupport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendContactMessageAlertJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        private readonly int $contactMessageId,
    ) {}

    public function handle(TelegramBotApiClient $client): void
    {
        $chatId = trim((string) config('edugames.contact.telegram_chat_id'));

        if ($chatId === '') {
            return;
        }

        // The sender's name, address and message never cross to Telegram: the alert
        // carries the record id and the panel link only, so no personal data leaves
        // the platform and the published recipient list stays true.
        $sent = $client->sendMessage($chatId, __('admin.contact_messages.telegram_alert', [
            'id' => $this->contactMessageId,
            'url' => AdminSupport::panelUrl('contact-messages/'.$this->contactMessageId),
        ], config('app.locale')));

        if ($sent) {
            return;
        }

        Log::error('contact_message.telegram_alert.rejected', [
            'contact_message_id' => $this->contactMessageId,
            'status' => $client->lastStatus(),
        ]);

        // A rejected reply is permanent (wrong chat id, bot removed): fail() records it
        // without re-sending through $tries, which a thrown exception would do.
        $this->fail(new RuntimeException('contact_alert_rejected'));
    }
}
