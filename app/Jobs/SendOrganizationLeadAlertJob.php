<?php

namespace App\Jobs;

use App\Services\Notifications\TelegramBotApiClient;
use App\Support\AdminSupport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendOrganizationLeadAlertJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        private readonly int $organizationLeadId,
    ) {}

    public function handle(TelegramBotApiClient $client): void
    {
        $chatId = trim((string) config('edugames.contact.telegram_chat_id'));

        if ($chatId === '') {
            return;
        }

        $sent = $client->sendMessage($chatId, __('admin.organization_leads.telegram_alert', [
            'id' => $this->organizationLeadId,
            'url' => AdminSupport::panelUrl('organization-leads/'.$this->organizationLeadId),
        ], config('app.locale')));

        if ($sent) {
            return;
        }

        Log::error('organization_lead.telegram_alert.rejected', [
            'lead_id' => $this->organizationLeadId,
            'status' => $client->lastStatus(),
        ]);

        $this->fail(new RuntimeException('organization_lead_alert_rejected'));
    }
}
