<?php

use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Services\Notifications\TelegramNotificationDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const NEW_DEVICE_LOCALES = ['en', 'uz', 'ru', 'de', 'es'];

const NEW_DEVICE_PLACEHOLDERS = [':device', ':location', ':time'];

it('keeps the new-device alert keys and placeholders in parity across all five locales', function (): void {
    $params = ['device' => 'Firefox 152.0, macOS 14', 'location' => 'Toshkent', 'time' => '24.07.2026 09:34'];

    foreach (['notifications.account.new_device_title', 'notifications.account.new_device_message'] as $key) {
        foreach (NEW_DEVICE_LOCALES as $locale) {
            $raw = trans($key, [], $locale);
            expect($raw)->not->toBe($key);
            expect(trim((string) $raw))->not->toBe('');
        }
    }

    // Every locale's message must reference exactly the placeholders the code provides.
    foreach (NEW_DEVICE_LOCALES as $locale) {
        $raw = (string) trans('notifications.account.new_device_message', [], $locale);

        foreach (NEW_DEVICE_PLACEHOLDERS as $placeholder) {
            expect(str_contains($raw, $placeholder))->toBeTrue();
        }

        $rendered = (string) trans('notifications.account.new_device_message', $params, $locale);
        expect($rendered)
            ->toContain('Firefox 152.0, macOS 14')
            ->toContain('Toshkent')
            ->toContain('24.07.2026 09:34')
            ->not->toContain(':device')
            ->not->toContain(':location')
            ->not->toContain(':time');
    }
});

function newDeviceTelegramRecipient(User $user, string $locale = 'uz'): NotificationRecipient
{
    $device = App\Models\UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => substr(hash('sha256', 'telegram-origin'), 0, 40),
        'device_name' => 'Firefox 152.0, macOS 14',
        'last_used_at' => now(),
    ]);

    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => trans('notifications.account.new_device_title', [], $locale),
        'message_key' => 'notifications.account.new_device_message',
        'params' => [
            'device' => 'Firefox 152.0, macOS 14',
            'location' => 'Toshkent',
            'time' => '24.07.2026 09:34',
            'delivery' => ['browser_push' => true, 'telegram' => true],
            'security' => ['signed_in_at' => '2026-07-24T09:34:00+05:00', 'user_device_id' => 4242],
        ],
        'created_at' => now(),
    ]);

    return NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'origin_user_device_id' => $device->getKey(),
        'created_at' => now(),
    ]);
}

it('delivers the new-device alert to a linked Telegram chat once, out-of-band, without leaking secrets', function (): void {
    config()->set('edugames.notifications.telegram.enabled', true);
    config()->set('edugames.notifications.telegram.bot_token', '123456:test-token');
    config()->set('edugames.notifications.telegram.bot_username', 'EduGamesTestBot');
    config()->set('edugames.notifications.telegram.webhook_secret', str_repeat('s', 32));
    Queue::fake();
    Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

    $user = User::factory()->create(['locale' => 'uz']);
    TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '8100',
        'telegram_chat_id' => '8100',
        'active_identity' => '8100:8100',
        'locale' => 'uz',
        'categories' => ['system', 'billing'],
        'linked_at' => now(),
    ]);
    $recipient = newDeviceTelegramRecipient($user);

    $service = app(TelegramNotificationDeliveryService::class);
    $service->sendForRecipient($recipient);
    $service->sendForRecipient($recipient);

    expect(
        NotificationDeliveryAttempt::query()
            ->where('channel', NotificationDeliveryAttempt::CHANNEL_TELEGRAM)
            ->where('state', NotificationDeliveryAttempt::STATE_SENT)
            ->count()
    )->toBe(1);

    Http::assertSentCount(1);
    Http::assertSent(function ($request): bool {
        $text = (string) data_get($request->data(), 'text');

        return str_contains($text, 'Firefox 152.0, macOS 14')
            && str_contains($text, 'Toshkent')
            && ! str_contains($text, '4242')                     // no user_device_id
            && ! str_contains($text, '8100:8100')                // no active identity
            && ! str_contains($text, '2026-07-24T09:34:00')      // no raw ISO signed_in_at
            && ! str_contains($text, 'user_device_id');
    });
});
