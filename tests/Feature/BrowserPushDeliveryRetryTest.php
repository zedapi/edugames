<?php

use App\Console\Commands\DispatchPendingNotificationDeliveriesCommand;
use App\Jobs\SendBrowserPushForRecipientJob;
use App\Models\BrowserPushSubscription;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Models\UserDevice;
use App\Rules\PublicHttpsEndpoint;
use App\Services\Notifications\BrowserPushDeliveryService;
use App\Services\Notifications\BrowserWebPush;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Minishlink\WebPush\VAPID;

uses(RefreshDatabase::class);

/**
 * Throwaway P-256 material, generated once per process rather than pinned as literals.
 * Real key agreement runs during encryption, so placeholders cannot reach the delivery
 * path — but a committed P-256 literal reads as a credential to the secret scanner, and
 * hand-waiving it in `.gitleaks.toml` is what this file used to require.
 *
 * @return array{publicKey: string, privateKey: string}
 */
function pushTestVapidKeys(): array
{
    static $keys = null;

    return $keys ??= VAPID::createVapidKeys();
}

/**
 * A subscriber's `p256dh` and `auth` secret. The public value is a second P-256 point; the
 * auth secret is the 16 random bytes RFC 8291 asks for, base64url without padding.
 *
 * @return array{public: string, auth: string}
 */
function pushTestSubscriberKeys(): array
{
    static $keys = null;

    return $keys ??= [
        'public' => VAPID::createVapidKeys()['publicKey'],
        'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
    ];
}

beforeEach(function (): void {
    app()->instance(PublicHttpsEndpoint::class, new class extends PublicHttpsEndpoint
    {
        protected function resolve(string $host): array
        {
            return match ($host) {
                'push.example.test' => ['8.8.8.8'],
                'changed.example.test' => ['100.64.0.10'],
                default => [],
            };
        }
    });
    // Creating a recipient queues its own delivery job; faking keeps each test to
    // the single explicit service call it asserts on.
    Queue::fake();
    config()->set('edugames.notifications.browser_push.enabled', true);
    config()->set('edugames.notifications.browser_push.vapid.subject', 'mailto:ops@example.test');
    config()->set('edugames.notifications.browser_push.vapid.public_key', pushTestVapidKeys()['publicKey']);
    config()->set('edugames.notifications.browser_push.vapid.private_key', pushTestVapidKeys()['privateKey']);
});

/**
 * Swap the outbound Guzzle handler so every queued push resolves to a scripted
 * status code without leaving the test process.
 *
 * @param  array<int, int>  $statuses
 */
function fakePushDelivery(array $statuses): void
{
    app()->bind(BrowserPushDeliveryService::class, function ($app) use ($statuses) {
        return new class($app->make(App\Services\Notifications\BrowserPushSubscriptionService::class), $app->make(App\Services\Notifications\NotificationService::class), $app->make(PublicHttpsEndpoint::class), $statuses) extends BrowserPushDeliveryService
        {
            /** @param array<int, int> $statuses */
            public function __construct(
                App\Services\Notifications\BrowserPushSubscriptionService $subscriptions,
                App\Services\Notifications\NotificationService $notifications,
                PublicHttpsEndpoint $endpoints,
                private readonly array $statuses,
            ) {
                parent::__construct($subscriptions, $notifications, $endpoints);
            }

            protected function makeWebPush(Notification $notification): BrowserWebPush
            {
                $mock = new MockHandler(array_map(
                    static fn (int $status): Response => new Response($status),
                    $this->statuses,
                ));

                return new BrowserWebPush(
                    [
                        'VAPID' => [
                            'subject' => (string) config('edugames.notifications.browser_push.vapid.subject'),
                            'publicKey' => (string) config('edugames.notifications.browser_push.vapid.public_key'),
                            'privateKey' => (string) config('edugames.notifications.browser_push.vapid.private_key'),
                        ],
                    ],
                    ['TTL' => 60, 'contentType' => 'application/json'],
                    clientOptions: ['handler' => HandlerStack::create($mock)],
                );
            }
        };
    });
}

function pushBillingRecipient(User $user): NotificationRecipient
{
    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'Subscription expiring',
        'message_key' => 'notifications.billing.subscription_expiring_message',
        'params' => [
            'plan' => 'Premium',
            'days' => 3,
            'date' => '23.07.2026',
            'delivery' => ['browser_push' => true],
        ],
        'created_at' => now(),
    ]);

    return NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);
}

function pushAccountRecipient(User $user): NotificationRecipient
{
    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'New device sign-in',
        'message_key' => 'notifications.account.new_device_message',
        'params' => [
            'device' => 'Chrome, Windows',
            'location' => 'Tashkent',
            'time' => '09.12.2026 10:00',
        ],
        'created_at' => now(),
    ]);

    return NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);
}

function pushSubscriptionFor(User $user, string $endpointSuffix, ?int $userDeviceId = null): BrowserPushSubscription
{
    $endpoint = 'https://push.example.test/'.$endpointSuffix;

    return BrowserPushSubscription::query()->create([
        'user_id' => $user->getKey(),
        'user_device_id' => $userDeviceId,
        'endpoint_hash' => hash('sha256', $endpoint),
        'endpoint' => $endpoint,
        'public_key' => pushTestSubscriberKeys()['public'],
        'auth_token' => pushTestSubscriberKeys()['auth'],
        'content_encoding' => 'aes128gcm',
        'locale' => 'en',
        'last_seen_at' => now(),
    ]);
}

it('sends a new-login push only to subscriptions from older sessions', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $olderSession = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'push-older-session',
        'device_name' => 'Chrome 150.0, Windows',
        'signed_in_at' => now()->subDay(),
        'last_used_at' => now()->subMinute(),
    ]);
    $originSession = UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'push-origin-session',
        'device_name' => 'Firefox 152.0, Windows',
        'signed_in_at' => now(),
        'last_used_at' => now(),
    ]);
    $olderSubscription = pushSubscriptionFor($user, 'older-session', $olderSession->getKey());
    $originSubscription = pushSubscriptionFor($user, 'origin-session', $originSession->getKey());
    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'New device sign-in',
        'message_key' => 'notifications.account.new_device_message',
        'params' => [
            'device' => 'Firefox 152.0, Windows',
            'location' => 'Local network',
            'time' => '24.07.2026 12:00',
            'delivery' => ['browser_push' => true],
        ],
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'origin_user_device_id' => $originSession->getKey(),
        'session_targeted' => true,
        'created_at' => now(),
    ]);
    DB::table('notification_recipient_session_targets')->insert([
        'notification_recipient_id' => $recipient->getKey(),
        'user_device_id' => $olderSession->getKey(),
    ]);
    $originSession->delete();
    $recipient->refresh();

    fakePushDelivery([201]);
    app(BrowserPushDeliveryService::class)->sendForRecipient($recipient);

    expect($olderSubscription->fresh()->last_success_at)->not->toBeNull()
        ->and($originSubscription->fresh()->last_used_at)->toBeNull();
});

it('marks the delivery attempt sent when at least one endpoint accepts the push', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    pushSubscriptionFor($user, 'ok');
    $recipient = pushBillingRecipient($user);

    fakePushDelivery([201]);
    app(BrowserPushDeliveryService::class)->sendForRecipient($recipient);

    $attempt = NotificationDeliveryAttempt::query()
        ->where('channel', NotificationDeliveryAttempt::CHANNEL_BROWSER_PUSH)
        ->firstOrFail();

    expect($attempt->state)->toBe(NotificationDeliveryAttempt::STATE_SENT);
    expect($attempt->attempts)->toBe(1);
});

it('sends keyed account and security notifications by default', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    pushSubscriptionFor($user, 'account-alert');
    $recipient = pushAccountRecipient($user);

    fakePushDelivery([201]);
    app(BrowserPushDeliveryService::class)->sendForRecipient($recipient);

    expect(NotificationDeliveryAttempt::query()
        ->where('channel', NotificationDeliveryAttempt::CHANNEL_BROWSER_PUSH)
        ->sole()
        ->state)->toBe(NotificationDeliveryAttempt::STATE_SENT);
});

it('keeps a transient push failure retryable instead of losing it permanently', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $subscription = pushSubscriptionFor($user, 'flaky');
    $recipient = pushBillingRecipient($user);

    fakePushDelivery([503]);

    expect(fn () => app(BrowserPushDeliveryService::class)->sendForRecipient($recipient))
        ->toThrow(RuntimeException::class);

    $attempt = NotificationDeliveryAttempt::query()
        ->where('channel', NotificationDeliveryAttempt::CHANNEL_BROWSER_PUSH)
        ->firstOrFail();

    expect($attempt->state)->toBe(NotificationDeliveryAttempt::STATE_FAILED);
    expect($attempt->failure_code)->toBe('browser_push_delivery_failed');
    expect($attempt->next_retry_at)->not->toBeNull();

    // A 503 is not an expired subscription, so the endpoint must stay usable.
    expect($subscription->fresh()->revoked_at)->toBeNull();
});

it('suppresses instead of retrying when every endpoint is permanently gone', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $subscription = pushSubscriptionFor($user, 'expired');
    $recipient = pushBillingRecipient($user);

    fakePushDelivery([410]);
    app(BrowserPushDeliveryService::class)->sendForRecipient($recipient);

    $attempt = NotificationDeliveryAttempt::query()
        ->where('channel', NotificationDeliveryAttempt::CHANNEL_BROWSER_PUSH)
        ->firstOrFail();

    expect($attempt->state)->toBe(NotificationDeliveryAttempt::STATE_SUPPRESSED);
    expect($attempt->failure_code)->toBe('browser_push_subscriptions_expired');
    expect($subscription->fresh()->revoked_at)->not->toBeNull();
});

it('re-dispatches claimable browser push attempts from the scheduler command', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $recipient = pushBillingRecipient($user);

    // Creating the recipient already queues its first delivery attempt; reset the
    // fake so the assertion below measures only the scheduler's re-dispatch.
    Queue::fake();

    NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_BROWSER_PUSH,
        'state' => NotificationDeliveryAttempt::STATE_FAILED,
        'attempts' => 1,
        'failed_at' => now()->subMinutes(5),
        'next_retry_at' => now()->subMinute(),
        'context' => ['kind' => 'notification_recipient'],
    ]);

    $this->artisan(DispatchPendingNotificationDeliveriesCommand::class)->assertSuccessful();

    Queue::assertPushed(SendBrowserPushForRecipientJob::class, 1);
});

it('keeps a broadcast out of browser push while a one-account notification still goes', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    pushSubscriptionFor($user, 'broadcast-gate');

    $broadcast = Notification::query()->create([
        'type' => 'info',
        'title' => 'Platform announcement',
        'message' => 'We shipped something new.',
        'is_broadcast' => true,
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $broadcast->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    fakePushDelivery([201]);
    app(BrowserPushDeliveryService::class)->sendForRecipient($recipient);

    expect(NotificationDeliveryAttempt::query()
        ->where('channel', NotificationDeliveryAttempt::CHANNEL_BROWSER_PUSH)
        ->count())->toBe(0);

    app(BrowserPushDeliveryService::class)->sendForRecipient(pushAccountRecipient($user));

    expect(NotificationDeliveryAttempt::query()
        ->where('channel', NotificationDeliveryAttempt::CHANNEL_BROWSER_PUSH)
        ->sole()
        ->state)->toBe(NotificationDeliveryAttempt::STATE_SENT);
});

it('revokes a subscription whose endpoint no longer resolves to a public address', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $public = pushSubscriptionFor($user, 'public');
    $changed = pushSubscriptionFor($user, 'changed');
    $changed->forceFill([
        'endpoint' => 'https://changed.example.test/changed',
        'endpoint_hash' => hash('sha256', 'https://changed.example.test/changed'),
    ])->save();

    fakePushDelivery([201]);
    app(BrowserPushDeliveryService::class)->sendForRecipient(pushBillingRecipient($user));

    expect($changed->fresh()->revoked_at)->not->toBeNull()
        ->and($changed->fresh()->last_success_at)->toBeNull()
        ->and($public->fresh()->revoked_at)->toBeNull()
        ->and($public->fresh()->last_success_at)->not->toBeNull();
});

it('keeps a subscription whose endpoint does not resolve right now', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $subscription = pushSubscriptionFor($user, 'silent');
    $subscription->forceFill([
        'endpoint' => 'https://silent.example.test/silent',
        'endpoint_hash' => hash('sha256', 'https://silent.example.test/silent'),
    ])->save();

    fakePushDelivery([]);

    expect(fn () => app(BrowserPushDeliveryService::class)->sendForRecipient(pushBillingRecipient($user)))
        ->toThrow(RuntimeException::class, 'browser_push_delivery_failed');
    expect($subscription->fresh()->revoked_at)->toBeNull();
});
