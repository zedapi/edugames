<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PremiumOfferCheckoutContext;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
    $this->seed(PlansSeeder::class);
    Queue::fake();
    publishLegalArchive();
    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.recurring_user_ids' => '',
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.allowed_ips' => [],
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
        'edugames.payments.click.recurring_max_failures' => 3,
        'edugames.payments.click.recurring_renew_before_days' => 1,
    ]);
    PaymentProvider::query()->updateOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);
    PaymentProvider::query()->updateOrCreate(['code' => 'click_card'], ['name' => 'Click Card', 'is_active' => true]);
    $this->buyer = User::factory()->create(['email_verified_at' => now()]);
});

/**
 * @param  array<string, mixed>|Closure  $payment
 */
function savedCardGateway(array|Closure $payment, ?Closure $status = null): void
{
    Http::fake([
        '*card_token/payment' => $payment instanceof Closure ? $payment : Http::response($payment),
        '*payment/status*' => $status ?? clickAnswer(errorCode: -44, errorNote: 'Not found'),
        '*' => Http::response(['error_code' => 0]),
    ]);
}

function savedCardAnswer(int $paymentStatus): Closure
{
    $paymentId = 5345;

    return function () use (&$paymentId, $paymentStatus) {
        return Http::response(['error_code' => 0, 'payment_id' => ++$paymentId, 'payment_status' => $paymentStatus]);
    };
}

function savedCardOf(User $user): PaymentMethod
{
    return PaymentMethod::query()->firstOrCreate(['user_id' => $user->getKey(), 'provider' => 'click_card'], [
        'card_token' => 'TOK-SAVED',
        'card_number_masked' => '860012******1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

function payWithSavedCard(User $user, string $plan = 'premium', array $extra = []): TestResponse
{
    return test()->actingAs($user)->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
        'method_id' => savedCardOf($user)->getKey(),
        'sms_code' => '12345',
        'plan_code' => $plan,
        ...$extra,
    ]);
}

function savedCardPaymentRequests(): int
{
    return Http::recorded(fn ($request) => str_contains($request->url(), 'card_token/payment'))->count();
}

function savedCardOrders(User $user): Illuminate\Support\Collection
{
    return PaymentIntent::query()->where('user_id', $user->getKey())->orderBy('id')->get();
}

function chargedAuditRows(User $user): int
{
    return UserAuditLog::query()->where('user_id', $user->getKey())->where('action', 'billing.card_payment.charged')->count();
}

it('answers a second submission that arrives while the first is at the provider without charging', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $second = null;
    $answer = savedCardAnswer(2);
    savedCardGateway(function () use (&$second, $answer) {
        $second ??= payWithSavedCard($this->buyer);

        return $answer();
    });

    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'paid');

    $second->assertStatus(422)
        ->assertJsonPath('errors.payment_method.0.message', __('billing.errors.card_payment_in_progress', [], 'uz'));
    expect(savedCardPaymentRequests())->toBe(1)
        ->and(savedCardOrders($this->buyer))->toHaveCount(1);
});

it('keeps the purchase lock for longer than the provider may take to answer', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $second = null;
    $answer = savedCardAnswer(2);
    savedCardGateway(function () use (&$second, $answer) {
        $this->travel(41)->seconds();
        $second ??= payWithSavedCard($this->buyer);

        return $answer();
    });

    payWithSavedCard($this->buyer)->assertOk();

    $second->assertStatus(422);
    expect(savedCardPaymentRequests())->toBe(1);
});

it('returns the held order to a repeated submission and sends no payment request', function (): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');
    $order = savedCardOrders($this->buyer)->sole();

    $this->travel(30)->minutes();
    $repeat = payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');

    expect($repeat->json('redirect_url'))->toContain($order->public_id)
        ->and(savedCardPaymentRequests())->toBe(1)
        ->and(savedCardOrders($this->buyer))->toHaveCount(1)
        ->and(chargedAuditRows($this->buyer))->toBe(1);
});

it('returns the order that was just paid even though the first purchase changed the quote', function (): void {
    savedCardGateway(savedCardAnswer(2));
    $checkout = app(CheckoutService::class);
    $plus = $checkout->createIntent($this->buyer, 'plus', 'click', null)['intent']->fresh();
    $checkout->confirmPaid($plus, 'charge-plus', []);
    $this->travel(5)->days();
    $quoted = fn (): int => (int) app(CheckoutService::class)->quote(Plan::query()->where('code', 'premium')->firstOrFail(), $this->buyer->fresh(), null, 'click_card', true)['amount_after_minor'];
    $shown = $quoted();

    payWithSavedCard($this->buyer, extra: ['expected_amount_minor' => $shown])->assertOk()->assertJsonPath('status', 'paid');
    $order = savedCardOrders($this->buyer)->last();
    expect($quoted())->not->toBe($shown);

    $this->travel(9)->minutes();
    $repeat = payWithSavedCard($this->buyer, extra: ['expected_amount_minor' => $shown])->assertOk()->assertJsonPath('status', 'paid');

    expect($repeat->json('redirect_url'))->toContain($order->public_id)
        ->and(savedCardPaymentRequests())->toBe(1)
        ->and(savedCardOrders($this->buyer))->toHaveCount(2)
        ->and(chargedAuditRows($this->buyer))->toBe(1);
});

it('charges a submission that is a new purchase', function (string $second, int $minutes, ?Closure $between): void {
    savedCardGateway(savedCardAnswer(2));
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'paid');

    $this->travel($minutes)->minutes();
    $between?->call($this);
    payWithSavedCard($this->buyer, $second)->assertOk()->assertJsonPath('status', 'paid');

    expect(savedCardPaymentRequests())->toBe(2)
        ->and(chargedAuditRows($this->buyer))->toBe(2);
})->with([
    'another plan at once' => ['vip', 0, null],
    'the same plan eleven minutes later' => ['premium', 11, null],
    'the same plan after the first was refunded' => ['premium', 1, fn () => Payment::query()->where('user_id', $this->buyer->getKey())->update(['status' => PaymentStatus::Refunded->value])],
]);

it('charges again once the held order is past its own deadline', function (): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');

    $this->travel(71)->hours();
    $this->artisan('billing:expire-pending')->assertExitCode(0);
    payWithSavedCard($this->buyer)->assertOk();
    expect(savedCardPaymentRequests())->toBe(1);

    $this->travel(2)->hours();
    $this->artisan('billing:expire-pending')->assertExitCode(0);
    payWithSavedCard($this->buyer)->assertOk();

    expect(savedCardPaymentRequests())->toBe(2);
});

it('does not answer a purchase with a renewal of the same plan', function (string $status): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer)->assertOk();
    $renewal = savedCardOrders($this->buyer)->sole();
    $renewal->forceFill(['status' => $status, 'confirmed_at' => now(), 'metadata' => [...$renewal->metadata, 'renewal_origin' => true]])->save();
    $renewal->payment->forceFill(['status' => $status])->save();

    payWithSavedCard($this->buyer)->assertOk();

    expect(savedCardPaymentRequests())->toBe(2)
        ->and(savedCardOrders($this->buyer))->toHaveCount(2);
})->with(['held' => 'pending', 'paid' => 'paid']);

it('does not answer one buyer with the order of another', function (): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer)->assertOk();
    $other = User::factory()->create(['email_verified_at' => now()]);

    payWithSavedCard($other)->assertOk();

    expect(savedCardPaymentRequests())->toBe(2)
        ->and(savedCardOrders($other))->toHaveCount(1);
});

it('charges the card after the same plan was just paid on another rail', function (): void {
    savedCardGateway(savedCardAnswer(2));
    $checkout = app(CheckoutService::class);
    $checkout->confirmPaid($checkout->createIntent($this->buyer, 'premium', 'click', null)['intent']->fresh(), 'charge-premium', []);

    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'paid');

    expect(savedCardPaymentRequests())->toBe(1)
        ->and(chargedAuditRows($this->buyer))->toBe(1);
});

it('links no offer to an order that existed before it', function (): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer, 'vip')->assertOk()->assertJsonPath('status', 'pending');
    $planId = Plan::query()->where('code', 'vip')->value('id');
    $offer = PremiumOffer::query()->create([
        'public_id' => str_repeat('c', 24),
        'user_id' => $this->buyer->getKey(),
        'campaign_id' => PremiumOfferCampaign::query()->create(['key' => 'ladder', 'plan_id' => $planId, 'is_active' => true, 'rollout_percentage' => 100, 'granted_cap' => 10, 'offer_lifetime_hours' => 72, 'stage_gap_days' => 7, 'cooldown_days' => 30, 'min_charge_minor' => 1_000_000])->getKey(),
        'plan_id' => $planId,
        'status' => PremiumOffer::STATUS_CLICKED,
        'stage' => 1,
        'discount_bps' => 3000,
        'granted_at' => now(),
        'expires_at' => now()->addDay(),
    ]);

    $this->withSession([PremiumOfferCheckoutContext::SESSION_KEY => $offer->getKey()]);
    payWithSavedCard($this->buyer, 'vip')->assertOk()->assertJsonPath('status', 'pending');

    expect($offer->fresh()->payment_intent_id)->toBeNull()
        ->and($offer->fresh()->status)->toBe(PremiumOffer::STATUS_CLICKED)
        ->and(savedCardPaymentRequests())->toBe(1);
});

it('answers a taken charge it could not record as pending, reports it and never charges it twice', function (): void {
    Exceptions::fake();
    savedCardGateway(savedCardAnswer(2), clickAnswer(5346, 2));
    $unavailable = true;
    Subscription::creating(function () use (&$unavailable): void {
        throw_if($unavailable, new RuntimeException('activation store unavailable'));
    });

    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'activation store unavailable');
    expect(savedCardPaymentRequests())->toBe(1);

    $unavailable = false;
    $this->travel(3)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect(savedCardOrders($this->buyer)->sole()->status)->toBe('paid');
});

it('lets a failure of an order nobody was charged for surface', function (): void {
    savedCardGateway(function () {
        throw new LogicException('not reached');
    });
    $promo = App\Models\PromoCode::query()->create(['code' => 'WHOLE', 'type' => 'percent', 'value_minor' => 10_000, 'currency' => 'UZS', 'per_user_limit' => 1, 'is_active' => true]);
    Subscription::creating(fn () => throw new RuntimeException('activation store unavailable'));

    payWithSavedCard($this->buyer, extra: ['promo_code' => $promo->code])->assertStatus(500);

    expect(savedCardPaymentRequests())->toBe(0);
});
