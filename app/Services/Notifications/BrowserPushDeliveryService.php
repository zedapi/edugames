<?php

namespace App\Services\Notifications;

use App\Models\BrowserPushSubscription;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Rules\PublicHttpsEndpoint;
use App\Support\Localization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use RuntimeException;
use Throwable;

class BrowserPushDeliveryService
{
    private const BACKOFF_SECONDS = [60, 300, 900, 3600];

    public function __construct(
        private readonly BrowserPushSubscriptionService $subscriptions,
        private readonly NotificationService $notifications,
        private readonly PublicHttpsEndpoint $endpoints,
    ) {}

    public function sendForRecipientId(int $recipientId): void
    {
        $recipient = NotificationRecipient::query()
            ->with(['notification', 'user'])
            ->where('is_delete', false)
            ->find($recipientId);

        if (! $recipient instanceof NotificationRecipient) {
            $this->suppressUnclaimed($recipientId, 'recipient_unavailable');

            return;
        }

        $this->sendForRecipient($recipient);
    }

    public function sendForRecipient(NotificationRecipient $recipient): void
    {
        $recipient->loadMissing(['notification', 'user']);

        if (! $recipient->user || ! $recipient->notification) {
            $this->suppressUnclaimed((int) $recipient->getKey(), 'recipient_unavailable');

            return;
        }

        if (! $this->subscriptions->isConfigured()) {
            return;
        }

        if (! $this->shouldSend($recipient->notification)) {
            return;
        }

        $sessionTargeted = $recipient->hasSessionTargetedAudience();
        $targetDeviceIds = $sessionTargeted
            ? DB::table('notification_recipient_session_targets')
                ->where('notification_recipient_id', $recipient->getKey())
                ->pluck('user_device_id')
                ->all()
            : [];

        $subscriptions = BrowserPushSubscription::query()
            ->active()
            ->where('user_id', $recipient->user->getKey())
            ->when(
                $sessionTargeted,
                fn ($query) => $query->whereIn('user_device_id', $targetDeviceIds),
            )
            ->get();

        if ($subscriptions->isEmpty()) {
            $this->suppressUnclaimed((int) $recipient->getKey(), 'browser_push_subscription_missing');

            return;
        }

        $payload = json_encode(
            $this->payloadForRecipient($recipient),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        if (! is_string($payload) || $payload === '') {
            return;
        }

        $attempt = NotificationDeliveryAttempt::query()->firstOrCreate(
            [
                'notification_recipient_id' => $recipient->getKey(),
                'channel' => NotificationDeliveryAttempt::CHANNEL_BROWSER_PUSH,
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

        $webPush = $this->makeWebPush($recipient->notification);

        $subscriptionsByHash = $subscriptions->keyBy('endpoint_hash');

        $delivered = 0;
        $transientFailures = 0;
        $expired = 0;

        foreach ($subscriptions as $subscription) {
            $verdict = $this->endpoints->verdict((string) $subscription->endpoint);

            if ($verdict === PublicHttpsEndpoint::UNRESOLVED) {
                $transientFailures++;

                continue;
            }

            if ($verdict === PublicHttpsEndpoint::FORBIDDEN) {
                $subscription->forceFill([
                    'revoked_at' => now(),
                    'last_failure_at' => now(),
                    'failure_reason' => 'endpoint_not_public',
                ])->save();
                $expired++;

                continue;
            }

            $webPush->queueNotification(
                Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'keys' => [
                        'p256dh' => $subscription->public_key,
                        'auth' => $subscription->auth_token,
                    ],
                    'contentEncoding' => $subscription->content_encoding ?: 'aes128gcm',
                ]),
                $payload,
            );
        }

        try {
            foreach ($webPush->flush() as $report) {
                $endpointHash = hash('sha256', $report->getEndpoint());
                $subscription = $subscriptionsByHash->get($endpointHash);

                if (! $subscription instanceof BrowserPushSubscription) {
                    continue;
                }

                $attributes = [
                    'last_used_at' => now(),
                ];

                if ($report->isSuccess()) {
                    $delivered++;
                    $attributes['last_success_at'] = now();
                    $attributes['last_failure_at'] = null;
                    $attributes['failure_reason'] = null;
                } else {
                    $attributes['last_failure_at'] = now();
                    $attributes['failure_reason'] = mb_substr($report->getReason(), 0, 190);

                    if ($report->isSubscriptionExpired()) {
                        $expired++;
                        $attributes['revoked_at'] = now();
                    } else {
                        $transientFailures++;
                    }

                    Log::warning('notifications.browser_push.delivery_failed', [
                        'delivery_attempt_id' => (int) $attempt->getKey(),
                        'recipient_id' => (int) $recipient->getKey(),
                        'subscription_id' => (int) $subscription->getKey(),
                        'endpoint_hash' => substr($endpointHash, 0, 12),
                        'expired' => $report->isSubscriptionExpired(),
                    ]);
                }

                $subscription->forceFill($attributes)->save();
            }
        } catch (Throwable $e) {
            $this->failAttempt($attempt, 'browser_push_flush_failed');

            Log::warning('notifications.browser_push.flush_failed', [
                'delivery_attempt_id' => (int) $attempt->getKey(),
                'recipient_id' => (int) $recipient->getKey(),
                'exception' => $e::class,
            ]);

            throw $e;
        }

        if ($delivered > 0) {
            $attempt->markSent();

            return;
        }

        // Every remaining endpoint is gone for good, so retrying can never
        // succeed; anything else is transient and must stay retryable.
        if ($transientFailures === 0) {
            $attempt->markSuppressed($expired > 0 ? 'browser_push_subscriptions_expired' : 'browser_push_no_reports');

            return;
        }

        $this->failAttempt($attempt, 'browser_push_delivery_failed');

        throw new RuntimeException('browser_push_delivery_failed');
    }

    private function suppressUnclaimed(int $recipientId, string $code): void
    {
        NotificationDeliveryAttempt::suppressUnclaimed($recipientId, NotificationDeliveryAttempt::CHANNEL_BROWSER_PUSH, $code);
    }

    private function failAttempt(NotificationDeliveryAttempt $attempt, string $code): void
    {
        if ($attempt->fresh()?->state !== NotificationDeliveryAttempt::STATE_PROCESSING) {
            return;
        }

        $attempt->markFailed($code, $this->backoffSeconds($attempt));
    }

    private function backoffSeconds(NotificationDeliveryAttempt $attempt): int
    {
        return self::BACKOFF_SECONDS[min((int) $attempt->attempts, count(self::BACKOFF_SECONDS) - 1)];
    }

    protected function makeWebPush(Notification $notification): BrowserWebPush
    {
        $webPush = new BrowserWebPush(
            [
                'VAPID' => [
                    'subject' => (string) config('edugames.notifications.browser_push.vapid.subject'),
                    'publicKey' => (string) config('edugames.notifications.browser_push.vapid.public_key'),
                    'privateKey' => (string) config('edugames.notifications.browser_push.vapid.private_key'),
                ],
            ],
            [
                'TTL' => (int) config('edugames.notifications.browser_push.ttl_seconds', 86400),
                'urgency' => $this->urgencyForNotification($notification),
                'batchSize' => (int) config('edugames.notifications.browser_push.batch_size', 200),
                'contentType' => 'application/json',
            ],
            clientOptions: $this->httpClientOptions(),
        );
        $webPush->setReuseVAPIDHeaders(true);

        return $webPush;
    }

    private function shouldSend(Notification $notification): bool
    {
        $explicit = data_get($notification->params, 'delivery.browser_push');

        if (is_bool($explicit)) {
            return $explicit;
        }

        // Every notification addressed to one account is eligible: some support and
        // refund ones intentionally store rendered text with no translation key, so
        // presence of a title or a body is the reliable test. A broadcast is excluded
        // because the prompt this channel is accepted on promises plan, payment and
        // security messages, not bulk announcements.
        if ((bool) $notification->is_broadcast) {
            return false;
        }

        return trim((string) ($notification->title ?? '')) !== ''
            || trim((string) ($notification->message ?? '')) !== '';
    }

    private function payloadForRecipient(NotificationRecipient $recipient): array
    {
        $presented = $this->notifications->presentRecipient($recipient) ?? [];
        $locale = $recipient->user?->preferredLocale() ?? Localization::defaultLocale();
        $detailUrl = Localization::path('/notifications/'.(string) $recipient->notification?->uuid, $locale);
        $message = trim((string) ($presented['preview'] ?? $presented['message'] ?? ''));

        return [
            'title' => trim((string) ($presented['title'] ?? __('notifications.title', locale: $locale))),
            'body' => $message,
            'icon' => '/images/pwa/icon-192.png',
            'badge' => '/images/pwa/badge-96.png',
            'tag' => (string) ($recipient->notification?->uuid ?? ('recipient-'.$recipient->getKey())),
            'data' => [
                'url' => $detailUrl,
                'notificationUuid' => (string) ($recipient->notification?->uuid ?? ''),
                'recipientId' => (int) $recipient->getKey(),
            ],
        ];
    }

    private function urgencyForNotification(Notification $notification): string
    {
        return match ((string) $notification->type) {
            'error', 'warning' => 'high',
            'success' => 'normal',
            default => 'normal',
        };
    }

    private function httpClientOptions(): array
    {
        $caBundle = trim((string) config('edugames.notifications.browser_push.ca_bundle', ''));

        // Never follow redirects: a push endpoint that 30x-bounces to an internal
        // host would otherwise turn the delivery worker into an SSRF proxy.
        $options = ['allow_redirects' => false];

        if ($caBundle !== '') {
            return $options + ['verify' => $caBundle];
        }

        return $options + ['verify' => (bool) config('edugames.notifications.browser_push.http_verify', true)];
    }
}
