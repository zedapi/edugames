<?php

use App\Exceptions\Billing\PromoLimitReachedException;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function promoFixture(array $overrides = [], array $planCodes = []): PromoCode
{
    $promo = PromoCode::query()->create(array_merge([
        'code' => 'PROMO'.Str::upper(Str::random(6)),
        'type' => 'percent',
        'value_minor' => 10000,
        'currency' => 'UZS',
        'max_uses' => 100,
        'per_user_limit' => 1,
        'is_active' => true,
    ], $overrides));

    foreach ($planCodes as $code) {
        $promo->plans()->attach(Plan::query()->where('code', $code)->firstOrFail());
    }

    return $promo->fresh(['plans']);
}

function assertPromoQuoteRejected(Plan $plan, User $user, string $promoCode, string $errorKey): void
{
    try {
        app(CheckoutService::class)->quote($plan, $user, $promoCode, 'paynet');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('promo_code')
            ->and($exception->errors()['promo_code'][0])->toBe(__('billing.errors.'.$errorKey));

        return;
    }

    throw new RuntimeException('Expected the promo quote to be rejected with '.$errorKey.'.');
}

function promoBillingIntent(User $user, Plan $plan, PromoCode $promo, int $amountMinor): PaymentIntent
{
    $provider = PaymentProvider::query()->firstOrCreate(
        ['code' => 'paynet'],
        ['name' => 'Paynet', 'is_active' => true],
    );

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => [
            'promo' => ['id' => $promo->getKey(), 'code' => $promo->code],
            'amount_before_minor' => (int) $plan->price_minor,
            'discount_amount_minor' => (int) $plan->price_minor - $amountMinor,
            'change_type' => 'new',
        ],
        'expires_at' => now()->addHour(),
    ]);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    return $intent->fresh(['payment', 'plan', 'provider', 'user']);
}

it('rejects an inactive promo code at quote time', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    promoFixture(['code' => 'INACTIVE1', 'is_active' => false]);

    assertPromoQuoteRejected($plan, $user, 'INACTIVE1', 'promo_invalid');
});

it('rejects a promo whose start date is still in the future', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    promoFixture(['code' => 'NOTYET01', 'starts_at' => now()->addDay()]);

    assertPromoQuoteRejected($plan, $user, 'NOTYET01', 'promo_inactive');
});

it('rejects an expired promo code', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    promoFixture(['code' => 'EXPIRED1', 'starts_at' => now()->subMonth(), 'ends_at' => now()->subDay()]);

    assertPromoQuoteRejected($plan, $user, 'EXPIRED1', 'promo_expired');
});

it('rejects a promo whose global usage limit is exhausted', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $promo = promoFixture(['code' => 'MAXEDOUT', 'max_uses' => 1]);
    $promo->forceFill(['uses_count' => 1])->save();

    assertPromoQuoteRejected($plan, $user, 'MAXEDOUT', 'promo_limit');
});

it('rejects a promo the user has already redeemed up to their per-user limit', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $promo = promoFixture(['code' => 'ONCEONLY', 'per_user_limit' => 1]);

    PromoCodeRedemption::query()->create([
        'promo_code_id' => $promo->getKey(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => null,
        'payment_id' => null,
        'code' => $promo->code,
        'amount_before_minor' => 0,
        'discount_amount_minor' => 0,
        'amount_after_minor' => 0,
        'redeemed_at' => now(),
    ]);

    assertPromoQuoteRejected($plan, $user, 'ONCEONLY', 'promo_user_limit');
});

it('rejects a promo restricted to a different plan', function (): void {
    $user = User::factory()->create();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    promoFixture(['code' => 'PLUSONLY'], ['plus']);

    assertPromoQuoteRejected($premium, $user, 'PLUSONLY', 'promo_plan');
});

it('rounds a percentage discount half-up at the tiyin boundary', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    // 12345 tiyin at 50% is 6172.5 tiyin, which must round up to 6173.
    $plan->forceFill(['price_minor' => 12345])->save();
    promoFixture(['code' => 'HALFOFF1', 'type' => 'percent', 'value_minor' => 5000]);

    $quote = app(CheckoutService::class)->quote($plan->fresh(), $user, 'HALFOFF1', 'paynet');

    expect($quote['discount_amount_minor'])->toBe(6173)
        ->and($quote['amount_after_minor'])->toBe(6172);
});

it('caps a fixed discount at the amount owed and never charges below zero', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    promoFixture(['code' => 'BIGFIXED', 'type' => 'fixed', 'value_minor' => 999_999_999]);

    $quote = app(CheckoutService::class)->quote($plan, $user, 'BIGFIXED', 'paynet');

    expect($quote['discount_amount_minor'])->toBe((int) $plan->price_minor)
        ->and($quote['amount_after_minor'])->toBe(0);
});

it('grants entitlement to only one of two pending intents sharing a per-user promo', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $promo = promoFixture(['code' => 'ONCEUSER', 'max_uses' => null, 'per_user_limit' => 1]);

    // Both intents were quoted while the promo still had headroom (TOCTOU window).
    $first = promoBillingIntent($user, $plan, $promo, 1000);
    $second = promoBillingIntent($user, $plan, $promo, 1000);
    $checkout = app(CheckoutService::class);

    $checkout->confirmPaid($first, 'ext-first', []);

    expect(fn () => $checkout->confirmPaid($second, 'ext-second', []))
        ->toThrow(PromoLimitReachedException::class);

    expect(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(PromoCodeRedemption::query()->where('promo_code_id', $promo->getKey())->count())->toBe(1)
        ->and($second->fresh()->status)->toBe('pending');
});

it('refuses to mint a subscription when a maxed promo is enforced at confirmation', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $promo = promoFixture(['code' => 'RACEMAX1', 'max_uses' => 1]);
    $promo->forceFill(['uses_count' => 1])->save();

    $intent = promoBillingIntent($user, $plan, $promo, 0);

    try {
        app(CheckoutService::class)->confirmPaid($intent, 'promo-'.$intent->public_id, []);
    } catch (PromoLimitReachedException $exception) {
        expect($exception->reason)->toBe('promo_limit');

        expect($intent->fresh()->status)->toBe('pending')
            ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(0)
            ->and(PromoCodeRedemption::query()->where('payment_intent_id', $intent->getKey())->count())->toBe(0)
            ->and($promo->fresh()->uses_count)->toBe(1);

        return;
    }

    throw new RuntimeException('Expected a global promo-limit rejection.');
});

it('refuses to mint a subscription when a per-user promo cap is enforced at confirmation', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $promo = promoFixture(['code' => 'PERUSER1', 'max_uses' => null, 'per_user_limit' => 1]);

    PromoCodeRedemption::query()->create([
        'promo_code_id' => $promo->getKey(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => null,
        'payment_id' => null,
        'code' => $promo->code,
        'amount_before_minor' => 0,
        'discount_amount_minor' => 0,
        'amount_after_minor' => 0,
        'redeemed_at' => now(),
    ]);

    $intent = promoBillingIntent($user, $plan, $promo, 0);

    try {
        app(CheckoutService::class)->confirmPaid($intent, 'promo-'.$intent->public_id, []);
    } catch (PromoLimitReachedException $exception) {
        expect($exception->reason)->toBe('promo_user_limit');

        expect($intent->fresh()->status)->toBe('pending')
            ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(0)
            ->and(PromoCodeRedemption::query()->where('promo_code_id', $promo->getKey())->count())->toBe(1);

        return;
    }

    throw new RuntimeException('Expected a per-user promo-limit rejection.');
});
