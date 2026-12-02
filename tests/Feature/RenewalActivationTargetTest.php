<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

/**
 * A provider-managed renewal settled ~60 minutes after current_period_ends_at once fell
 * out of the period-filtered candidate query, so the fallback created a duplicate
 * subscription with no provider linkage. The named renewal target must keep the charge
 * regardless of the settlement delay, and an unrenewable target must fail closed:
 * payment recorded, no subscription created.
 *
 * The row is provider-managed, so the provider's own event owns its period (CR-01):
 * activation may link and reactivate it, but the period columns are not advanced here.
 */
function seedLapsedRenewalTarget(Carbon $now, string $status): array
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => $status,
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonths(3),
        'ends_at' => $now->copy()->subMinutes(50),
        'current_period_starts_at' => $now->copy()->subMonths(3),
        'current_period_ends_at' => $now->copy()->subMinutes(50),
        'provider_subscription_id' => 'ls-sub-777',
    ]);

    $intent = app(CheckoutService::class)->createProviderOriginIntent(
        $user,
        $plan,
        'lemon_squeezy',
        (int) $plan->price_minor,
        ['subscription_id' => 'ls-sub-777'],
        'INV-lapsed-renewal',
        null,
        renewal: true,
        renewedSubscription: $subscription,
        currency: 'UZS',
    );

    return [$user, $plan, $subscription, $intent];
}

it('renews the named subscription when the provider charge settles after the period lapsed', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    [$user, $plan, $subscription, $intent] = seedLapsedRenewalTarget($now, SubscriptionStatus::Active->value);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-lapsed-renewal', []);

    expect(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1);

    $subscription->refresh();
    expect($subscription->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($subscription->current_period_ends_at->equalTo($now->copy()->subMinutes(50)))->toBeTrue()
        ->and($subscription->ends_at->equalTo($now->copy()->subMinutes(50)))->toBeTrue();

    $intent = $intent->fresh(['payment']);
    expect($intent->status)->toBe('paid')
        ->and((int) $intent->subscription_id)->toBe($subscription->getKey())
        ->and($intent->payment->status)->toBe(PaymentStatus::Paid)
        ->and((int) $intent->payment->subscription_id)->toBe($subscription->getKey());
});

it('records the payment without creating a subscription when the named row is missing', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    [$user, $plan, $subscription, $intent] = seedLapsedRenewalTarget($now, SubscriptionStatus::Active->value);
    $subscription->delete();

    app(CheckoutService::class)->confirmPaid($intent, 'ext-missing-target', []);

    expect(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(0);

    $intent = $intent->fresh(['payment']);
    expect($intent->status)->toBe('paid')
        ->and($intent->subscription_id)->toBeNull()
        ->and(data_get($intent->metadata, 'renewal_activation_error'))->toBe('target_missing')
        ->and($intent->payment->status)->toBe(PaymentStatus::Paid)
        ->and($intent->payment->subscription_id)->toBeNull();

    expect(app(BillingInvariantMonitor::class)->snapshot()['renewal_paid_without_subscription'])->toBe(1);
});

it('refuses to resurrect a terminal subscription with a renewal charge', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    [$user, $plan, $subscription, $intent] = seedLapsedRenewalTarget($now, SubscriptionStatus::Cancelled->value);
    $subscription->forceFill(['cancelled_at' => $now->copy()->subDay()])->save();

    app(CheckoutService::class)->confirmPaid($intent, 'ext-terminal-target', []);

    expect(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1);

    $subscription->refresh();
    expect($subscription->statusValue())->toBe(SubscriptionStatus::Cancelled->value)
        ->and($subscription->current_period_ends_at->equalTo($now->copy()->subMinutes(50)))->toBeTrue();

    $intent = $intent->fresh(['payment']);
    expect($intent->status)->toBe('paid')
        ->and($intent->subscription_id)->toBeNull()
        ->and(data_get($intent->metadata, 'renewal_activation_error'))->toBe('target_terminal')
        ->and($intent->payment->subscription_id)->toBeNull();
});

it('records the payment without granting when the renewal names a row outside the payer', function (string $scope): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $payer = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $seat = $scope === 'organization_seat';
    $owner = $seat ? $payer : User::factory()->create(['email_verified_at' => now()]);

    $target = Subscription::query()->create([
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'organization_subscription_id' => $seat
            ? OrganizationTestSupport::licence(OrganizationTestSupport::organization())->getKey()
            : null,
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonths(3),
        'ends_at' => $now->copy()->subMinutes(50),
        'current_period_starts_at' => $now->copy()->subMonths(3),
        'current_period_ends_at' => $now->copy()->subMinutes(50),
        'provider_subscription_id' => 'ls-sub-outside',
    ]);

    $intent = app(CheckoutService::class)->createProviderOriginIntent(
        $payer,
        $plan,
        'lemon_squeezy',
        (int) $plan->price_minor,
        ['subscription_id' => 'ls-sub-outside'],
        'INV-outside-renewal',
        null,
        renewal: true,
        renewedSubscription: $target,
        currency: 'UZS',
    );

    app(CheckoutService::class)->confirmPaid($intent, 'ext-outside-target', []);

    $target->refresh();

    expect(Subscription::query()->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $payer->getKey())->whereNull('organization_subscription_id')->count())->toBe(0)
        ->and($target->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($target->current_period_ends_at->equalTo($now->copy()->subMinutes(50)))->toBeTrue()
        ->and($target->ends_at->equalTo($now->copy()->subMinutes(50)))->toBeTrue();

    $intent = $intent->fresh(['payment']);
    expect($intent->status)->toBe('paid')
        ->and($intent->subscription_id)->toBeNull()
        ->and(data_get($intent->metadata, 'renewal_activation_error'))->toBe('target_missing')
        ->and($intent->payment->status)->toBe(PaymentStatus::Paid)
        ->and($intent->payment->subscription_id)->toBeNull();

    expect(app(BillingInvariantMonitor::class)->snapshot()['renewal_paid_without_subscription'])->toBe(1);
})->with(['foreign_user', 'organization_seat']);

it('renews a past_due subscription whose period lapsed instead of refusing dunning recovery', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    [$user, $plan, $subscription, $intent] = seedLapsedRenewalTarget($now, SubscriptionStatus::PastDue->value);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-past-due-recovery', []);

    expect(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1);

    $subscription->refresh();
    expect($subscription->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($subscription->current_period_ends_at->equalTo($now->copy()->subMinutes(50)))->toBeTrue();

    $intent = $intent->fresh(['payment']);
    expect((int) $intent->subscription_id)->toBe($subscription->getKey())
        ->and((int) $intent->payment->subscription_id)->toBe($subscription->getKey());
});

/**
 * CR-02: a refused renewal grants nothing, so the buyer must not be told "premium
 * activated" and the day must not count a renewal. Both suppressions hang off the one
 * `$renewalRefused` decision, so both are asserted here — either alone leaves the other
 * revertible in silence. The money still records: payment, receipt and payment_success.
 */
it('tells the buyer nothing and counts no renewal when a named renewal settles unrenewable', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    Queue::fake();

    $events = [];
    $this->partialMock(DailyAnalyticsService::class, function ($mock) use (&$events): void {
        $mock->shouldReceive('recordUserEvent')
            ->andReturnUsing(function (string $eventKey) use (&$events): void {
                $events[] = $eventKey;
            });
    });

    [$user, $plan, $subscription, $intent] = seedLapsedRenewalTarget($now, SubscriptionStatus::Active->value);
    $subscription->delete();

    app(CheckoutService::class)->confirmPaid($intent, 'ext-refused-renewal-silence', []);

    $intent = $intent->fresh(['payment']);

    expect($intent->subscription_id)->toBeNull()
        ->and(data_get($intent->metadata, 'renewal_activation_error'))->toBe('target_missing')
        ->and(Notification::query()->count())->toBe(0)
        ->and(NotificationRecipient::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and($events)->not->toContain(DailyAnalyticsService::EVENT_SUBSCRIPTION_RENEWED);

    expect($intent->payment->status)->toBe(PaymentStatus::Paid)
        ->and((int) $intent->payment->amount_minor)->toBe((int) $plan->price_minor)
        ->and($events)->toContain(DailyAnalyticsService::EVENT_PAYMENT_SUCCESS);

    Queue::assertPushed(SendPaymentReceiptEmailJob::class, 1);
});
