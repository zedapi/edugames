<?php

use App\Jobs\SendBrowserPushForRecipientJob;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Services\Billing\SubscriptionReminderService;
use App\Services\Notifications\TelegramNotificationDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.notifications.telegram.enabled', true);
    config()->set('edugames.notifications.telegram.bot_token', '123456:test-token');
    config()->set('edugames.notifications.telegram.bot_username', 'EduGamesTestBot');
    config()->set('edugames.notifications.telegram.webhook_secret', str_repeat('s', 32));
    Queue::fake();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
});

function linkedTelegramUser(string $identity): User
{
    $user = User::factory()->create(['locale' => 'en']);

    TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => $identity,
        'telegram_chat_id' => $identity,
        'active_identity' => TelegramConnection::identityKey($identity, $identity),
        'locale' => 'en',
        'categories' => ['billing', 'system'],
        'linked_at' => now(),
    ]);

    return $user;
}

function billingRecipientFor(User $user, string $messageKey): NotificationRecipient
{
    $notification = Notification::query()->create([
        'type' => 'info',
        'title' => 'Subscription',
        'message_key' => $messageKey,
        'params' => ['plan' => 'Premium', 'date' => '23.07.2026', 'days' => -1],
        'link' => route('pricing.index', ['locale' => 'en']),
        'created_at' => now(),
    ]);

    return NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);
}

it('never delivers a post-expiry win-back to a linked chat', function (string $messageKey): void {
    $user = linkedTelegramUser('8001');
    $recipient = billingRecipientFor($user, $messageKey);

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    expect(NotificationDeliveryAttempt::query()
        ->where('notification_recipient_id', $recipient->getKey())
        ->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)
        ->exists())->toBeFalse()
        ->and($recipient->fresh())->not->toBeNull();

    Http::assertNothingSent();
})->with(array_values(SubscriptionReminderService::POST_EXPIRY_MESSAGE_KEYS));

it('still delivers the pre-expiry reminder and the renewal-held notice to the chat', function (string $messageKey): void {
    $user = linkedTelegramUser('8002');
    $recipient = billingRecipientFor($user, $messageKey);

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    expect(NotificationDeliveryAttempt::query()
        ->where('notification_recipient_id', $recipient->getKey())
        ->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)
        ->where('state', NotificationDeliveryAttempt::STATE_SENT)
        ->exists())->toBeTrue();

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage'));
})->with([
    'notifications.billing.subscription_expiring_message',
    'notifications.billing.subscription_renewal_held_message',
]);

it('suppresses exactly the keys the reminder service produces after a plan ends', function (): void {
    $service = app(SubscriptionReminderService::class);
    $method = new ReflectionMethod($service, 'notificationKeys');
    $subscription = new App\Models\Subscription(['plan_id' => null]);

    foreach (SubscriptionReminderService::WIN_BACK_AFTER as $days) {
        foreach ([0, 3] as $sets) {
            [, $messageKey] = $method->invoke($service, $subscription, $days, $sets, null);

            $recipient = billingRecipientFor(linkedTelegramUser('83'.abs($days).$sets), $messageKey);
            app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

            expect(NotificationDeliveryAttempt::query()
                ->where('notification_recipient_id', $recipient->getKey())
                ->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)
                ->exists())->toBeFalse("{$messageKey} reached the Telegram channel");
        }
    }

    Http::assertNothingSent();
});

it('drains a Telegram attempt written before the refusal existed', function (): void {
    $user = linkedTelegramUser('8004');
    $recipient = billingRecipientFor($user, 'notifications.billing.subscription_lapsed_message');

    $attempt = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_TELEGRAM,
        'state' => NotificationDeliveryAttempt::STATE_PENDING,
        'context' => ['kind' => 'notification_recipient', 'notification_id' => (int) $recipient->notification_id],
    ]);

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    expect($attempt->fresh()->state)->toBe(NotificationDeliveryAttempt::STATE_SUPPRESSED)
        ->and(NotificationDeliveryAttempt::query()->claimable()->whereKey($attempt->getKey())->exists())->toBeFalse();

    Http::assertNothingSent();
});

it('drains only the attempts of a key the channel refuses', function (): void {
    $user = linkedTelegramUser('8005');
    $allowed = billingRecipientFor($user, 'notifications.billing.subscription_expiring_message');

    $attempt = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $allowed->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_TELEGRAM,
        'state' => NotificationDeliveryAttempt::STATE_FAILED,
        'context' => ['kind' => 'notification_recipient', 'notification_id' => (int) $allowed->notification_id],
    ]);

    $allowed->notification->forceFill(['params' => ['delivery' => ['telegram' => false]]])->save();

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($allowed->fresh());

    expect($attempt->fresh()->state)->toBe(NotificationDeliveryAttempt::STATE_FAILED);
});

it('refuses a win-back even when a caller sets the explicit Telegram flag', function (): void {
    $user = linkedTelegramUser('8006');
    $recipient = billingRecipientFor($user, SubscriptionReminderService::POST_EXPIRY_MESSAGE_KEYS['default']);
    $recipient->notification->forceFill(['params' => ['delivery' => ['telegram' => true]]])->save();

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient->fresh());

    expect(NotificationDeliveryAttempt::query()
        ->where('notification_recipient_id', $recipient->getKey())
        ->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)
        ->exists())->toBeFalse();

    Http::assertNothingSent();
});

it('leaves the win-back on browser push, which the owner kept (O-261)', function (): void {
    $user = linkedTelegramUser('8007');

    Queue::fake();

    billingRecipientFor($user, SubscriptionReminderService::POST_EXPIRY_MESSAGE_KEYS['default']);

    Queue::assertPushed(SendBrowserPushForRecipientJob::class);
});

it('drains a Telegram attempt whose processing lease has expired', function (): void {
    $user = linkedTelegramUser('8008');
    $recipient = billingRecipientFor($user, SubscriptionReminderService::POST_EXPIRY_MESSAGE_KEYS['default']);

    $stale = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_TELEGRAM,
        'state' => NotificationDeliveryAttempt::STATE_PROCESSING,
        'processing_at' => now()->subSeconds(NotificationDeliveryAttempt::PROCESSING_LEASE_SECONDS + 60),
        'context' => ['kind' => 'notification_recipient', 'notification_id' => (int) $recipient->notification_id],
    ]);

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    expect($stale->fresh()->state)->toBe(NotificationDeliveryAttempt::STATE_SUPPRESSED);
});

it('leaves a Telegram attempt whose worker still holds the lease', function (): void {
    $user = linkedTelegramUser('8009');
    $recipient = billingRecipientFor($user, SubscriptionReminderService::POST_EXPIRY_MESSAGE_KEYS['freeze']);

    $live = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_TELEGRAM,
        'state' => NotificationDeliveryAttempt::STATE_PROCESSING,
        'processing_at' => now()->subSeconds(5),
        'context' => ['kind' => 'notification_recipient', 'notification_id' => (int) $recipient->notification_id],
    ]);

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    expect($live->fresh()->state)->toBe(NotificationDeliveryAttempt::STATE_PROCESSING);
});
