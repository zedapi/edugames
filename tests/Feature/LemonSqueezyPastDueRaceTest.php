<?php

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\RefundRules;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\RowLockQueryLog;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

it('refuses a failed renewal against a subscription another writer ended between the read and the write', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $freePlan = Plan::query()->where('code', 'free')->firstOrFail();

    $ended = false;

    Event::listen(function (TransactionBeginning $event) use ($subscription, $freePlan, &$ended): void {
        if ($ended) {
            return;
        }

        $ended = true;
        RefundRules::returnSubscriptionToFree($subscription->fresh(), $freePlan, 'Refunded by support.');
    });

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_failed',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal'],
        'inv-failed-race-1',
    ))->assertOk()->assertJsonPath('result', 'subscription_terminal');

    $after = $subscription->fresh();

    expect($ended)->toBeTrue()
        ->and($after->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and($after->grantsAccess())->toBeFalse()
        ->and($after->plan_id)->toBe($freePlan->getKey())
        ->and($user->fresh()->activeSubscription()->exists())->toBeFalse();
});

it('still records the dunning window when no concurrent writer ended the subscription', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_failed',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal'],
        'inv-failed-no-race-1',
    ))->assertOk()->assertJsonPath('result', 'past_due_recorded');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::PastDue->value)
        ->and($subscription->fresh()->grantsAccess())->toBeTrue();
});

// SQLite compiles `lockForUpdate()` away and holds no row locks, so the statement order under
// the lock-marking grammar is the only channel able to show this pair's lock order (retro-11).
it('takes the users row lock before the subscriptions row lock on a failed renewal', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    $statements = RowLockQueryLog::capture(function () use ($subscription): void {
        LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
            'subscription_payment_failed',
            (string) $subscription->provider_subscription_id,
            ['billing_reason' => 'renewal'],
            'inv-failed-lock-order-1',
        ))->assertOk()->assertJsonPath('result', 'past_due_recorded');
    });

    $lockedTables = collect(RowLockQueryLog::locked($statements))
        ->map(fn (string $sql): string => preg_match('/from "([a-z_]+)"/', $sql, $match) === 1 ? $match[1] : $sql)
        ->unique()
        ->values()
        ->all();

    expect($lockedTables)->toBe(['users', 'subscriptions'])
        ->and($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::PastDue->value);
});
