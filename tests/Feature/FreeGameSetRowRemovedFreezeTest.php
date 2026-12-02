<?php

use App\Enums\SubscriptionStatus;
use App\Models\ContentSet;
use App\Models\Notification;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\SubscriptionReminderService;
use App\Services\Games\ContentFreeze;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Cache::flush();
    Queue::fake();
    config()->set('plans.game_set_enforced', true);
});

function freeGameSetRow(): PlanFeature
{
    return PlanFeature::query()
        ->where('plan_id', Plan::query()->where('code', FreeSubscriptionService::PLAN_CODE)->value('id'))
        ->where('feature_key', GameSetQuota::FEATURE)
        ->firstOrFail();
}

/**
 * All on one surface on purpose: the free allowance is granted per surface, so
 * sets spread over two of them each fit and nothing would freeze.
 */
function freezeSets(User $owner, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        ContentSet::query()->create([
            'public_id' => (string) Str::ulid(),
            'uuid' => (string) Str::uuid(),
            'owner_id' => $owner->getKey(),
            'title' => 'Set '.($i + 1),
            'type' => GameContentService::SET_TYPE,
            'visibility' => 'private',
            'status' => 'published',
            'language' => 'uz',
            'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
        ]);
    }
}

function expiringPaidSubscription(User $user): Subscription
{
    $end = now()->addDays(3)->setTime(15, 0);

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => $end,
        'starts_at' => now()->subMonth(),
        'ends_at' => $end,
    ]);
}

it('warns against the config free allowance when the free game-set row is gone', function (): void {
    freeGameSetRow()->delete();

    $subscription = expiringPaidSubscription(User::factory()->create(['locale' => 'uz']));
    freezeSets($subscription->user, 4);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1);

    $notification = Notification::query()->latest('id')->firstOrFail();

    expect($notification->message_key)->toBe('notifications.billing.subscription_expiring_freeze_message')
        ->and($notification->params['sets'])->toBe(4 - (int) config('plans.free_fallback_limits.game_set.limit'))
        ->and($notification->params['sets'])->toBe(3);
});

it('warns about exactly as many sets as the meter then freezes', function (): void {
    freeGameSetRow()->delete();

    $user = User::factory()->create(['locale' => 'uz']);
    freezeSets($user, 4);
    app(FreeSubscriptionService::class)->ensure($user);

    $warned = app(ContentFreeze::class)->wouldFreezeCount([(int) $user->getKey()]);

    $freeze = app(ContentFreeze::class);
    $frozen = ContentSet::query()
        ->where('owner_id', $user->getKey())
        ->get()
        ->filter(fn (ContentSet $set): bool => ! $freeze->canEdit($user, $set))
        ->count();

    expect($warned)->toBe(3)
        ->and($frozen)->toBe($warned);
});

it('warns about nothing when the free game-set row is unlimited', function (): void {
    freeGameSetRow()->forceFill(['unlimited' => true, 'limit_value' => null])->save();

    $user = User::factory()->create(['locale' => 'uz']);
    freezeSets($user, 4);
    app(FreeSubscriptionService::class)->ensure($user);

    expect(app(ContentFreeze::class)->wouldFreezeCount([(int) $user->getKey()]))->toBe(0);
});

it('reads the free allowance once per instance', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    freezeSets($user, 4);
    app(FreeSubscriptionService::class)->ensure($user);

    $freeze = app(ContentFreeze::class);
    $first = $freeze->wouldFreezeCount([(int) $user->getKey()]);

    freeGameSetRow()->forceFill(['unlimited' => true, 'limit_value' => null])->save();

    expect($first)->toBe(3)
        ->and($freeze->wouldFreezeCount([(int) $user->getKey()]))->toBe(3);
});
