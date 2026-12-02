<?php

use App\Console\Commands\DispatchPendingNotificationDeliveriesCommand;
use App\Jobs\SendEmailForRecipientJob;
use App\Jobs\SendSubscriptionReminderEmailJob;
use App\Listeners\ApplyMailReturnPath;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Services\Notifications\EmailNotificationDeliveryService;
use App\Support\EmailBounceToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

function readinessMessage(string $from): Email
{
    return (new Email)->from(new Address($from))->to(new Address('reader@example.com'))->text('body');
}

beforeEach(function (): void {
    config()->set('edugames.notifications.email.broadcast_enabled', true);
    config()->set('edugames.notifications.email.broadcast_frozen', false);
    config()->set('mail.return_path.address', 'bounce@edugames.uz');
    config()->set('edugames.notifications.email.webhook_secret', 'feedback-secret');
});

it('keeps broadcasts closed while the owner freeze is active', function (): void {
    config()->set('edugames.notifications.email.broadcast_frozen', true);

    expect(EmailNotificationDeliveryService::isFrozen())->toBeTrue()
        ->and(EmailNotificationDeliveryService::isEnabled())->toBeFalse();
});

it('does not requeue pending broadcast delivery attempts while frozen', function (): void {
    config()->set('edugames.notifications.email.broadcast_frozen', true);

    $user = User::factory()->create();
    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'info',
        'title' => 'Paused broadcast',
        'message' => 'Paused broadcast body',
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);
    NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_EMAIL,
        'state' => NotificationDeliveryAttempt::STATE_PENDING,
        'context' => ['kind' => 'notification_recipient'],
    ]);

    Queue::fake();

    $this->artisan(DispatchPendingNotificationDeliveriesCommand::class)->assertSuccessful();

    Queue::assertNotPushed(SendEmailForRecipientJob::class);
});

it('continues dispatching subscription reminders when frozen broadcasts fill the batch', function (): void {
    config()->set('edugames.notifications.email.broadcast_frozen', true);

    $user = User::factory()->create();
    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'warning',
        'title' => 'Delivery dispatch',
        'message' => 'Delivery dispatch body',
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);
    NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_EMAIL,
        'state' => NotificationDeliveryAttempt::STATE_PENDING,
        'context' => ['kind' => 'notification_recipient'],
    ]);
    $reminderUser = User::factory()->create();
    $reminderRecipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $reminderUser->getKey(),
        'created_at' => now(),
    ]);
    $reminder = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $reminderRecipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_EMAIL,
        'state' => NotificationDeliveryAttempt::STATE_PENDING,
        'context' => ['kind' => 'subscription_reminder'],
    ]);

    Queue::fake();

    $this->artisan(DispatchPendingNotificationDeliveriesCommand::class, ['--limit' => 1])->assertSuccessful();

    Queue::assertPushed(SendSubscriptionReminderEmailJob::class, fn (SendSubscriptionReminderEmailJob $job): bool => (new ReflectionProperty($job, 'deliveryAttemptId'))->getValue($job) === $reminder->getKey());
});

it('refuses to broadcast while no bounce mailbox is configured', function (): void {
    config()->set('mail.return_path.address', null);

    expect(EmailNotificationDeliveryService::isReady())->toBeFalse()
        ->and(EmailNotificationDeliveryService::isEnabled())->toBeFalse();
});

it('refuses to broadcast while the feedback handler has no shared secret', function (): void {
    config()->set('edugames.notifications.email.webhook_secret', null);

    expect(EmailNotificationDeliveryService::isReady())->toBeFalse()
        ->and(EmailNotificationDeliveryService::isEnabled())->toBeFalse();
});

it('stays closed on readiness even when the owner switch is on', function (): void {
    config()->set('mail.return_path.address', '');
    config()->set('edugames.notifications.email.webhook_secret', '');

    expect(config('edugames.notifications.email.broadcast_enabled'))->toBeTrue()
        ->and(EmailNotificationDeliveryService::isEnabled())->toBeFalse();
});

it('opens only when the switch and both feedback settings are present', function (): void {
    expect(EmailNotificationDeliveryService::isEnabled())->toBeTrue();
});

it('stamps the envelope sender with the bounce mailbox', function (): void {
    $message = readinessMessage('no-reply@edugames.uz');

    app(ApplyMailReturnPath::class)->handle(new MessageSending($message));

    expect($message->getReturnPath()?->getAddress())->toBe('bounce@edugames.uz');
});

it('leaves the envelope alone when the bounce mailbox is off the From domain', function (): void {
    config()->set('mail.return_path.address', 'bounce@other-domain.test');
    $message = readinessMessage('no-reply@edugames.uz');

    app(ApplyMailReturnPath::class)->handle(new MessageSending($message));

    expect($message->getReturnPath())->toBeNull();
});

it('leaves the envelope alone when no bounce mailbox is configured', function (): void {
    config()->set('mail.return_path.address', null);
    $message = readinessMessage('no-reply@edugames.uz');

    app(ApplyMailReturnPath::class)->handle(new MessageSending($message));

    expect($message->getReturnPath())->toBeNull();
});

it('applies the envelope sender to real outgoing mail', function (): void {
    config()->set('mail.default', 'array');
    config()->set('mail.from.address', 'no-reply@edugames.uz');
    config()->set('mail.from.name', 'EduGames');

    Mail::raw('body', fn ($message) => $message->to('reader@example.com')->subject('Readiness'));

    $sent = Mail::mailer('array')->getSymfonyTransport()->messages();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getOriginalMessage()->getReturnPath()?->getAddress())->toBe('bounce@edugames.uz');
});

/**
 * The broadcast path already holds the recipient, so re-deriving the token from the
 * address costs one `users` lookup per message across a 33k run. The carried header is
 * that hand-off — and it must not survive the send: a recipient holding the token holds
 * the value the webhook treats as proof the platform mailed them.
 */
it('uses a carried bounce token and strips the header before sending', function (): void {
    $user = User::factory()->create(['email' => 'reader@example.com']);
    $token = EmailBounceToken::mint($user);

    $message = readinessMessage('no-reply@edugames.uz');
    $message->getHeaders()->addTextHeader(EmailBounceToken::CARRIER_HEADER, (string) $token);

    DB::enableQueryLog();
    app(ApplyMailReturnPath::class)->handle(new MessageSending($message));
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($message->getReturnPath()?->getAddress())->toBe('bounce+'.$token.'@edugames.uz')
        ->and($message->getHeaders()->has(EmailBounceToken::CARRIER_HEADER))->toBeFalse()
        ->and($queries)->toBe([])
        ->and(EmailBounceToken::resolve((string) $token)?->getKey())->toBe($user->getKey());
});

/** With no carried token the listener still resolves the recipient by address. */
it('falls back to an address lookup when no token is carried', function (): void {
    $user = User::factory()->create(['email' => 'reader@example.com']);

    $message = readinessMessage('no-reply@edugames.uz');
    app(ApplyMailReturnPath::class)->handle(new MessageSending($message));

    $returnPath = (string) $message->getReturnPath()?->getAddress();

    expect($returnPath)->toStartWith('bounce+')
        ->and(EmailBounceToken::resolve(Str::between($returnPath, 'bounce+', '@'))?->getKey())
        ->toBe($user->getKey());
});

/**
 * The header is stripped even when this listener declines to stamp the envelope. Reading
 * it only inside the stamping branch left the token on every message the domain check
 * rejected — shipping the recipient the value the webhook treats as proof.
 */
it('strips the carried token even when it declines to stamp the envelope', function (): void {
    config()->set('mail.return_path.address', 'bounce@other-domain.test');
    $user = User::factory()->create(['email' => 'reader@example.com']);

    $message = readinessMessage('no-reply@edugames.uz');
    $message->getHeaders()->addTextHeader(EmailBounceToken::CARRIER_HEADER, (string) EmailBounceToken::mint($user));

    app(ApplyMailReturnPath::class)->handle(new MessageSending($message));

    expect($message->getReturnPath())->toBeNull()
        ->and($message->getHeaders()->has(EmailBounceToken::CARRIER_HEADER))->toBeFalse();
});
