<?php

use App\Enums\SubscriptionStatus;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\RefundService;
use App\Services\Billing\SubscriptionReminderService;
use Carbon\CarbonInterface;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
});

/**
 * A live subscription in the shape the provider events arrive against: access-granting,
 * inside its paid period, and carrying the durable provider key.
 *
 * @return array{0: User, 1: Subscription}
 */
function lemonSqueezyLiveSubscription(?User $user = null, array $overrides = []): array
{
    $user ??= User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = Subscription::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonths(2),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonths(2),
        'auto_renew' => true,
    ], $overrides));

    return [$user, LemonSqueezyTestSupport::linkProviderSubscription($subscription)];
}

$insidePaidPeriod = now()->addMonths(2)->toIso8601ZuluString();

it('maps each provider state to a named local status', function (
    array $attributes,
    string $expectedStatus,
    bool $expectedCancelAtPeriodEnd,
    bool $expectedAccess,
): void {
    [$user, $subscription] = lemonSqueezyLiveSubscription();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        (string) $subscription->provider_subscription_id,
        $attributes,
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    $fresh = $subscription->fresh();

    expect($fresh->statusValue())->toBe($expectedStatus)
        ->and((bool) $fresh->cancel_at_period_end)->toBe($expectedCancelAtPeriodEnd)
        ->and($user->activeSubscription()->exists())->toBe($expectedAccess);
})->with([
    'active' => [['status' => 'active', 'renews_at' => $insidePaidPeriod], 'active', false, true],
    'on_trial' => [['status' => 'on_trial', 'renews_at' => $insidePaidPeriod], 'trialing', false, true],
    // The dunning window is not a lapse: the provider is still retrying the card.
    'past_due keeps access' => [['status' => 'past_due', 'renews_at' => $insidePaidPeriod], 'past_due', false, true],
    'paused void ends access' => [['status' => 'paused', 'pause' => ['mode' => 'void'], 'renews_at' => $insidePaidPeriod], 'expired', false, false],
    'paused free keeps access' => [['status' => 'paused', 'pause' => ['mode' => 'free'], 'renews_at' => $insidePaidPeriod], 'active', false, true],
    // An absent pause mode takes the least-privileged sibling.
    'paused with no mode ends access' => [['status' => 'paused', 'renews_at' => $insidePaidPeriod], 'expired', false, false],
    'unpaid' => [['status' => 'unpaid', 'renews_at' => $insidePaidPeriod], 'expired', false, false],
    'cancelled but unexpired' => [['status' => 'cancelled', 'ends_at' => $insidePaidPeriod], 'active', true, true],
    'cancelled and expired' => [['status' => 'cancelled', 'ends_at' => '2020-01-01T00:00:00.000000Z'], 'cancelled', true, false],
    'expired' => [['status' => 'expired', 'ends_at' => '2020-01-01T00:00:00.000000Z'], 'expired', false, false],
]);

/**
 * `SubscriptionStatus::normalize()` resolves an unknown string to `expired`, so honouring
 * an unnamed provider state through it would revoke a paying subscriber in silence.
 */
it('writes nothing for a provider state the map does not name', function (): void {
    [$user, $subscription] = lemonSqueezyLiveSubscription();
    $before = $subscription->fresh();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        (string) $subscription->provider_subscription_id,
        ['status' => 'quantum_hold', 'renews_at' => '2030-01-01T00:00:00.000000Z', 'ends_at' => '2030-01-01T00:00:00.000000Z'],
    ))->assertOk()->assertJsonPath('result', 'status_unmapped');

    $after = $subscription->fresh();

    expect($after->statusValue())->toBe($before->statusValue())
        ->and($after->current_period_ends_at->equalTo($before->current_period_ends_at))->toBeTrue()
        ->and($after->renews_at)->toBeNull()
        ->and($user->activeSubscription()->exists())->toBeTrue();
});

/**
 * CR-03 (retro-13): the same guard at the creation event. The key is kept — an unlinked
 * row is orphaned from the provider — but an unnamed status carries no period write.
 */
it('links the provider key but writes no period for a creation event whose status the map does not name', function (): void {
    LemonSqueezyTestSupport::fakeCheckoutApi();

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $before = Subscription::query()->where('user_id', $user->getKey())->sole();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-unmapped-1', [
        'status' => 'quantum_hold',
        'renews_at' => '2030-01-01T00:00:00.000000Z',
    ]))->assertOk()->assertJsonPath('result', 'status_unmapped');

    $after = $before->fresh();

    expect($after->provider_subscription_id)->toBe('sub-unmapped-1')
        ->and($after->renews_at)->toBeNull()
        ->and($after->statusValue())->toBe($before->statusValue())
        ->and($after->current_period_ends_at->equalTo($before->current_period_ends_at))->toBeTrue()
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * DB-04: the status, state-time and period writes of one state change are one transaction
 * on a locked row, so a failure between them leaves the row as it was rather than with a
 * status its period does not match.
 */
it('leaves status and period untouched when a state change fails between its writes', function (): void {
    [$user, $subscription] = lemonSqueezyLiveSubscription();
    $before = $subscription->fresh();
    $saves = 0;

    Subscription::saving(function () use (&$saves): void {
        if (++$saves === 2) {
            throw new DomainException('second save refused');
        }
    });

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_expired',
        (string) $subscription->provider_subscription_id,
        [
            'status' => 'expired',
            'ends_at' => now()->subMinute()->toIso8601ZuluString(),
            'updated_at' => now()->startOfSecond()->toIso8601ZuluString(),
        ],
    ))->assertStatus(500);

    $after = $subscription->fresh();

    expect($saves)->toBe(2)
        ->and($after->statusValue())->toBe($before->statusValue())
        ->and($after->provider_state_updated_at)->toBeNull()
        ->and($after->current_period_ends_at->equalTo($before->current_period_ends_at))->toBeTrue()
        ->and($after->ends_at->equalTo($before->ends_at))->toBeTrue()
        ->and($user->activeSubscription()->exists())->toBeTrue()
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('received');
});

/**
 * ARCH-38: the provider keeps a cancelled subscription live until its paid period ends,
 * while the local `cancelled` status is terminal. Only the expiry event may go terminal.
 */
it('keeps access after a cancellation and ends it only on the expiry event', function (): void {
    [$user, $subscription] = lemonSqueezyLiveSubscription();
    $paidThrough = now()->addMonths(5)->startOfSecond();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_cancelled',
        (string) $subscription->provider_subscription_id,
        ['status' => 'cancelled', 'ends_at' => $paidThrough->toIso8601ZuluString()],
    ))->assertOk();

    $cancelled = $subscription->fresh();

    expect($cancelled->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and((bool) $cancelled->cancel_at_period_end)->toBeTrue()
        ->and((bool) $cancelled->auto_renew)->toBeFalse()
        // The provider owns the period end to the second: the payload states UTC and the
        // stored value is read back in the application timezone, so a date that only lands
        // in the right month is a five-hour drift this assertion would not see.
        ->and($cancelled->current_period_ends_at->equalTo($paidThrough))->toBeTrue()
        ->and($cancelled->ends_at->equalTo($paidThrough))->toBeTrue()
        ->and($user->activeSubscription()->exists())->toBeTrue();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_expired',
        (string) $subscription->provider_subscription_id,
        ['status' => 'expired', 'ends_at' => now()->subMinute()->toIso8601ZuluString()],
    ))->assertOk();

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($user->activeSubscription()->exists())->toBeFalse();
});

/**
 * ARCH-34: the payload states its dates in UTC and every stored timestamp is read back in
 * the application timezone, so storing the UTC wall clock moves the provider's date by the
 * whole offset — five hours here, in the direction that ends access early.
 */
it('stores a provider date as the instant the payload named, not its wall clock', function (): void {
    [, $subscription] = lemonSqueezyLiveSubscription();
    $renewsAt = '2026-12-01T09:00:00.000000Z';

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        (string) $subscription->provider_subscription_id,
        ['status' => 'active', 'renews_at' => $renewsAt],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    $fresh = $subscription->fresh();

    expect(config('app.timezone'))->not->toBe('UTC')
        ->and($fresh->renews_at->equalTo(Carbon::parse($renewsAt)))->toBeTrue()
        ->and($fresh->current_period_ends_at->equalTo(Carbon::parse($renewsAt)))->toBeTrue()
        ->and($fresh->ends_at->equalTo(Carbon::parse($renewsAt)))->toBeTrue();
});

/**
 * ARCH-35: the period end of an auto-renewing provider subscription is the date it renews,
 * not the date access stops, so a reminder about it states the opposite of what happens.
 */
it('sends no expiry reminder for an auto-renewing provider subscription while a local one still gets its reminder', function (): void {
    [$providerUser] = lemonSqueezyLiveSubscription(overrides: [
        'ends_at' => now()->addDays(3),
        'current_period_ends_at' => now()->addDays(3),
    ]);

    $localUser = User::factory()->create(['email_verified_at' => now()]);
    Subscription::query()->create([
        'user_id' => $localUser->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonths(3),
        'ends_at' => now()->addDays(3),
        'current_period_starts_at' => now()->subMonths(3),
        'current_period_ends_at' => now()->addDays(3),
        'auto_renew' => true,
    ]);

    $sent = app(SubscriptionReminderService::class)->sendDueReminders();

    expect($sent)->toBe(1)
        ->and(NotificationRecipient::query()->where('user_id', $providerUser->getKey())->count())->toBe(0)
        ->and(NotificationRecipient::query()->where('user_id', $localUser->getKey())->count())->toBe(1);
});

/**
 * DB-08: `''` is an absence to `isProviderManaged()` but a value to the unique index, so
 * two empty writes would collide on a constraint meant for provider-managed rows only.
 */
it('normalizes an empty provider subscription id to null on every write', function (): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $rows = collect(range(1, 2))->map(fn (): Subscription => Subscription::query()->create([
        'user_id' => User::factory()->create()->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'provider_subscription_id' => '',
    ]));

    // Both write paths: the fillable create above and a forced write beside it.
    $rows->each(fn (Subscription $row) => $row->forceFill(['provider_subscription_id' => ''])->save());

    $rows->each(fn (Subscription $row) => expect($row->fresh()->provider_subscription_id)->toBeNull()
        ->and($row->fresh()->isProviderManaged())->toBeFalse());

    expect(Subscription::query()->providerManaged()->count())->toBe(0);
});

/**
 * A refundable first charge on this rail, with the numeric order id the refund endpoint
 * addresses and the durable key the cancellation is issued against.
 *
 * @return array{0: User, 1: Subscription, 2: \App\Models\Payment}
 */
function lemonSqueezyRefundableCharge(object $test): array
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::orderCreated($intent, [], [], '1001'))
        ->assertOk()
        ->assertJsonPath('result', 'activated');

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    return [$user, $subscription, $intent->fresh()->payment];
}

/**
 * CR-02: a settled refund returns the row to the free plan and a terminal status. Left
 * renewing at the provider, the next charge would reactivate that free plan, so the
 * cancellation is paired with the write that ends the subscription.
 */
it('cancels a provider-managed subscription at the provider when a refund settles', function (): void {
    config(['edugames.payments.lemon_squeezy.refund_contract_certified' => true]);

    Http::fake([
        'api.lemonsqueezy.com/v1/checkouts' => Http::response([
            'data' => ['id' => 'checkout-1', 'attributes' => ['url' => LemonSqueezyTestSupport::HOSTED_CHECKOUT_URL]],
        ], 201),
        'api.lemonsqueezy.com/v1/orders/*/refund' => Http::response([
            'data' => ['id' => '77', 'attributes' => ['refunded' => true]],
        ], 200),
        'api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([
            'data' => ['id' => 'sub-2001', 'attributes' => ['status' => 'cancelled']],
        ], 200),
    ]);

    [, $subscription, $payment] = lemonSqueezyRefundableCharge($this);

    $this->actingAs(User::factory()->admin()->create());
    $refund = app(RefundService::class)->refund($payment, 'Refunded after a support request.');

    expect($refund->status)->toBe('refunded')
        ->and($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        // The key stays on the row: later provider events still resolve it.
        ->and($subscription->fresh()->isProviderManaged())->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && str_contains($request->url(), 'subscriptions/sub-2001'));
});

/**
 * The money is already back with the payer, so a provider that refuses the cancellation
 * leaves it open for a retry rather than reversing a settled refund.
 */
it('settles a refund even when the provider refuses the cancellation', function (): void {
    config(['edugames.payments.lemon_squeezy.refund_contract_certified' => true]);

    Http::fake([
        'api.lemonsqueezy.com/v1/checkouts' => Http::response([
            'data' => ['id' => 'checkout-1', 'attributes' => ['url' => LemonSqueezyTestSupport::HOSTED_CHECKOUT_URL]],
        ], 201),
        'api.lemonsqueezy.com/v1/orders/*/refund' => Http::response([
            'data' => ['id' => '78', 'attributes' => ['refunded' => true]],
        ], 200),
        'api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([], 500),
    ]);

    [, $subscription, $payment] = lemonSqueezyRefundableCharge($this);

    $this->actingAs(User::factory()->admin()->create());
    $refund = app(RefundService::class)->refund($payment, 'Refunded after a support request.');

    expect($refund->status)->toBe('refunded')
        ->and($payment->fresh()->status->value)->toBe('refunded')
        ->and($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Refunded->value);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE');
});

/**
 * ARCH-27: the renewal authority is exactly one per subscription. Claiming a
 * provider-managed row here would charge a saved card that never bought this plan.
 */
it('never claims a provider-managed subscription for the local renewal scheduler', function (): void {
    [$providerUser, $providerSubscription] = lemonSqueezyLiveSubscription(overrides: [
        'ends_at' => now()->addHours(6),
        'current_period_ends_at' => now()->addHours(6),
    ]);

    $localUser = User::factory()->create(['email_verified_at' => now()]);
    $card = PaymentMethod::query()->create([
        'user_id' => $localUser->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-LOCAL-RENEWAL',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
    $localSubscription = Subscription::query()->create([
        'user_id' => $localUser->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonths(3),
        'ends_at' => now()->addHours(6),
        'current_period_starts_at' => now()->subMonths(3),
        'current_period_ends_at' => now()->addHours(6),
        'auto_renew' => true,
        'payment_method_id' => $card->getKey(),
    ]);

    // The provider-managed row holds a saved card too, so only the provider key may be
    // what keeps the local scheduler off it.
    $providerCard = PaymentMethod::query()->create([
        'user_id' => $providerUser->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-PROVIDER-MANAGED',
        'card_number_masked' => '**** **** **** 4321',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
    $providerSubscription->forceFill(['payment_method_id' => $providerCard->getKey()])->save();

    $due = app(CheckoutService::class)->subscriptionsDueForRenewal();

    expect($due->pluck('id')->all())->toBe([$localSubscription->getKey()]);
});

/**
 * The grant a purchase stood aside, in the shape `FreeSubscriptionService::standDownGrant()`
 * leaves it: the account's own lifetime row, cancelled with the stand-down reason and still
 * anchored on the date its usage buckets are keyed to.
 */
function lemonSqueezyStoodDownGrant(User $user, CarbonInterface $anchor): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', FreeSubscriptionService::PLAN_CODE)->value('id'),
        'status' => SubscriptionStatus::Cancelled->value,
        'source' => FreeSubscriptionService::SOURCE,
        'cancellation_reason' => FreeSubscriptionService::PURCHASE_PAUSED_REASON,
        'cancelled_at' => $anchor->copy()->addDay(),
        'auto_renew' => false,
        'starts_at' => $anchor,
        'current_period_starts_at' => $anchor,
        'ends_at' => $anchor->copy()->addMonth(),
        'current_period_ends_at' => $anchor->copy()->addMonth(),
    ]);
}

/**
 * O-77: the account falls back to the remainder of its one free grant when the paid period
 * ends. The restore used to run only at the subscriber's next login, so an account the
 * provider closed and whose owner never came back was recorded as holding no subscription
 * at all — and the four provider states that end access are one enumeration, so the case
 * iterates them rather than proving the one a brief named (retro-13).
 */
it('returns the account to its free grant on every provider state that ends access', function (array $attributes): void {
    $anchor = now()->subMonths(2)->startOfSecond();
    [$user, $subscription] = lemonSqueezyLiveSubscription();
    $grant = lemonSqueezyStoodDownGrant($user, $anchor);

    expect($user->fresh()->activeSubscription()->with('plan')->first()?->plan?->code)->toBe('premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        (string) $subscription->provider_subscription_id,
        $attributes,
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    $active = $user->fresh()->activeSubscription()->with('plan')->first();
    $resumed = $grant->fresh();

    expect($subscription->fresh()->grantsAccess())->toBeFalse()
        // No login, no middleware, no command: the delivery itself put the account back.
        ->and($active?->getKey())->toBe($grant->getKey())
        ->and($active?->plan?->code)->toBe(FreeSubscriptionService::PLAN_CODE)
        ->and($resumed->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($resumed->cancellation_reason)->toBeNull()
        // The remainder, not a fresh allowance: the bucket anchor may not move.
        ->and($resumed->current_period_starts_at?->toIso8601String())->toBe($anchor->toIso8601String())
        ->and($resumed->starts_at?->toIso8601String())->toBe($anchor->toIso8601String())
        // One grant for the life of the account.
        ->and(Subscription::query()
            ->where('user_id', $user->getKey())
            ->where('source', FreeSubscriptionService::SOURCE)
            ->count())->toBe(1);
})->with([
    'dunning ran out' => [['status' => 'unpaid', 'renews_at' => '2027-01-01T00:00:00.000000Z']],
    'the provider expired it' => [['status' => 'expired', 'ends_at' => '2020-01-01T00:00:00.000000Z']],
    'a cancellation whose period is already over' => [['status' => 'cancelled', 'ends_at' => '2020-01-01T00:00:00.000000Z']],
    'a collection pause that voids access' => [['status' => 'paused', 'pause' => ['mode' => 'void'], 'renews_at' => '2027-01-01T00:00:00.000000Z']],
]);

/**
 * The sibling path reaching the same state: a settled refund closes the paid period too,
 * and it must not leave the account on nothing until its owner next signs in.
 */
it('returns the account to its free grant when a refund settles', function (): void {
    config(['edugames.payments.lemon_squeezy.refund_contract_certified' => true]);

    Http::fake([
        'api.lemonsqueezy.com/v1/checkouts' => Http::response([
            'data' => ['id' => 'checkout-1', 'attributes' => ['url' => LemonSqueezyTestSupport::HOSTED_CHECKOUT_URL]],
        ], 201),
        'api.lemonsqueezy.com/v1/orders/*/refund' => Http::response([
            'data' => ['id' => '77', 'attributes' => ['refunded' => true]],
        ], 200),
        'api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([
            'data' => ['id' => 'sub-2001', 'attributes' => ['status' => 'cancelled']],
        ], 200),
    ]);

    [$user, $subscription, $payment] = lemonSqueezyRefundableCharge($this);
    $anchor = now()->subMonths(2)->startOfSecond();
    $grant = lemonSqueezyStoodDownGrant($user, $anchor);

    $this->actingAs(User::factory()->admin()->create());
    $refund = app(RefundService::class)->refund($payment, 'Refunded after a support request.');

    $active = $user->fresh()->activeSubscription()->with('plan')->first();

    expect($refund->status)->toBe('refunded')
        ->and($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and($active?->getKey())->toBe($grant->getKey())
        ->and($active?->plan?->code)->toBe(FreeSubscriptionService::PLAN_CODE)
        ->and($grant->fresh()->current_period_starts_at?->toIso8601String())->toBe($anchor->toIso8601String());
});

it('records on a held row whether the provider has already ended it', function (array $attributes, bool $ended): void {
    [, $subscription] = lemonSqueezyLiveSubscription(overrides: [
        'status' => SubscriptionStatus::Cancelled->value,
        'cancellation_reason' => Subscription::PROVIDER_DUPLICATE_REASON,
    ]);
    $subscription->forceFill(['cancel_at_period_end' => ! $ended])->save();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        (string) $subscription->provider_subscription_id,
        $attributes + ['updated_at' => now()->utc()->toIso8601ZuluString()],
    ))->assertOk()->assertJsonPath('result', 'held_subscription_synced');

    expect((bool) $subscription->fresh()->cancel_at_period_end)->toBe($ended);
})->with([
    'cancelled' => [['status' => 'cancelled'], true],
    'expired' => [['status' => 'expired'], true],
    'unpaid is only suspended' => [['status' => 'unpaid'], false],
    'active' => [['status' => 'active'], false],
]);

it('moves a queued row with the provider period only when it was bought behind that subscription', function (Closure $arrange, bool $moved): void {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
    [$user, $covering] = lemonSqueezyLiveSubscription();
    $previousEnd = $covering->current_period_ends_at;
    $newEnd = $previousEnd->copy()->addMonth();
    $row = fn (CarbonInterface $from, CarbonInterface $to): Subscription => Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => $from,
        'ends_at' => $to,
        'current_period_starts_at' => $from,
        'current_period_ends_at' => $to,
    ]);
    $queued = $row($previousEnd, $previousEnd->copy()->addMonth());
    $buy = function (Subscription $on, array $metadata = [CheckoutService::QUEUED_PURCHASE => true], string $status = 'paid') use ($user): Payment {
        $attributes = [
            'user_id' => $user->getKey(),
            'plan_id' => $on->plan_id,
            'provider_id' => PaymentProvider::query()->where('code', LemonSqueezyTestSupport::PROVIDER_CODE)->value('id'),
            'amount_minor' => 100,
            'currency' => 'UZS',
        ];
        $intent = PaymentIntent::query()->create($attributes + ['public_id' => (string) Str::ulid(), 'status' => 'paid', 'metadata' => $metadata, 'subscription_id' => $on->getKey()]);

        return Payment::query()->create($attributes + [
            'public_id' => (string) Str::ulid(),
            'payment_intent_id' => $intent->getKey(),
            'subscription_id' => $on->getKey(),
            'status' => $status,
            'period_starts_at' => $on->current_period_starts_at,
            'period_ends_at' => $on->current_period_ends_at,
        ]);
    };
    $state = $arrange($buy, $queued, $covering, $row) ?? 'active';

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        (string) $covering->provider_subscription_id,
        ['status' => $state, 'renews_at' => $newEnd->copy()->utc()->toIso8601ZuluString()],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    $shift = $moved ? $newEnd->getTimestamp() - $previousEnd->getTimestamp() : 0;
    $start = $previousEnd->copy()->addSeconds($shift);
    $end = $previousEnd->copy()->addMonth()->addSeconds($shift);
    $payment = Payment::query()->where('subscription_id', $queued->getKey())->first();

    expect($covering->fresh()->current_period_ends_at->equalTo($newEnd))->toBeTrue()
        ->and($queued->fresh()->current_period_starts_at->toDateTimeString())->toBe($start->toDateTimeString())
        ->and($queued->fresh()->current_period_ends_at->toDateTimeString())->toBe($end->toDateTimeString());

    if ($moved) {
        expect($payment->period_starts_at->toDateTimeString())->toBe($start->toDateTimeString())
            ->and($payment->period_ends_at->toDateTimeString())->toBe($end->toDateTimeString());
    }
})->with([
    'bought behind it' => [function (Closure $buy, Subscription $queued): void {
        $buy($queued);
    }, true],
    'granted, not bought' => [fn () => null, false],
    'its purchase was refunded' => [function (Closure $buy, Subscription $queued): void {
        $buy($queued, status: 'refunded');
    }, false],
    'bought, but not as a queued purchase' => [function (Closure $buy, Subscription $queued): void {
        $buy($queued, []);
    }, false],
    'the bought row is not queued behind it' => [function (Closure $buy, Subscription $queued, Subscription $covering, Closure $row): void {
        $buy($row(now()->subMonths(3), now()->subMonths(2)));
    }, false],
    'the subscription grants no access' => [function (Closure $buy, Subscription $queued, Subscription $covering): string {
        $buy($queued);
        $covering->forceFill(['status' => SubscriptionStatus::Expired->value, 'cancellation_reason' => Subscription::PROVIDER_SUSPENDED_REASON])->save();

        return 'unpaid';
    }, false],
]);
