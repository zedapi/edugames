<?php

use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    Http::fake([
        'api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([
            'data' => ['attributes' => ['renews_at' => now()->addMonths(6)->toIso8601ZuluString()]],
        ], 200),
        'api.lemonsqueezy.com/v1/prices/*' => Http::response([
            'data' => ['id' => 'price-renewal-1', 'attributes' => ['unit_price' => 6_900_000]],
        ], 200),
    ]);
});

/**
 * A live soum subscription, sold before the price change.
 *
 * @return array{0: User, 1: Subscription, 2: int}
 */
function grandfatheredSoumSubscription(object $test): array
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-grandfathered-1'))->assertOk();

    $subscription = Subscription::query()->where('user_id', $user->getKey())->firstOrFail();

    return [$user, $subscription, (int) $intent->amount_minor];
}

/**
 * After the price row moves to the dollar store the quote resolves to dollars, while the
 * old store keeps charging soum. A quote-sourced currency would record 9 601 321 tiyin as
 * $96 013.21 and drop the row out of the soum-filtered withdrawable balance.
 */
it('records a grandfathered renewal in soum while the price row already names dollars', function (): void {
    [$user, $subscription, $total] = grandfatheredSoumSubscription($this);

    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        'sub-grandfathered-1',
        ['billing_reason' => 'renewal', 'total' => $total, 'currency' => 'UZS', 'identifier' => 'INV-grandfathered'],
        'inv-grandfathered-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    $renewal = Payment::query()->latest('id')->firstOrFail();

    expect($renewal->currency)->toBe('UZS')
        ->and((int) $renewal->amount_minor)->toBe($total)
        ->and((int) Payment::query()->capturedForWithdrawalBalance()->sum('amount_minor'))->toBe($total * 2);
});

it('records and alerts a renewal whose currency differs from the expectation, and extends the period', function (): void {
    [$user, $subscription, $total] = grandfatheredSoumSubscription($this);

    $endsBefore = $subscription->fresh()->current_period_ends_at;

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        'sub-grandfathered-1',
        ['billing_reason' => 'renewal', 'total' => 1199, 'currency' => 'USD', 'identifier' => 'INV-unexpected'],
        'inv-unexpected-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    $renewal = Payment::query()->latest('id')->firstOrFail();

    expect($renewal->currency)->toBe('USD')
        ->and((int) $renewal->amount_minor)->toBe(1199)
        ->and($subscription->fresh()->current_period_ends_at?->greaterThan($endsBefore))->toBeTrue()
        ->and(PaymentEvent::query()->where('event', PaymentEvent::RENEWAL_CURRENCY_UNEXPECTED)->count())->toBe(1);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.renewal_currency_unexpected'
            && (string) ($context['expected_currency'] ?? '') === 'UZS'
            && (string) ($context['payload_currency'] ?? '') === 'USD')
        ->once();
});

it('refuses a renewal in a currency the platform does not hold', function (): void {
    [$user, $subscription, $total] = grandfatheredSoumSubscription($this);
    $paymentsBefore = Payment::query()->count();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        'sub-grandfathered-1',
        ['billing_reason' => 'renewal', 'total' => $total, 'currency' => 'EUR', 'identifier' => 'INV-eur'],
        'inv-eur-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_currency_unreadable');

    expect(Payment::query()->count())->toBe($paymentsBefore);
});

/**
 * `activateSubscription()` reuses one subscription row across a plan change, so a buyer
 * whose first plan was paid on a local rail and who then buys on the international one has
 * a single row whose oldest payment is the local one. The currency comes from the row's own
 * `price_currency`, never from that payment.
 */
it('reads the expectation from the subscription rather than its oldest payment', function (): void {
    [$user, $subscription, $total] = grandfatheredSoumSubscription($this);

    $subscription->forceFill(['price_currency' => 'USD'])->save();

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        'sub-grandfathered-1',
        ['billing_reason' => 'renewal', 'total' => 1199, 'currency' => 'USD', 'identifier' => 'INV-usd-expected'],
        'inv-usd-expected-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    expect(Payment::query()->latest('id')->firstOrFail()->currency)->toBe('USD')
        ->and(PaymentEvent::query()->where('event', PaymentEvent::RENEWAL_CURRENCY_UNEXPECTED)->count())->toBe(0);
});

it('refuses an order whose currency differs from the intent it names', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, ['currency' => 'USD']))
        ->assertOk()
        ->assertJsonPath('result', 'currency_mismatch');

    expect($intent->fresh()->payment->status->value)->not->toBe('paid')
        ->and($user->activeSubscription()->exists())->toBeFalse();
});
