<?php

use App\Enums\SubscriptionStatus;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

it('carries the store, currency and variant columns', function (): void {
    expect(Schema::hasColumn('plan_provider_prices', 'price_minor'))->toBeTrue()
        ->and(Schema::hasColumn('plan_provider_prices', 'currency'))->toBeTrue()
        ->and(Schema::hasColumn('plan_provider_prices', 'store_key'))->toBeTrue()
        ->and(Schema::hasColumn('subscriptions', 'price_currency'))->toBeTrue()
        ->and(Schema::hasColumn('subscriptions', 'store_key'))->toBeTrue()
        ->and(Schema::hasColumn('subscriptions', 'provider_variant_id'))->toBeTrue()
        ->and(Schema::hasColumn('payments', 'store_key'))->toBeTrue();

    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $row = \App\Models\PlanProviderPrice::forPlan((int) $plan->getKey(), LemonSqueezyTestSupport::PROVIDER_CODE);

    expect($row?->store_key)->toBe('default')
        ->and($row?->price_minor)->toBeNull()
        ->and($row?->currency)->toBeNull();
});

/**
 * The backfill is what keeps the first renewal after the price change comparable: a live
 * soum subscription must say so in its own column, and the variant it renews on has to be
 * readable without the plan's price row, which moves to the other store.
 */
it('backfills the currency and the variant of a live provider-managed subscription', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
        'sub-backfill-1',
    );

    $subscription->forceFill([
        'price_currency' => null,
        'store_key' => null,
        'provider_variant_id' => null,
    ])->save();

    PaymentIntent::query()->whereKey($intent->getKey())->update(['subscription_id' => $subscription->getKey()]);

    (require base_path('database/migrations/2026_10_26_120000_add_store_and_currency_to_billing_tables.php'))->up();

    $after = $subscription->fresh();

    expect($after->price_currency)->toBe('UZS')
        ->and($after->store_key)->toBe('default')
        ->and($after->provider_variant_id)->toBe(LemonSqueezyTestSupport::variantFor('premium'));
});

it('leaves a subscription the rail never sold untouched', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin_grant',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    (require base_path('database/migrations/2026_10_26_120000_add_store_and_currency_to_billing_tables.php'))->up();

    expect($subscription->fresh()->price_currency)->toBeNull();
});

/**
 * The backfill's rail predicate: a provider-managed subscription this rail never sold must
 * not be stamped, or a Click-card subscription would start claiming a Lemon store.
 */
it('leaves a provider-managed subscription of another rail untouched', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'provider_subscription_id' => 'other-rail-1',
    ]);

    Payment::query()->create([
        'public_id' => 'pay-other-rail-1',
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'subscription_id' => $subscription->getKey(),
        'provider_id' => App\Models\PaymentProvider::query()->firstOrCreate(
            ['code' => 'click_card'],
            ['name' => 'Click Card', 'is_active' => true],
        )->getKey(),
        'amount_minor' => (int) $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now()->subMonth(),
    ]);

    (require base_path('database/migrations/2026_10_26_120000_add_store_and_currency_to_billing_tables.php'))->up();

    $after = $subscription->fresh();

    expect($after->price_currency)->toBeNull()
        ->and($after->store_key)->toBeNull();
});

it('stamps the purchase currency at activation and the delivering store on the payment', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = Subscription::query()->where('user_id', $user->getKey())->firstOrFail();
    $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();

    expect($subscription->price_currency)->toBe('UZS')
        ->and($payment->store_key)->toBe('default');
});

/**
 * A provider-origin renewal records what the provider charged. Letting it write the
 * expectation it is compared against would silence every later mismatch, so it fills the
 * column only while that column is empty.
 */
it('states the dollar unit in the success notification of a dollar payment', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);
    Http::fake([
        'api.lemonsqueezy.com/v1/checkouts' => Http::response([
            'data' => ['id' => 'checkout-notify-1', 'attributes' => ['url' => 'https://usd-store.lemonsqueezy.com/checkout/hosted-1']],
        ], 201),
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'first_order_item' => ['variant_id' => 'variant-usd-1'],
    ]))->assertOk()->assertJsonPath('result', 'activated');

    $message = (string) Notification::query()->latest('id')->firstOrFail()->message;

    expect($message)->toContain('11.99 USD')
        ->and($message)->not->toContain('11.99 UZS');
});

it('keeps a renewal from rewriting the currency a buyer-initiated purchase stamped', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
        'sub-renewal-currency-1',
    );

    expect($subscription->price_currency)->toBe('UZS');

    $renewalIntent = app(CheckoutService::class)->createProviderOriginIntent(
        $user,
        $plan,
        LemonSqueezyTestSupport::PROVIDER_CODE,
        (int) $intent->amount_minor,
        ['subscription_id' => 'sub-renewal-currency-1'],
        'inv-renewal-currency-1',
        null,
        true,
        $subscription,
        'USD',
    );

    expect($renewalIntent->currency)->toBe('USD');

    app(CheckoutService::class)->confirmPaid(
        $renewalIntent->fresh(['payment', 'plan', 'provider', 'user']),
        'inv-renewal-currency-1',
        [],
    );

    expect($subscription->fresh()->price_currency)->toBe('UZS');
});
