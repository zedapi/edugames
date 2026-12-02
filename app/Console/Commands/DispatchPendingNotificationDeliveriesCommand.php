<?php

namespace App\Console\Commands;

use App\Jobs\SendBrowserPushForRecipientJob;
use App\Jobs\SendEmailForRecipientJob;
use App\Jobs\SendSubscriptionReminderEmailJob;
use App\Jobs\SendTelegramForRecipientJob;
use App\Models\NotificationDeliveryAttempt;
use App\Services\Notifications\EmailNotificationDeliveryService;
use App\Services\Notifications\TelegramUpdateOutbox;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class DispatchPendingNotificationDeliveriesCommand extends Command
{
    protected $signature = 'notifications:dispatch-pending-deliveries {--limit=200}';

    protected $description = 'Dispatch pending notification delivery attempts for retryable channels.';

    public function handle(TelegramUpdateOutbox $outbox): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $count = 0;
        $attempts = NotificationDeliveryAttempt::query()->claimable();

        if (EmailNotificationDeliveryService::isFrozen()) {
            $attempts->whereNot(function (Builder $query): void {
                $query->where('channel', NotificationDeliveryAttempt::CHANNEL_EMAIL)
                    ->where('context->kind', 'notification_recipient');
            });
        }

        $attempts
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (NotificationDeliveryAttempt $attempt) use (&$count): void {
                if ($attempt->channel === NotificationDeliveryAttempt::CHANNEL_EMAIL
                    && data_get($attempt->context, 'kind') === 'subscription_reminder') {
                    SendSubscriptionReminderEmailJob::dispatch((int) $attempt->getKey());
                    $count++;

                    return;
                }

                if ($attempt->channel === NotificationDeliveryAttempt::CHANNEL_EMAIL
                    && data_get($attempt->context, 'kind') === 'notification_recipient') {
                    SendEmailForRecipientJob::dispatch((int) $attempt->notification_recipient_id);
                    $count++;

                    return;
                }

                if ($attempt->channel === NotificationDeliveryAttempt::CHANNEL_TELEGRAM) {
                    SendTelegramForRecipientJob::dispatch((int) $attempt->notification_recipient_id);
                    $count++;

                    return;
                }

                if ($attempt->channel === NotificationDeliveryAttempt::CHANNEL_BROWSER_PUSH) {
                    SendBrowserPushForRecipientJob::dispatch((int) $attempt->notification_recipient_id);
                    $count++;
                }
            });

        $count += $outbox->recoverStale($limit);

        $this->info((string) $count);

        return self::SUCCESS;
    }
}
