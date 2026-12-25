<?php

namespace App\Services\Notifications;

use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\TelegramConnection;
use App\Services\Billing\SubscriptionReminderService;
use App\Support\NotificationLink;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class TelegramNotificationDeliveryService
{
    private const BACKOFF_SECONDS = [60, 300, 900, 3600];

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly TelegramLinkService $links,
        private readonly TelegramBotApiClient $client,
    ) {}

    public function sendForRecipientId(int $recipientId): void
    {
        $recipient = NotificationRecipient::query()
            ->with(['notification', 'user'])
            ->where('is_delete', false)
            ->find($recipientId);

        if (! $recipient instanceof NotificationRecipient) {
            return;
        }

        $this->sendForRecipient($recipient);
    }

    public function sendForRecipient(NotificationRecipient $recipient): void
    {
        $recipient->loadMissing(['notification', 'user']);

        if (! $this->links->isConfigured() || ! $recipient->notification || ! $recipient->user) {
            return;
        }

        if (! $this->shouldSend($recipient->notification)) {
            $this->drainSuppressedAttempt($recipient);

            return;
        }

        $connection = TelegramConnection::query()
            ->active()
            ->where('user_id', $recipient->user->getKey())
            ->first();

        if (! $connection instanceof TelegramConnection) {
            return;
        }

        if (! $this->connectionAllows($connection, $recipient->notification)) {
            return;
        }

        $attempt = NotificationDeliveryAttempt::query()->firstOrCreate(
            [
                'notification_recipient_id' => $recipient->getKey(),
                'channel' => NotificationDeliveryAttempt::CHANNEL_TELEGRAM,
            ],
            [
                'state' => NotificationDeliveryAttempt::STATE_PENDING,
                'context' => [
                    'kind' => 'notification_recipient',
                    'notification_id' => (int) $recipient->notification_id,
                ],
            ],
        );

        if (! NotificationDeliveryAttempt::claim((int) $attempt->getKey())) {
            return;
        }

        $attempt->refresh();
        $message = $this->messageForRecipient($recipient);

        if ($message['text'] === '') {
            $attempt->markSuppressed('empty_message');

            return;
        }

        try {
            if (! $this->client->sendMessage(
                $connection->telegram_chat_id,
                $message['text'],
                $message['parse_mode'],
                $message['reply_markup'],
            )) {
                if ($this->client->lastStatus() === 403) {
                    $this->disableConnection($connection);
                    $attempt->markSuppressed('telegram_connection_disabled');

                    return;
                }

                if ($this->client->lastStatus() === 401) {
                    Log::error('telegram.bot_api.token_refused', [
                        'delivery_attempt_id' => (int) $attempt->getKey(),
                    ]);

                    $attempt->markFailed('telegram_token_refused', $this->backoffSeconds($attempt));

                    throw new RuntimeException('telegram_token_refused');
                }

                $connection->forceFill([
                    'last_failure_at' => now(),
                    'failure_code' => 'telegram_rejected',
                    'updated_at' => now(),
                ])->save();

                $attempt->markFailed('telegram_rejected', $this->backoffSeconds($attempt));

                throw new RuntimeException('telegram_notification_rejected');
            }
        } catch (Throwable $e) {
            if ($attempt->fresh()?->state === NotificationDeliveryAttempt::STATE_PROCESSING) {
                $attempt->markFailed('telegram_send_failed', $this->backoffSeconds($attempt));
            }

            Log::warning('notifications.telegram.delivery_failed', [
                'delivery_attempt_id' => (int) $attempt->getKey(),
                'notification_recipient_id' => (int) $recipient->getKey(),
                'exception' => $e::class,
            ]);

            throw $e;
        }

        $attempt->markSent();

        $connection->forceFill([
            'last_success_at' => now(),
            'last_failure_at' => null,
            'failure_code' => null,
            'updated_at' => now(),
        ])->save();
    }

    private function shouldSend(Notification $notification): bool
    {
        if ($this->isChannelSuppressedKey($notification)) {
            return false;
        }

        $explicit = data_get($notification->params, 'delivery.telegram');

        if (is_bool($explicit)) {
            return $explicit && $this->isAllowedKey($notification);
        }

        $templateKey = trim((string) data_get($notification->params, 'template.key', ''));
        $messageKey = trim((string) ($notification->message_key ?? ''));

        return ($templateKey === 'billing' || str_starts_with($messageKey, 'notifications.billing.'))
            && $this->isAllowedKey($notification);
    }

    /**
     * O-149 keeps the post-expiry win-back in the in-app notification only: it is
     * bulk re-engagement, and the chat is not a marketing channel. The key set is
     * the reminder service's, because the recipient row this service reads no
     * longer carries the offset that service branched on.
     */
    private function isChannelSuppressedKey(Notification $notification): bool
    {
        return in_array(
            trim((string) ($notification->message_key ?? '')),
            SubscriptionReminderService::POST_EXPIRY_MESSAGE_KEYS,
            true,
        );
    }

    /**
     * An attempt written before the refusal existed stays claimable for ever,
     * because the refusal returns before the claim: the dispatch command would
     * re-queue a job that does nothing, every run, at the head of its window.
     */
    private function drainSuppressedAttempt(NotificationRecipient $recipient): void
    {
        if (! $recipient->notification instanceof Notification || ! $this->isChannelSuppressedKey($recipient->notification)) {
            return;
        }

        NotificationDeliveryAttempt::query()
            ->where('notification_recipient_id', $recipient->getKey())
            ->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)
            ->where(function ($query): void {
                $query
                    ->whereIn('state', [
                        NotificationDeliveryAttempt::STATE_PENDING,
                        NotificationDeliveryAttempt::STATE_FAILED,
                    ])
                    ->orWhere(function ($stale): void {
                        // A `processing` row whose lease has expired is one the
                        // scheduler will claim again, so it strands exactly like a
                        // pending one; a live lease belongs to its worker.
                        $stale
                            ->where('state', NotificationDeliveryAttempt::STATE_PROCESSING)
                            ->whereNotNull('processing_at')
                            ->where('processing_at', '<=', now()->subSeconds(NotificationDeliveryAttempt::PROCESSING_LEASE_SECONDS));
                    });
            })
            ->get()
            ->each(fn (NotificationDeliveryAttempt $attempt) => $attempt->markSuppressed('channel_suppressed'));
    }

    private function isAllowedKey(Notification $notification): bool
    {
        $messageKey = trim((string) ($notification->message_key ?? ''));

        return $messageKey !== ''
            && str_starts_with($messageKey, 'notifications.')
            && ! str_contains($messageKey, '.auth.')
            && ! str_contains($messageKey, 'password')
            && ! str_contains($messageKey, 'verification');
    }

    private function connectionAllows(TelegramConnection $connection, Notification $notification): bool
    {
        $categories = is_array($connection->categories) ? $connection->categories : [];

        if ($categories === []) {
            $categories = (array) config('edugames.notifications.telegram.allowed_categories', ['billing', 'system']);
        }

        $messageKey = trim((string) ($notification->message_key ?? ''));
        $category = str_starts_with($messageKey, 'notifications.billing.') ? 'billing' : 'system';

        return in_array($category, $categories, true);
    }

    private function messageForRecipient(NotificationRecipient $recipient): array
    {
        $presented = $this->notifications->presentRecipient($recipient) ?? [];
        $notification = $recipient->notification;
        $title = trim((string) ($presented['title'] ?? ''));
        $message = trim((string) ($presented['message'] ?? ''));
        $bodySource = trim((string) ($presented['messageHtml'] ?? $message));
        $body = $this->telegramHtml($bodySource !== ''
            ? $bodySource
            : (string) ($presented['messagePlain'] ?? $presented['preview'] ?? ''));
        $heading = $title !== '' ? trim($this->statusEmoji($notification).' '.$title) : '';

        if ($heading === '' && $body === '') {
            return [
                'text' => '',
                'parse_mode' => 'HTML',
                'reply_markup' => null,
            ];
        }

        return [
            'text' => implode("\n\n", array_filter([
                $heading !== '' ? '<b>'.$this->escapeTelegram($heading).'</b>' : null,
                $body,
            ])),
            'parse_mode' => 'HTML',
            'reply_markup' => $this->inlineKeyboard($presented),
        ];
    }

    private function statusEmoji(?Notification $notification): string
    {
        $messageKey = $notification === null ? '' : trim((string) $notification->message_key);

        if (str_contains($messageKey, 'subscription_granted')) {
            return '🎁';
        }

        return match ($notification === null ? '' : strtolower(trim((string) $notification->type))) {
            'success' => '✅',
            'warning' => '⚠️',
            'error', 'danger' => '❌',
            default => 'ℹ️',
        };
    }

    private function telegramHtml(string $value): string
    {
        $value = str_replace(
            ['<br>', '<br/>', '<br />', '<p>', '</p>'],
            ['', '', '', '', "\n\n"],
            $value,
        );
        $value = str_replace(['\\r\\n', '\\n', '\\r', "\r\n", "\r"], "\n", $value);
        $value = (string) preg_replace('/\n{3,}/u', "\n\n", $value);
        $value = (string) preg_replace_callback(
            '/<a\b[^>]*\bhref=(["\'])(.*?)\1[^>]*>/iu',
            static fn (array $match): string => '<a href="'.$match[2].'">',
            $value,
        );

        return $this->escapeLooseAngles(
            trim(strip_tags($value, '<a><b><strong><i><em><u><s><del><code><pre>'))
        );
    }

    /**
     * `strip_tags()` keeps a "<" that does not open a tag, and the Bot API rejects the
     * whole message when it reads one under `parse_mode=HTML`. Escape those while the
     * tags Telegram does support are held aside.
     */
    private function escapeLooseAngles(string $html): string
    {
        $tags = [];
        $held = (string) preg_replace_callback(
            '#</?(?:a|b|strong|i|em|u|s|del|code|pre)\b[^>]*>#i',
            static function (array $match) use (&$tags): string {
                $tags[] = $match[0];

                return "\x00".(count($tags) - 1)."\x00";
            },
            str_replace("\x00", '', $html),
        );

        $held = str_replace(['<', '>'], ['&lt;', '&gt;'], $held);

        return (string) preg_replace_callback(
            '/\x00(\d+)\x00/',
            static fn (array $match): string => $tags[(int) $match[1]] ?? '',
            $held,
        );
    }

    private function escapeTelegram(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function inlineKeyboard(array $presented): ?array
    {
        $url = NotificationLink::toFrontendUrl($presented['targetUrl'] ?? $presented['detailUrl'] ?? null);
        $label = trim((string) ($presented['linkLabel'] ?? ''));

        if ($url === null || $label === '') {
            return null;
        }

        return [
            'inline_keyboard' => [[
                ['text' => $label, 'url' => $url],
            ]],
        ];
    }

    /**
     * A 403 from the Bot API is permanent (the chat blocked the bot), so the
     * connection is disabled instead of retried. A 401 refuses the application's
     * own token and says nothing about the chat.
     */
    private function disableConnection(TelegramConnection $connection): void
    {
        $connection->forceFill([
            'last_failure_at' => now(),
            'failure_code' => 'telegram_connection_disabled',
            'disabled_at' => now(),
            'updated_at' => now(),
        ])->save();
    }

    private function backoffSeconds(NotificationDeliveryAttempt $attempt): int
    {
        return self::BACKOFF_SECONDS[min((int) $attempt->attempts, count(self::BACKOFF_SECONDS) - 1)];
    }
}
