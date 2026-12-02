<?php

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

function refundedProviderRow(object $test): Subscription
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->where('plan_id', $intent->plan_id)->firstOrFail(),
        'sub-refunded-1',
    );

    $subscription->forceFill([
        'status' => SubscriptionStatus::Refunded->value,
        'auto_renew' => false,
        'cancelled_at' => now(),
    ])->save();

    return $subscription->fresh();
}

/**
 * ARCH-08 (`2026-09-25-security-02.md` SEC-01): a refund keeps the provider key and cancels at
 * the provider, and the `cancelled` event that follows carries a future `ends_at`, which maps to
 * an access-granting state. A refunded row is terminal: no state event the provider can send
 * writes onto it (retro-13: every state event, each carrying an access-granting body).
 */
it('writes no provider state onto a refunded row, whichever state event carries it', function (string $event, array $attributes): void {
    $subscription = refundedProviderRow($this);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent($event, 'sub-refunded-1', array_merge([
        'updated_at' => now()->addMinute()->utc()->toIso8601ZuluString(),
    ], $attributes)))->assertOk();

    $after = $subscription->fresh();

    expect($after->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and((bool) $after->auto_renew)->toBeFalse()
        ->and($after->user->fresh()->activeSubscription?->getKey())->not->toBe($subscription->getKey());
})->with([
    'updated active' => ['subscription_updated', ['status' => 'active', 'renews_at' => now()->addMonth()->toIso8601ZuluString()]],
    'cancelled with a future end' => ['subscription_cancelled', ['status' => 'cancelled', 'ends_at' => now()->addWeeks(2)->toIso8601ZuluString()]],
    'resumed' => ['subscription_resumed', ['status' => 'active']],
    'unpaused' => ['subscription_unpaused', ['status' => 'active']],
    'plan changed' => ['subscription_plan_changed', ['status' => 'active']],
    'paused free' => ['subscription_paused', ['status' => 'paused', 'pause' => ['mode' => 'free']]],
    'expired' => ['subscription_expired', ['status' => 'expired', 'ends_at' => now()->subMinute()->toIso8601ZuluString()]],
]);

it('offers no provider portal action on a refunded row', function (): void {
    $subscription = refundedProviderRow($this);

    $this->actingAs($subscription->user)
        ->post('/uz/payments/subscriptions/'.$subscription->getKey().'/cancel')
        ->assertNotFound();

    $this->actingAs($subscription->user)
        ->get('/uz/payments/subscriptions/'.$subscription->getKey().'/portal')
        ->assertNotFound();
});

/**
 * ARCH-10 (`2026-09-25-qa-02.md` QA-03): the ordering check has two callers and only the state
 * handler was covered. A failed-payment invoice older than the state already applied must not
 * move a recovered subscription back to `past_due` (retro-13: both callers, one dataset).
 */
it('refuses a provider state older than the one applied, on both callers of the ordering check', function (string $event): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->where('plan_id', $intent->plan_id)->firstOrFail(),
        'sub-ordered-1',
    );
    $appliedAt = now()->subMinute()->startOfSecond();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent('subscription_updated', 'sub-ordered-1', [
        'status' => 'active',
        'renews_at' => now()->addMonth()->startOfSecond()->toIso8601ZuluString(),
        'updated_at' => $appliedAt->toIso8601ZuluString(),
    ]))->assertOk()->assertJsonPath('result', 'subscription_synced');

    $stale = $appliedAt->copy()->subDays(2)->toIso8601ZuluString();
    $payload = $event === 'subscription_payment_failed'
        ? LemonSqueezyTestSupport::invoiceEvent($event, 'sub-ordered-1', ['created_at' => $stale, 'updated_at' => $stale, 'status' => 'failed'])
        : LemonSqueezyTestSupport::subscriptionEvent($event, 'sub-ordered-1', ['status' => 'past_due', 'updated_at' => $stale]);

    LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'stale_provider_state');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Active->value);
})->with(['subscription_payment_failed', 'subscription_updated']);

/**
 * ARCH-02 (`reports/full-audit/2026-09-28-audit.md`): the order is refunded before the provider's
 * `subscription_created` reaches this platform, so the row is terminal while its provider key is
 * still empty. The late delivery must not link it or write an access-granting status onto it.
 */
it('refuses a late subscription_created onto a row the refund already ended', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = Subscription::query()->where('user_id', $user->getKey())->where('plan_id', $intent->plan_id)->firstOrFail();
    $subscription->forceFill([
        'status' => SubscriptionStatus::Refunded->value,
        'auto_renew' => false,
        'cancelled_at' => now(),
    ])->save();

    expect(trim((string) $subscription->fresh()->provider_subscription_id))->toBe('');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-late-created-1', [
        'updated_at' => now()->utc()->toIso8601ZuluString(),
    ]))->assertOk()->assertJsonPath('result', 'subscription_refunded');

    $after = $subscription->fresh();

    expect($after->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and((bool) $after->auto_renew)->toBeFalse()
        ->and($after->provider_subscription_id)->toBeNull();
});

it('remembers the provider clock subscription_created carries, so an older state event is refused', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $createdAt = now()->subMinute()->startOfSecond();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-clock-1', [
        'updated_at' => $createdAt->toIso8601ZuluString(),
    ]))->assertOk()->assertJsonPath('result', 'subscription_linked');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent('subscription_updated', 'sub-clock-1', [
        'status' => 'past_due',
        'updated_at' => $createdAt->copy()->subDay()->toIso8601ZuluString(),
    ]))->assertOk()->assertJsonPath('result', 'stale_provider_state');

    expect(Subscription::query()->where('provider_subscription_id', 'sub-clock-1')->firstOrFail()->statusValue())
        ->toBe(SubscriptionStatus::Active->value);
});
