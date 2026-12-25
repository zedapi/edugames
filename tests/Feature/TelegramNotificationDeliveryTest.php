<?php

use App\Jobs\SendTelegramForRecipientJob;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Services\Notifications\TelegramNotificationDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.notifications.telegram.enabled', true);
    config()->set('edugames.notifications.telegram.bot_token', '123456:test-token');
    config()->set('edugames.notifications.telegram.bot_username', 'EduGamesTestBot');
    config()->set('edugames.notifications.telegram.webhook_secret', str_repeat('s', 32));
    Queue::fake();
});

function telegramBillingRecipient(User $user, int $days = 3): NotificationRecipient
{
    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'Subscription expiring',
        'message_key' => 'notifications.billing.subscription_expiring_message',
        'params' => [
            'plan' => 'Premium',
            'days' => $days,
            'date' => '23.07.2026',
            'delivery' => ['telegram' => true],
        ],
        'created_at' => now(),
    ]);

    return NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);
}

it('sends allowed billing notifications through the canonical localized renderer once', function (): void {
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    $user = User::factory()->create(['locale' => 'en']);
    TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '7001',
        'telegram_chat_id' => '7001',
        'active_identity' => '7001:7001',
        'locale' => 'en',
        'categories' => ['billing'],
        'linked_at' => now(),
    ]);
    $recipient = telegramBillingRecipient($user);

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);
    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    expect(NotificationDeliveryAttempt::query()->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)->where('state', NotificationDeliveryAttempt::STATE_SENT)->count())->toBe(1);

    Http::assertSentCount(1);
    Http::assertSent(function ($request): bool {
        $data = $request->data();

        return data_get($data, 'parse_mode') === 'HTML'
            && str_contains((string) data_get($data, 'text'), '<b>')
            && str_contains((string) data_get($data, 'text'), 'Premium')
            && data_get($data, 'reply_markup.inline_keyboard.0.0.text') === 'Renew plan'
            && str_contains((string) data_get($data, 'reply_markup.inline_keyboard.0.0.url'), '/notifications/');
    });
});

it('suppresses unkeyed notification content by default', function (): void {
    Http::fake();

    $user = User::factory()->create(['locale' => 'en']);
    TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '7002',
        'telegram_chat_id' => '7002',
        'active_identity' => '7002:7002',
        'linked_at' => now(),
    ]);
    $notification = Notification::query()->create([
        'type' => 'info',
        'title' => 'Internal note',
        'message' => 'Unkeyed admin text',
        'params' => ['delivery' => ['telegram' => true]],
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    expect(NotificationDeliveryAttempt::query()->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)->count())->toBe(0);
    Http::assertNothingSent();
});

it('makes a Telegram 403 rejection terminal and stops the scheduler re-queueing it', function (): void {
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 403], 403),
    ]);

    $user = User::factory()->create(['locale' => 'en']);
    $connection = TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '7003',
        'telegram_chat_id' => '7003',
        'active_identity' => '7003:7003',
        'categories' => ['billing'],
        'linked_at' => now(),
    ]);
    $recipient = telegramBillingRecipient($user, 1);

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    $attempt = NotificationDeliveryAttempt::query()->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)->sole();

    expect($connection->fresh()->disabled_at)->not->toBeNull()
        ->and($attempt->state)->toBe(NotificationDeliveryAttempt::STATE_SUPPRESSED)
        ->and($attempt->next_retry_at)->toBeNull();

    Queue::fake();

    $this->artisan('notifications:dispatch-pending-deliveries')->assertSuccessful();

    Queue::assertNotPushed(SendTelegramForRecipientJob::class);
});

it('keeps the connection and schedules a retry when Telegram refuses the application token', function (): void {
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 401], 401),
    ]);
    Log::spy();

    $user = User::factory()->create(['locale' => 'en']);
    $connection = TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '7013',
        'telegram_chat_id' => '7013',
        'active_identity' => '7013:7013',
        'categories' => ['billing'],
        'linked_at' => now(),
    ]);
    $recipient = telegramBillingRecipient($user, 1);

    expect(fn () => app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient))
        ->toThrow(RuntimeException::class, 'telegram_token_refused');

    $attempt = NotificationDeliveryAttempt::query()->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)->sole();

    expect($connection->fresh()->disabled_at)->toBeNull()
        ->and($attempt->state)->toBe('failed')
        ->and($attempt->failure_code)->toBe('telegram_token_refused')
        ->and((int) now()->diffInSeconds($attempt->next_retry_at))->toBeBetween(290, 300);

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message, array $context = []): bool => $message === 'telegram.bot_api.token_refused'
            && ! str_contains((string) json_encode($context), 'test-token')
    )->once();
});

it('retries a transient Telegram rejection until the attempt ceiling', function (): void {
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 500], 500),
    ]);

    $user = User::factory()->create(['locale' => 'en']);
    TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '7004',
        'telegram_chat_id' => '7004',
        'active_identity' => '7004:7004',
        'categories' => ['billing'],
        'linked_at' => now(),
    ]);
    $recipient = telegramBillingRecipient($user);
    $service = app(TelegramNotificationDeliveryService::class);

    for ($i = 0; $i < NotificationDeliveryAttempt::MAX_ATTEMPTS; $i++) {
        NotificationDeliveryAttempt::query()
            ->where('state', NotificationDeliveryAttempt::STATE_FAILED)
            ->update(['next_retry_at' => now()->subMinute()]);

        try {
            $service->sendForRecipient($recipient);
        } catch (RuntimeException) {
            // Transient failures rethrow so the queue worker records the failure.
        }
    }

    $attempt = NotificationDeliveryAttempt::query()->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)->sole();

    expect($attempt->attempts)->toBe(NotificationDeliveryAttempt::MAX_ATTEMPTS)
        ->and($attempt->state)->toBe(NotificationDeliveryAttempt::STATE_SUPPRESSED)
        ->and($attempt->next_retry_at)->toBeNull();

    Queue::fake();

    $this->artisan('notifications:dispatch-pending-deliveries')->assertSuccessful();

    Queue::assertNotPushed(SendTelegramForRecipientJob::class);
});

it('recovers a delivery attempt abandoned by a dead worker', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $recipient = telegramBillingRecipient($user);

    $attempt = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_TELEGRAM,
        'state' => NotificationDeliveryAttempt::STATE_PROCESSING,
        'processing_at' => now()->subSeconds(NotificationDeliveryAttempt::PROCESSING_LEASE_SECONDS + 60),
    ]);

    Queue::fake();

    $this->artisan('notifications:dispatch-pending-deliveries')->assertSuccessful();

    Queue::assertPushed(SendTelegramForRecipientJob::class, 1);
    expect(NotificationDeliveryAttempt::claim((int) $attempt->getKey()))->toBeTrue();
});

it('never re-dispatches a delivery attempt still inside its processing lease', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $recipient = telegramBillingRecipient($user);

    $attempt = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_TELEGRAM,
        'state' => NotificationDeliveryAttempt::STATE_PROCESSING,
        'processing_at' => now()->subSeconds(30),
    ]);

    Queue::fake();

    $this->artisan('notifications:dispatch-pending-deliveries')->assertSuccessful();

    Queue::assertNotPushed(SendTelegramForRecipientJob::class);
    expect(NotificationDeliveryAttempt::claim((int) $attempt->getKey()))->toBeFalse();
});

it('sends the full notification body, not the 120-character dropdown teaser', function (): void {
    Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

    $user = User::factory()->create(['locale' => 'uz']);
    TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '7010',
        'telegram_chat_id' => '7010',
        'active_identity' => '7010:7010',
        'locale' => 'uz',
        'categories' => ['billing'],
        'linked_at' => now(),
    ]);
    $recipient = telegramBillingRecipient($user);

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    Http::assertSent(function ($request): bool {
        $text = (string) data_get($request->data(), 'text');

        // The uz billing body runs past 120 chars; the teaser would end in an ellipsis.
        return mb_strlen($text) > 140
            && ! str_contains($text, '...')
            && str_contains($text, 'Premium');
    });
});

/**
 * Regression: a worker killed by OOM or the job timeout never reaches
 * markFailed(), so counting attempts only there let a crash-looping delivery be
 * re-claimed forever once its lease expired, never approaching MAX_ATTEMPTS.
 */
it('counts a claim that never reports back, so a crash loop still terminates', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $recipient = telegramBillingRecipient($user);

    $attempt = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_TELEGRAM,
        'state' => NotificationDeliveryAttempt::STATE_PENDING,
    ]);

    $claims = 0;

    for ($i = 0; $i < NotificationDeliveryAttempt::MAX_ATTEMPTS + 3; $i++) {
        if (NotificationDeliveryAttempt::claim((int) $attempt->getKey())) {
            $claims++;
        }

        // Simulate the worker dying mid-flight: the lease expires untouched.
        NotificationDeliveryAttempt::query()
            ->whereKey($attempt->getKey())
            ->update(['processing_at' => now()->subSeconds(NotificationDeliveryAttempt::PROCESSING_LEASE_SECONDS + 60)]);
    }

    expect($claims)->toBe(NotificationDeliveryAttempt::MAX_ATTEMPTS)
        ->and(NotificationDeliveryAttempt::claim((int) $attempt->getKey()))->toBeFalse();
});

/**
 * Measured against the live Bot API on 2026-12-10: a "<" that opens no tag is answered
 * with `can't parse entities: Unsupported start tag`, and the whole message is lost.
 * `strip_tags()` keeps such a "<", so the renderer must escape it.
 */
it('escapes an angle bracket the body carries so the Bot API can parse the message', function (): void {
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    $user = User::factory()->create(['locale' => 'en']);
    TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '7009',
        'telegram_chat_id' => '7009',
        'active_identity' => '7009:7009',
        'locale' => 'en',
        'categories' => ['billing', 'system'],
        'linked_at' => now(),
    ]);

    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'Subscription expiring',
        'message_key' => 'notifications.billing.subscription_expiring_message',
        'params' => [
            'plan' => '5 < 10 > 4',
            'days' => 3,
            'date' => '23.07.2026',
            'delivery' => ['telegram' => true],
        ],
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    app(TelegramNotificationDeliveryService::class)->sendForRecipient($recipient);

    Http::assertSent(function ($request): bool {
        $text = (string) data_get($request->data(), 'text');

        return str_contains($text, '5 &lt; 10')
            && str_contains($text, '10 &gt; 4')
            && preg_match('/<(?!\/?(?:a|b|strong|i|em|u|s|del|code|pre)\b)/', $text) !== 1;
    });
});
