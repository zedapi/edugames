<?php

use App\Console\Commands\DispatchPendingNotificationDeliveriesCommand;
use App\Enums\EmailNotificationCategory;
use App\Jobs\SendBrowserPushForRecipientJob;
use App\Jobs\SendEmailForRecipientJob;
use App\Jobs\SendTelegramForRecipientJob;
use App\Models\BrowserPushSubscription;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\TelegramConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.notifications.telegram.enabled', true);
    config()->set('edugames.notifications.telegram.bot_token', '123456:test-token');
    config()->set('edugames.notifications.telegram.bot_username', 'EduGamesTestBot');
    config()->set('edugames.notifications.telegram.webhook_secret', str_repeat('s', 32));
    config()->set('edugames.notifications.browser_push.enabled', true);
    config()->set('edugames.notifications.browser_push.vapid.subject', 'mailto:ops@example.test');
    config()->set('edugames.notifications.browser_push.vapid.public_key', 'public');
    config()->set('edugames.notifications.browser_push.vapid.private_key', 'private');
    config()->set('edugames.notifications.email.broadcast_enabled', true);
    config()->set('edugames.notifications.email.broadcast_frozen', false);
    config()->set('mail.return_path.address', 'bounce@edugames.test');
    config()->set('edugames.notifications.email.webhook_secret', 'feedback-secret');
    Queue::fake();
    Http::fake();
    Mail::fake();
});

function retirementJobs(): array
{
    return [
        'telegram' => SendTelegramForRecipientJob::class,
        'browser_push' => SendBrowserPushForRecipientJob::class,
        'email' => SendEmailForRecipientJob::class,
    ];
}

function retirementNotification(): Notification
{
    return Notification::query()->create([
        'type' => 'warning',
        'title' => 'Subscription expiring',
        'message' => 'Subscription expiring',
        'message_key' => 'notifications.billing.subscription_expiring_message',
        'params' => [
            'plan' => 'Premium',
            'days' => 3,
            'date' => '23.07.2026',
            'delivery' => [
                'telegram' => true,
                'browser_push' => true,
                'email' => true,
                'email_category' => EmailNotificationCategory::Updates->value,
            ],
        ],
        'created_at' => now(),
    ]);
}

function retirementAttempt(Notification $notification, User $user, string $channel, array $attributes = []): NotificationDeliveryAttempt
{
    $recipientId = DB::table('notification_recipients')->insertGetId([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    return NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipientId,
        'channel' => $channel,
        'state' => 'failed',
        'attempts' => 1,
        'next_retry_at' => now()->subMinute(),
        'context' => ['kind' => 'notification_recipient', 'notification_id' => $notification->getKey()],
        ...$attributes,
    ]);
}

function makeReachable(User $user): void
{
    TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '7'.$user->getKey(),
        'telegram_chat_id' => '7'.$user->getKey(),
        'active_identity' => '7'.$user->getKey().':7'.$user->getKey(),
        'categories' => ['billing'],
        'linked_at' => now(),
    ]);
    BrowserPushSubscription::query()->create([
        'user_id' => $user->getKey(),
        'endpoint_hash' => hash('sha256', 'https://push.example.test/'.$user->getKey()),
        'endpoint' => 'https://push.example.test/'.$user->getKey(),
        'public_key' => 'key',
        'auth_token' => 'auth',
        'content_encoding' => 'aes128gcm',
        'locale' => 'en',
        'last_seen_at' => now(),
    ]);
}

function sendAttempt(NotificationDeliveryAttempt $attempt): void
{
    $job = retirementJobs()[$attempt->channel];
    app()->call([new $job((int) $attempt->notification_recipient_id), 'handle']);
}

it('dispatches a reachable delivery that waits behind a full window of unreachable ones', function (string $channel): void {
    $job = retirementJobs()[$channel];
    $notification = retirementNotification();

    foreach (User::factory()->count(200)->create() as $user) {
        retirementAttempt($notification, $user, $channel);
    }

    if ($channel === 'email') {
        DB::table('users')->update(['deleted_at' => now()]);
    }

    $reachable = User::factory()->create();
    makeReachable($reachable);
    $live = retirementAttempt($notification, $reachable, $channel);

    $this->artisan(DispatchPendingNotificationDeliveriesCommand::class)->assertSuccessful();

    $dispatched = Queue::pushed($job);
    expect($dispatched)->toHaveCount(200);
    $dispatched->each(fn (object $pending) => app()->call([$pending, 'handle']));

    Queue::fake();
    $this->artisan(DispatchPendingNotificationDeliveriesCommand::class)->assertSuccessful();

    Queue::assertPushed($job, 1);
    Queue::assertPushed($job, fn (object $pending): bool => (new ReflectionProperty($pending, 'recipientId'))
        ->getValue($pending) === (int) $live->notification_recipient_id);
})->with(['telegram', 'browser_push', 'email']);

it('retires an attempt whose recipient is gone in every channel', function (string $channel, Closure $remove): void {
    $user = User::factory()->create();
    makeReachable($user);
    $attempt = retirementAttempt(retirementNotification(), $user, $channel);
    $remove($user);

    sendAttempt($attempt);

    expect($attempt->fresh()->state)->toBe('suppressed')
        ->and($attempt->fresh()->failure_code)->toBe('recipient_unavailable')
        ->and($attempt->fresh()->next_retry_at)->toBeNull();
})->with(['telegram', 'browser_push', 'email'])->with([
    'account closed' => [fn (User $user) => DB::table('users')->where('id', $user->getKey())->update(['deleted_at' => now()])],
    'notification deleted by its reader' => [fn (User $user) => NotificationRecipient::query()->where('user_id', $user->getKey())->update(['is_delete' => true])],
]);

it('retires an attempt whose channel endpoint is gone', function (string $channel, Closure $remove, string $code): void {
    $user = User::factory()->create();
    makeReachable($user);
    $attempt = retirementAttempt(retirementNotification(), $user, $channel);
    $remove();

    sendAttempt($attempt);

    expect($attempt->fresh()->state)->toBe('suppressed')
        ->and($attempt->fresh()->failure_code)->toBe($code);
})->with([
    'chat unlinked' => ['telegram', fn () => TelegramConnection::query()->update(['revoked_at' => now()]), 'telegram_connection_missing'],
    'chat blocked the bot' => ['telegram', fn () => TelegramConnection::query()->update(['disabled_at' => now()]), 'telegram_connection_missing'],
    'push subscription revoked' => ['browser_push', fn () => BrowserPushSubscription::query()->update(['revoked_at' => now()]), 'browser_push_subscription_missing'],
]);

it('keeps an attempt retryable while its channel is not configured on the server', function (string $channel, string $setting): void {
    $attempt = retirementAttempt(retirementNotification(), User::factory()->create(), $channel);
    config()->set($setting, '');

    sendAttempt($attempt);

    expect($attempt->fresh()->state)->toBe('failed')
        ->and(NotificationDeliveryAttempt::query()->claimable()->count())->toBe(1);
})->with([
    'telegram' => ['telegram', 'edugames.notifications.telegram.bot_token'],
    'browser push' => ['browser_push', 'edugames.notifications.browser_push.vapid.private_key'],
    'email' => ['email', 'edugames.notifications.email.webhook_secret'],
]);

it('leaves an unreachable attempt to the worker that holds its lease', function (string $channel): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $attempt = retirementAttempt(retirementNotification(), $user, $channel, [
        'state' => 'processing',
        'processing_at' => now()->subSeconds(899),
        'next_retry_at' => null,
    ]);
    DB::table('users')->where('id', $user->getKey())->update(['deleted_at' => now()]);

    sendAttempt($attempt);
    expect($attempt->fresh()->state)->toBe('processing');

    $this->travel(2)->seconds();
    sendAttempt($attempt);
    expect($attempt->fresh()->state)->toBe('suppressed');
})->with(['telegram', 'browser_push', 'email']);
