<?php

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\UserAuthService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Legal\ConsentContext;
use App\Services\Materials\MaterialUsageService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

beforeEach(function () {
    $this->seed(PlansSeeder::class);
});

function paidSubscriptionFor(User $user, string $planCode = 'premium'): Subscription
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $now = now();

    return Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths(3),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth(),
    ]);
}

it('attaches the free plan when a user without a subscription logs in', function () {
    $user = User::factory()->create();
    expect($user->activeSubscription()->exists())->toBeFalse();

    Auth::login($user);

    $subscription = $user->activeSubscription()->with('plan')->first();

    expect($subscription)->not->toBeNull()
        ->and($subscription->plan->code)->toBe('free')
        ->and($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->source)->toBe('free');
});

it('lets a user without a subscription use the free tier limits', function () {
    $user = User::factory()->create();

    $snapshot = app(MaterialUsageService::class)->snapshot($user, 'worksheet');

    expect($snapshot['allowed'])->toBeTrue()
        ->and($snapshot['limit'])->toBe(10)
        ->and($snapshot['subscription']['plan']['code'])->toBe('free');
});

it('does not override an active paid subscription', function () {
    $user = User::factory()->create();
    $paid = paidSubscriptionFor($user);

    $result = app(FreeSubscriptionService::class)->ensure($user);

    expect($result)->toBeNull()
        ->and($user->subscriptions()->count())->toBe(1)
        ->and($user->activeSubscription()->first()->is($paid))->toBeTrue();
});

it('resumes the one free grant when its window has elapsed', function () {
    $user = User::factory()->create();
    $freePlan = Plan::query()->where('code', 'free')->firstOrFail();
    $past = now()->copy()->subMonths(2);

    $lapsed = Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $freePlan->id,
        'status' => 'active',
        'source' => 'free',
        'starts_at' => $past,
        'ends_at' => $past->copy()->addMonth(),
        'current_period_starts_at' => $past,
        'current_period_ends_at' => $past->copy()->addMonth(),
    ]);

    expect($user->activeSubscription()->exists())->toBeFalse();

    $result = app(FreeSubscriptionService::class)->ensure($user);

    // One grant per account: the same row comes back and both anchors stay where
    // the grant put them, so no usage bucket is re-opened with it.
    expect($result)->not->toBeNull()
        ->and($result->id)->toBe($lapsed->id)
        ->and($user->subscriptions()->count())->toBe(1)
        ->and($lapsed->refresh()->current_period_starts_at->format('Y-m-d H:i:s'))->toBe($past->format('Y-m-d H:i:s'))
        ->and($lapsed->starts_at->format('Y-m-d H:i:s'))->toBe($past->format('Y-m-d H:i:s'))
        ->and($lapsed->current_period_ends_at->greaterThan(now()))->toBeTrue()
        ->and($user->activeSubscription()->exists())->toBeTrue();
});

it('drops the user back to free when a paid plan expires', function () {
    $user = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $freePlan = Plan::query()->where('code', 'free')->firstOrFail();
    $past = now()->copy()->subMonths(2);

    $expired = Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plus->id,
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $past,
        'ends_at' => $past->copy()->addMonth(),
        'current_period_starts_at' => $past,
        'current_period_ends_at' => $past->copy()->addMonth(),
    ]);

    $result = app(FreeSubscriptionService::class)->ensure($user);

    // The purchase history is preserved on its own row; the free period is a
    // new grant rather than a rewrite of what was paid for.
    expect($result)->not->toBeNull()
        ->and($result->plan_id)->toBe($freePlan->id)
        ->and($expired->refresh()->plan_id)->toBe($plus->id)
        ->and($user->subscriptions()->count())->toBe(2)
        ->and($user->activeSubscription()->first()?->plan_id)->toBe($freePlan->id);
});

it('resumes the spent grant instead of opening a second free period', function () {
    $user = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $freePlan = Plan::query()->where('code', 'free')->firstOrFail();
    $past = now()->copy()->subMonths(4);

    // Paid period, then the free tail it earned — both now expired.
    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plus->id,
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $past,
        'ends_at' => $past->copy()->addMonth(),
        'current_period_starts_at' => $past,
        'current_period_ends_at' => $past->copy()->addMonth(),
    ]);

    $spent = Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $freePlan->id,
        'status' => 'active',
        'source' => 'free',
        'starts_at' => $past->copy()->addMonth(),
        'ends_at' => $past->copy()->addMonths(2),
        'current_period_starts_at' => $past->copy()->addMonth(),
        'current_period_ends_at' => $past->copy()->addMonths(2),
    ]);

    $result = app(FreeSubscriptionService::class)->ensure($user);

    expect($result)->not->toBeNull()
        ->and($result->id)->toBe($spent->id)
        ->and($user->subscriptions()->count())->toBe(2)
        ->and($spent->refresh()->current_period_starts_at->format('Y-m-d H:i:s'))
        ->toBe($past->copy()->addMonth()->format('Y-m-d H:i:s'))
        ->and($user->activeSubscription()->first()?->id)->toBe($spent->id);
});

it('backfills only users without an active subscription via the console command', function () {
    $withoutSubscription = User::factory()->create();
    $withPaid = User::factory()->create();
    paidSubscriptionFor($withPaid);

    $this->artisan('subscriptions:ensure-free', ['--apply' => true])->assertSuccessful();

    expect($withoutSubscription->activeSubscription()->with('plan')->first()?->plan?->code)->toBe('free')
        ->and($withPaid->activeSubscription()->with('plan')->first()?->plan?->code)->toBe('premium');
});

it('attaches the free plan at registration, before the first login', function () {
    $user = app(UserAuthService::class)->createPasswordUser([
        'name' => 'New User',
        'username' => 'newuser',
        'email' => 'newuser@example.com',
        'password' => 'Str0ngPass!',
    ], new ConsentContext('registration', 'uz'));

    $subscription = $user->activeSubscription()->with('plan')->first();

    expect($subscription)->not->toBeNull()
        ->and($subscription->plan->code)->toBe('free')
        ->and($subscription->source)->toBe('free');
});

it('keeps a spent free material allowance spent when the elapsed grant resumes', function () {
    $user = User::factory()->create();
    $freePlan = Plan::query()->where('code', 'free')->firstOrFail();
    $start = now()->copy()->subMonths(2)->startOfDay();

    $subscription = Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $freePlan->id,
        'status' => 'active',
        'source' => 'free',
        'starts_at' => $start,
        'ends_at' => $start->copy()->addMonth(),
        'current_period_starts_at' => $start,
        'current_period_ends_at' => now()->copy()->addMonth(),
    ]);

    $usage = app(MaterialUsageService::class);
    $usage->consume($user, 'crossword');
    $usage->consume($user, 'crossword');
    $usage->consume($user, 'crossword');
    $user->unsetRelation('activeSubscription');

    expect($usage->snapshot($user, 'crossword')['remaining'])->toBe(0);
    $user->unsetRelation('activeSubscription');

    // Lapse the period. The grant resumes, but its anchors do not move, so the
    // account comes back to the allowance it already spent.
    $subscription->forceFill([
        'current_period_ends_at' => now()->copy()->subDay(),
        'ends_at' => now()->copy()->subDay(),
    ])->save();
    $user->unsetRelation('activeSubscription');

    app(FreeSubscriptionService::class)->ensure($user);
    $user->unsetRelation('activeSubscription');

    $after = $usage->snapshot($user, 'crossword');

    expect($after['allowed'])->toBeFalse()
        ->and($after['used'])->toBe(3)
        ->and($after['remaining'])->toBe(0)
        ->and($after['subscription'])->not->toBeNull()
        ->and($user->subscriptions()->count())->toBe(1)
        ->and($subscription->refresh()->current_period_starts_at->format('Y-m-d H:i:s'))
        ->toBe($start->format('Y-m-d H:i:s'))
        ->and(fn () => $usage->consume($user, 'crossword'))->toThrow(RuntimeException::class);
});

it('caps the free tier game set allowance at one lifetime set', function () {
    $user = User::factory()->create();
    $usage = app(MaterialUsageService::class);

    $first = $usage->consume($user, 'game_set');
    expect($first['used'])->toBe(1)
        ->and($first['allowed'])->toBeTrue();
    $user->unsetRelation('activeSubscription');

    // A second set is blocked; deleting the first never refunds (the controller
    // does not roll back on delete), so the cap is permanent.
    expect(fn () => $usage->consume($user, 'game_set'))
        ->toThrow(RuntimeException::class);

    // The cap also survives a free-period roll-forward (no monthly reset).
    $subscription = $user->activeSubscription()->first();
    $subscription->forceFill([
        'current_period_ends_at' => now()->copy()->subDay(),
        'ends_at' => now()->copy()->subDay(),
    ])->save();
    $user->unsetRelation('activeSubscription');
    app(FreeSubscriptionService::class)->ensure($user);
    $user->unsetRelation('activeSubscription');

    expect(fn () => $usage->consume($user, 'game_set'))
        ->toThrow(RuntimeException::class);
});

it('fails closed to the free game set cap when the plan feature row is missing', function () {
    $user = User::factory()->create();
    $usage = app(MaterialUsageService::class);

    // Simulate the free plan's game_set feature row being removed (e.g. via the
    // admin plan editor): enforcement must fall back to the config limit rather
    // than silently lapse to unlimited.
    app(FreeSubscriptionService::class)->ensure($user);
    Plan::query()->where('code', 'free')->firstOrFail()
        ->features()->where('feature_key', 'game_set')->delete();
    $user->unsetRelation('activeSubscription');

    $snapshot = $usage->snapshot($user, 'game_set');

    expect($snapshot['limit'])->toBe(1)
        ->and($snapshot['unlimited'])->toBeFalse()
        ->and($snapshot['subscription'])->not->toBeNull();
    $user->unsetRelation('activeSubscription');

    expect($usage->consume($user, 'game_set')['used'])->toBe(1);
    $user->unsetRelation('activeSubscription');

    expect(fn () => $usage->consume($user, 'game_set'))
        ->toThrow(RuntimeException::class);
});

it('reports a paid plan as unlimited for a feature it does not declare', function () {
    $user = User::factory()->create();
    paidSubscriptionFor($user, 'premium');
    Plan::query()->where('code', 'premium')->firstOrFail()
        ->features()->where('feature_key', 'game_set')->delete();
    $user->unsetRelation('activeSubscription');

    // A missing row on a paid plan yields a null subscription summary, which
    // GameSetQuota::enforced() reads as "unlimited" rather than "blocked".
    $snapshot = app(MaterialUsageService::class)->snapshot($user, 'game_set');

    expect($snapshot['subscription'])->toBeNull();
});
