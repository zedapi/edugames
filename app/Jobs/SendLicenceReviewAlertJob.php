<?php

namespace App\Jobs;

use App\Exceptions\Organizations\SeatConflictException;
use App\Models\Organization;
use App\Services\Notifications\TelegramBotApiClient;
use App\Services\Organizations\LicenceRecoveryCounter;
use App\Support\AdminSupport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendLicenceReviewAlertJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        private readonly int $organizationId,
        private readonly ?int $paymentId,
        private readonly string $reason,
    ) {}

    public function handle(TelegramBotApiClient $client): void
    {
        $chatId = trim((string) config('edugames.contact.telegram_chat_id'));

        if ($chatId === '') {
            $this->failed();

            return;
        }

        $sent = $client->sendMessage($chatId, __('billing.licence_review_alert', [
            'id' => $this->organizationId,
            'payment' => $this->paymentId ?? '—',
            'reason' => $this->reason,
            'url' => AdminSupport::panelUrl('organizations/'.Organization::query()->whereKey($this->organizationId)->value('uuid')),
        ], config('app.locale')));

        if ($sent) {
            return;
        }

        Log::error('organization_licence.telegram_alert.rejected', [
            'organization_id' => $this->organizationId,
            'payment_id' => $this->paymentId,
            'status' => $client->lastStatus(),
        ]);

        $this->fail(new RuntimeException('organization_licence_alert_rejected'));
    }

    public function failed(): void
    {
        if ($this->paymentId !== null && $this->reason === SeatConflictException::PROCESSING_FAILED) {
            app(LicenceRecoveryCounter::class)->releaseAlert($this->paymentId);
        }
    }
}
