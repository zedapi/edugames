<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    LemonSqueezyTestSupport::configure();
});

/**
 * The quote is the authority for what a buyer-initiated purchase persists. Before this
 * change every creation site read `plans.currency`, so an absolute dollar price would have
 * been stored as soum — and `Payment::WITHDRAWAL_BALANCE_CURRENCY` filtering is only safe
 * because the row carries its true currency.
 */
it('writes the quote currency on the intent and the payment of a hosted checkout', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);
    Http::fake([
        'api.lemonsqueezy.com/v1/checkouts' => Http::response([
            'data' => ['id' => 'checkout-usd-1', 'attributes' => ['url' => 'https://usd-store.lemonsqueezy.com/checkout/hosted-1']],
        ], 201),
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();

    expect((int) $intent->amount_minor)->toBe(1199)
        ->and($intent->currency)->toBe('USD')
        ->and((int) $payment->amount_minor)->toBe(1199)
        ->and($payment->currency)->toBe('USD')
        ->and((int) data_get($intent->metadata, 'base_amount_minor'))->toBe(1199)
        ->and((int) data_get($intent->metadata, 'provider_markup_amount_minor'))->toBe(0)
        ->and((string) data_get($intent->metadata, 'currency'))->toBe('USD');
});

it('keeps a local rail purchase in soum, unchanged', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $result = app(CheckoutService::class)->createIntent($user, 'premium', 'paynet', null);
    $intent = $result['intent'];
    $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();

    expect($intent->currency)->toBe('UZS')
        ->and($payment->currency)->toBe('UZS')
        ->and((int) $intent->amount_minor)->toBe((int) $plan->price_minor);
});

it('records a provider-origin renewal in the currency the provider named', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonths(2),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonths(2),
        'price_currency' => 'UZS',
    ]);

    $intent = app(CheckoutService::class)->createProviderOriginIntent(
        $user,
        $plan,
        LemonSqueezyTestSupport::PROVIDER_CODE,
        9_601_321,
        ['subscription_id' => 'sub-authority-1'],
        'inv-authority-1',
        null,
        true,
        $subscription,
        'UZS',
    );

    $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();

    expect($intent->currency)->toBe('UZS')
        ->and($payment->currency)->toBe('UZS')
        ->and((int) $payment->amount_minor)->toBe(9_601_321);
});

it('refuses a provider-origin intent that names no currency', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    expect(fn () => app(CheckoutService::class)->createProviderOriginIntent(
        $user,
        $plan,
        'paynet',
        (int) $plan->price_minor,
        ['order_id' => 'legacy-1'],
        'legacy-1',
    ))->toThrow(InvalidArgumentException::class);
});

/**
 * The token rail freezes an amount for a plan, and a renewal charges that frozen figure;
 * the currency it was frozen in travels with it rather than being re-derived from today's
 * quote. The rail is soum-only today, which is exactly what this pins.
 */
it('writes the frozen currency on a token-rail renewal', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $method = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-AUTHORITY',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addDay(),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addDay(),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        'renewal_amount_minor' => (int) $plan->price_minor,
        'price_currency' => 'UZS',
    ]);

    Http::fake(['*' => Http::response(['error_code' => 0, 'payment_id' => 991], 200)]);

    app(CheckoutService::class)->chargeRenewal($subscription->fresh());

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    expect($intent->currency)->toBe('UZS')
        ->and((int) $intent->amount_minor)->toBe((int) $plan->price_minor);
});
