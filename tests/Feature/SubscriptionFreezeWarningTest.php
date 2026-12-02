<?php

use App\Models\ContentSet;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\SubscriptionReminderService;
use App\Services\Games\GameContentService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Queue::fake();
});

function warningSubscription(int $daysFromNow, string $status = 'active'): Subscription
{
    $user = User::factory()->create();
    $end = now()->addDays($daysFromNow)->setTime(15, 0);

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => $status,
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => $end,
        'starts_at' => now()->subMonth(),
        'ends_at' => $end,
    ]);
}

/**
 * The free allowance is one set per surface, so two sets on one surface leave
 * exactly one over it. The fixture puts both on tug-of-war deliberately: spread
 * across two surfaces they would each fit and nothing would freeze, which is the
 * case that would hide a per-surface counting error.
 */
function warningSets(User $owner, int $count, string $gameKey = GameContentService::GAME_TUG_OF_WAR): void
{
    for ($i = 0; $i < $count; $i++) {
        ContentSet::query()->create([
            'public_id' => (string) Str::ulid(),
            'uuid' => (string) Str::uuid(),
            'owner_id' => $owner->getKey(),
            'title' => 'To\'plam '.($i + 1),
            'type' => GameContentService::SET_TYPE,
            'visibility' => 'private',
            'status' => 'published',
            'language' => 'uz',
            'config' => ['game_key' => $gameKey],
        ]);
    }
}

it('names how many sets freeze in the expiry warning', function (): void {
    $subscription = warningSubscription(3);
    warningSets($subscription->user, 4);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1);

    $notification = Notification::query()->latest('id')->firstOrFail();

    expect($notification->message_key)->toBe('notifications.billing.subscription_expiring_freeze_message')
        // Four sets on one surface against a one-set allowance.
        ->and($notification->params['sets'])->toBe(3)
        ->and($notification->message)->toContain('3');
});

it('keeps the published copy unchanged when nothing would freeze', function (): void {
    $subscription = warningSubscription(3);
    warningSets($subscription->user, 1);

    app(SubscriptionReminderService::class)->sendDueReminders();

    $notification = Notification::query()->latest('id')->firstOrFail();

    expect($notification->message_key)->toBe('notifications.billing.subscription_expiring_message')
        ->and($notification->params)->not->toHaveKey('sets');
});

it('wins back a lapsed account once per offset and never twice', function (): void {
    $subscription = warningSubscription(-1, 'expired');
    warningSets($subscription->user, 2);

    $service = app(SubscriptionReminderService::class);

    expect($service->sendDueReminders())->toBe(1)
        ->and($service->sendDueReminders())->toBe(0);

    $notification = Notification::query()->latest('id')->firstOrFail();

    expect($notification->message_key)->toBe('notifications.billing.subscription_lapsed_freeze_message')
        ->and($notification->type)->toBe('info')
        ->and($notification->params['sets'])->toBe(1)
        ->and($notification->params['days'])->toBe(-1);
});

/**
 * The warning queues an e-mail whose attempt carries the freeze figure the sweep already
 * wrote into the notification — one account, one count, whichever surface names it
 * (retro-07). The win-back is in-app only (O-149): its notification carries the figure and
 * no e-mail attempt exists to disagree with it.
 */
it('queues an email for the warning only, carrying the sweep\'s own freeze count', function (): void {
    $expiring = warningSubscription(3);
    warningSets($expiring->user, 2);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1);

    $queued = NotificationDeliveryAttempt::query()
        ->where('channel', NotificationDeliveryAttempt::CHANNEL_EMAIL)
        ->get();

    expect($queued)->toHaveCount(1)
        ->and($queued->first()->context['days'])->toBe(3)
        ->and($queued->first()->context['sets'])->toBe(Notification::query()->latest('id')->firstOrFail()->params['sets']);

    $expiring->forceFill(['status' => 'cancelled'])->save();
    $lapsed = warningSubscription(-7, 'expired');
    warningSets($lapsed->user, 3);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1);

    $winBack = Notification::query()->latest('id')->firstOrFail();

    expect($winBack->params['days'])->toBe(-7)
        ->and($winBack->params['sets'])->toBeGreaterThan(0)
        ->and(NotificationDeliveryAttempt::query()->where('channel', NotificationDeliveryAttempt::CHANNEL_EMAIL)->count())->toBe(1);
});

it('sends no win-back to an account that already bought again', function (): void {
    $subscription = warningSubscription(-1, 'expired');

    Subscription::query()->create([
        'user_id' => $subscription->user_id,
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
    ]);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

/**
 * The free grant never expires, so a warning about its end date would state the
 * opposite of what happens — and a win-back would chase an account that never
 * lapsed.
 */
it('leaves the free grant out of both directions', function (): void {
    $user = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'free')->value('id'),
        'status' => 'expired',
        'source' => 'free',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->subDay()->setTime(15, 0),
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->subDay()->setTime(15, 0),
    ]);
    warningSets($user, 3);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(0);
});
