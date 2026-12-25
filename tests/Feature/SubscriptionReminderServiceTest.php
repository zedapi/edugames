<?php

use App\Jobs\SendSubscriptionReminderEmailJob;
use App\Mail\Billing\SubscriptionReminderMail;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\SubscriptionReminderService;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function expiringSubscription(int $daysFromNow): Subscription
{
    $user = User::factory()->create();

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addDays($daysFromNow)->setTime(15, 0),
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addDays($daysFromNow)->setTime(15, 0),
    ]);
}

it('sends exactly one reminder per subscription, offset and billing period across repeated runs', function (): void {
    Queue::fake();

    $subscription = expiringSubscription(3);
    $service = app(SubscriptionReminderService::class);

    expect($service->sendDueReminders())->toBe(1)
        ->and($service->sendDueReminders())->toBe(0)
        ->and(NotificationRecipient::query()->where('user_id', $subscription->user_id)->count())->toBe(1)
        ->and(NotificationDeliveryAttempt::query()->where('channel', NotificationDeliveryAttempt::CHANNEL_EMAIL)->count())->toBe(1);

    Queue::assertPushed(SendSubscriptionReminderEmailJob::class, 1);
});

it('makes up a missed morning run later the same day and repeats nothing after it', function (): void {
    Queue::fake();
    $this->travelTo(now()->addDay()->setTime(11, 0));
    $user = expiringSubscription(3)->user;

    $this->artisan('billing:send-subscription-reminders')->assertSuccessful();
    expect(NotificationRecipient::query()->where('user_id', $user->getKey())->count())->toBe(1);

    foreach ([12, 20] as $hour) {
        $this->travelTo(now()->setTime($hour, 0));
        $this->artisan('billing:send-subscription-reminders')->assertSuccessful();
    }

    expect(NotificationRecipient::query()->where('user_id', $user->getKey())->count())->toBe(1);
    Queue::assertPushed(SendSubscriptionReminderEmailJob::class, 1);
});

it('reports a failing subscription and still reminds the ones around it', function (): void {
    Queue::fake();
    Exceptions::fake();
    [$first, $second, $third] = [expiringSubscription(3), expiringSubscription(3), expiringSubscription(3)];

    Notification::creating(function (Notification $notification) use ($second): void {
        if ((int) data_get($notification->params, 'subscription_id') === (int) $second->getKey()) {
            throw new RuntimeException('second subscription failed');
        }
    });

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(2)
        ->and(NotificationRecipient::query()->orderBy('user_id')->pluck('user_id')->map(intval(...))->all())
        ->toBe([(int) $first->user_id, (int) $third->user_id])
        ->and(DB::table('subscription_reminder_sends')->where('subscription_id', $second->getKey())->exists())->toBeFalse();

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'second subscription failed');
});

it('isolates a failure in the checks that run before the reminder is written', function (): void {
    Queue::fake();
    Exceptions::fake();
    $broken = expiringSubscription(3);
    $healthy = expiringSubscription(3);

    DB::listen(function (QueryExecuted $query) use ($broken): void {
        if (str_contains($query->sql, 'from "subscriptions"') && in_array((int) $broken->user_id, $query->bindings, true)) {
            throw new RuntimeException('coverage lookup failed');
        }
    });

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1)
        ->and((int) NotificationRecipient::query()->sole()->user_id)->toBe((int) $healthy->user_id);

    Exceptions::assertReportedCount(1);
});

it('still runs the later offsets when an earlier one cannot be read', function (): void {
    Queue::fake();
    Exceptions::fake();
    expiringSubscription(3);
    $tomorrow = expiringSubscription(1);
    $firstOffsetDay = now()->addDays(3)->toDateString();

    DB::listen(function (QueryExecuted $query) use ($firstOffsetDay): void {
        if (str_contains($query->sql, '"current_period_ends_at" between') && str_contains((string) json_encode($query->bindings), $firstOffsetDay)) {
            throw new RuntimeException('offset could not be read');
        }
    });

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1)
        ->and((int) NotificationRecipient::query()->sole()->user_id)->toBe((int) $tomorrow->user_id);

    Exceptions::assertReportedCount(1);
});

it('still sends the reminders when the held renewals cannot be read', function (): void {
    Queue::fake();
    Exceptions::fake();
    expiringSubscription(3);

    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'from "payment_intents"')) {
            throw new RuntimeException('held renewals could not be read');
        }
    });

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1);

    Exceptions::assertReportedCount(1);
});

it('gives the reminder three attempts and counts one notice when the first is rolled back', function (): void {
    Queue::fake();
    $subscription = expiringSubscription(3);

    $database = new class(DB::getFacadeRoot())
    {
        /** @var array<int, int> */
        public array $attempts = [];

        public function __construct(private readonly object $manager) {}

        public function transaction(Closure $callback, int $attempts = 1): mixed
        {
            $this->attempts[] = $attempts;

            try {
                $this->manager->transaction(function () use ($callback): never {
                    $callback();

                    throw new LogicException('rolled back');
                });
            } catch (LogicException) {
            }

            return $this->manager->transaction($callback);
        }

        public function __call(string $method, array $arguments): mixed
        {
            return $this->manager->{$method}(...$arguments);
        }
    };
    DB::swap($database);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1)
        ->and($database->attempts)->toBe([3])
        ->and(NotificationRecipient::query()->where('user_id', $subscription->user_id)->count())->toBe(1);

    Queue::assertPushed(SendSubscriptionReminderEmailJob::class, 1);
});

it('skips a reminder whose send claim was already taken by a parallel run', function (): void {
    $subscription = expiringSubscription(3);

    // Another run claimed this (subscription, days, period) but its notification
    // write is not visible yet — the unique claim must still suppress a duplicate.
    DB::table('subscription_reminder_sends')->insert([
        'subscription_id' => $subscription->getKey(),
        'days' => 3,
        'period_key' => $subscription->current_period_ends_at->format('Y-m-d'),
        'created_at' => now(),
    ]);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(0)
        ->and(NotificationRecipient::query()->where('user_id', $subscription->user_id)->count())->toBe(0);
});

it('suppresses a stale reminder email when the subscription period changed before delivery', function (): void {
    Mail::fake();

    $subscription = expiringSubscription(3);
    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'Subscription expiring',
        'message_key' => 'notifications.billing.subscription_expiring_message',
        'params' => [
            'plan' => 'Plus',
            'days' => 3,
            'date' => $subscription->current_period_ends_at->format('d.m.Y'),
        ],
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $subscription->user_id,
        'created_at' => now(),
    ]);
    $attempt = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_EMAIL,
        'state' => NotificationDeliveryAttempt::STATE_PENDING,
        'context' => [
            'kind' => 'subscription_reminder',
            'subscription_id' => $subscription->getKey(),
            'days' => 3,
            'period_key' => $subscription->current_period_ends_at->format('Y-m-d'),
        ],
    ]);

    $subscription->forceFill([
        'current_period_ends_at' => now()->addDays(10),
        'ends_at' => now()->addDays(10),
    ])->save();

    (new SendSubscriptionReminderEmailJob((int) $attempt->getKey()))->handle();

    Mail::assertNotSent(SubscriptionReminderMail::class);
    expect($attempt->fresh()->state)->toBe(NotificationDeliveryAttempt::STATE_SUPPRESSED)
        ->and($attempt->fresh()->failure_code)->toBe('stale_subscription');
});

it('marks the reminder attempt failed when the transport rejects the mail', function (): void {
    $subscription = expiringSubscription(3);
    $notification = Notification::query()->create([
        'type' => 'warning',
        'title' => 'Subscription expiring',
        'message_key' => 'notifications.billing.subscription_expiring_message',
        'params' => [
            'plan' => 'Plus',
            'days' => 3,
            'date' => $subscription->current_period_ends_at->format('d.m.Y'),
        ],
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $subscription->user_id,
        'created_at' => now(),
    ]);
    $attempt = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_EMAIL,
        'state' => NotificationDeliveryAttempt::STATE_PENDING,
        'context' => [
            'kind' => 'subscription_reminder',
            'subscription_id' => $subscription->getKey(),
            'days' => 3,
            'period_key' => $subscription->current_period_ends_at->format('Y-m-d'),
        ],
    ]);

    Mail::shouldReceive('to')
        ->once()
        ->andThrow(new RuntimeException('smtp unavailable'));

    expect(fn () => (new SendSubscriptionReminderEmailJob((int) $attempt->getKey()))->handle())
        ->toThrow(RuntimeException::class);

    expect($attempt->fresh()->state)->toBe(NotificationDeliveryAttempt::STATE_FAILED)
        ->and($attempt->fresh()->failure_code)->toBe('mail_send_failed');
});

function lapsedSubscription(int $daysAgo, string $status = 'active'): Subscription
{
    $user = User::factory()->create();

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => $status,
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonths(2),
        'current_period_ends_at' => now()->addDays($daysAgo)->setTime(15, 0),
        'starts_at' => now()->subMonths(2),
        'ends_at' => now()->addDays($daysAgo)->setTime(15, 0),
    ]);
}

/**
 * No local-rail writer moves a lapsed Click or Paynet period out of `active`, so the lapse is
 * the date and the absent access, never the status: both statuses a lapsed row can carry are
 * walked on every offset.
 */
it('reaches a lapsed account in-app only, with no e-mail attempt, on every win-back offset', function (int $days, string $status): void {
    Mail::fake();
    Queue::fake();

    $subscription = lapsedSubscription($days, $status);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1)
        ->and(NotificationRecipient::query()->where('user_id', $subscription->user_id)->count())->toBe(1)
        ->and(NotificationDeliveryAttempt::query()->where('channel', NotificationDeliveryAttempt::CHANNEL_EMAIL)->count())->toBe(0);

    Queue::assertNotPushed(SendSubscriptionReminderEmailJob::class);
    Mail::assertNothingOutgoing();
})->with(SubscriptionReminderService::WIN_BACK_AFTER)->with(['active', 'expired']);

function locallyRenewingSubscription(int $daysFromNow): Subscription
{
    $subscription = expiringSubscription($daysFromNow);
    $card = PaymentMethod::query()->create([
        'user_id' => $subscription->user_id,
        'provider' => 'click_card',
        'card_token' => 'TOK-REMINDER',
        'card_number_masked' => '**** **** **** 4321',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);

    $subscription->forceFill([
        'auto_renew' => true,
        'payment_method_id' => $card->getKey(),
        'renewal_amount_minor' => (int) $subscription->plan->price_minor,
    ])->save();

    return $subscription;
}

/**
 * Offer §4: with automatic renewal on, the saved card is charged one day before the period
 * ends, so "your plan ends on" states the opposite of what happens. With the recurring rail
 * switched off nothing charges the card and the plan does end, so the reminder stays.
 */
it('tells a locally auto-renewing buyer their plan ends only while nothing will charge the card', function (int $days, bool $recurring): void {
    Queue::fake();

    config([
        'edugames.payments.click.recurring_enabled' => $recurring,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
    ]);

    $subscription = locallyRenewingSubscription($days);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe($recurring ? 0 : 1)
        ->and(NotificationRecipient::query()->where('user_id', $subscription->user_id)->count())->toBe($recurring ? 0 : 1);
})->with(SubscriptionReminderService::REMIND_BEFORE)->with(['recurring on' => true, 'recurring off' => false]);

it('sends no win-back while a saved-card renewal is still being retried', function (): void {
    config(['edugames.payments.click.recurring_enabled' => true]);

    locallyRenewingSubscription(-1);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('suppresses a win-back e-mail attempt left over from before the channel was narrowed', function (int $days): void {
    Mail::fake();

    $subscription = lapsedSubscription($days);
    $periodKey = $subscription->current_period_ends_at->format('Y-m-d');
    $notification = Notification::query()->create([
        'type' => 'info',
        'title' => 'Come back',
        'message_key' => 'notifications.billing.subscription_lapsed_message',
        'params' => ['days' => $days, 'period_key' => $periodKey],
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $subscription->user_id,
        'created_at' => now(),
    ]);
    $attempt = NotificationDeliveryAttempt::query()->create([
        'notification_recipient_id' => $recipient->getKey(),
        'channel' => NotificationDeliveryAttempt::CHANNEL_EMAIL,
        'state' => NotificationDeliveryAttempt::STATE_PENDING,
        'context' => [
            'kind' => 'subscription_reminder',
            'subscription_id' => $subscription->getKey(),
            'days' => $days,
            'period_key' => $periodKey,
        ],
    ]);

    (new SendSubscriptionReminderEmailJob((int) $attempt->getKey()))->handle();

    Mail::assertNothingOutgoing();
    expect($attempt->fresh()->state)->toBe(NotificationDeliveryAttempt::STATE_SUPPRESSED)
        ->and($attempt->fresh()->failure_code)->toBe('win_back_in_app_only');
})->with(SubscriptionReminderService::WIN_BACK_AFTER);

/**
 * Every offset the sweep runs, and the mail shape each one produces. A fix to one arm of an
 * enumerated seam closes only with a case that walks the enumeration (retro-13).
 */
it('gives every offset its own mail shape', function (int $days, string $key): void {
    $subscription = $days >= 0 ? expiringSubscription($days) : lapsedSubscription($days);
    $locale = $subscription->user->preferredLocale();
    $expected = __('billing.reminders.'.$key, ['plan' => $subscription->plan->name], $locale);

    expect((new SubscriptionReminderMail($subscription, $days))->envelope()->subject)
        ->toBe($expected)
        ->and($expected)->not->toContain('billing.reminders.');
})->with([
    [3, 'expiring_subject'],
    [1, 'expiring_subject'],
    [0, 'today_subject'],
    [-1, 'lapsed_subject'],
    [-7, 'lapsed_subject'],
    [-30, 'lapsed_subject'],
]);
