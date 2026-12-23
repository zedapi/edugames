<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\CancelProviderSubscription;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\ProviderCancellationService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => Http::response(['data' => ['attributes' => ['status' => 'cancelled']]])]);
    Queue::fake();
    $this->travelTo(now()->startOfSecond());
});

function offerOrders(): array
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $promo = PromoCode::query()->create([
        'code' => 'ONEPERUSER',
        'type' => 'percent',
        'value_minor' => 3000,
        'currency' => 'UZS',
        'max_uses' => null,
        'per_user_limit' => 1,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDay(),
        'is_active' => true,
    ]);
    $promo->plans()->sync([Plan::query()->where('code', 'premium')->value('id')]);
    $intents = [];

    foreach ([0, 1] as $ignored) {
        $intents[] = app(CheckoutService::class)
            ->createIntent($user, 'premium', 'lemon_squeezy', $promo->code, promoRecurs: true)['intent']
            ->fresh(['payment', 'plan', 'provider', 'user']);
    }

    return [$user, $promo, ...$intents];
}

function deliverOrder(PaymentIntent $intent, string $order): void
{
    LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::orderCreated($intent, [], [], $order))
        ->assertOk()->assertJsonPath('result', 'activated');
}

function deliverSubscription(PaymentIntent $intent, string $key, int $months = 1): Illuminate\Testing\TestResponse
{
    return LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::subscriptionCreated($intent, $key, [
        'renews_at' => now()->addMonths($months)->toIso8601ZuluString(),
    ]));
}

function subscriptionByKey(string $key): Subscription
{
    return Subscription::query()->where('provider_subscription_id', $key)->firstOrFail();
}

function paymentOf(PaymentIntent $intent): Payment
{
    return Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();
}

function boughtRow(PaymentIntent $intent): Subscription
{
    return Subscription::query()->findOrFail(paymentOf($intent)->subscription_id);
}

function paidTwice(): array
{
    [$user, $promo, $first, $second] = offerOrders();
    deliverOrder($first, 'order-1');
    deliverSubscription($first, 'sub-first')->assertOk();
    deliverOrder($second, 'order-2');
    deliverSubscription($second, 'sub-second')->assertOk()->assertJsonPath('result', 'duplicate_subscription_held');

    return [$user, $promo, $first, $second];
}

it('records the second offer charge and grants its period after the first', function (): void {
    [$user, $promo, $first, $second] = paidTwice();
    $renewing = subscriptionByKey('sub-first');
    $bought = boughtRow($second);
    $payment = paymentOf($second);

    expect($second->fresh()->status)->toBe('paid')
        ->and($payment->status)->toBe(PaymentStatus::Paid)
        ->and($bought->is($renewing))->toBeFalse()
        ->and($bought->isProviderManaged())->toBeFalse()
        ->and($bought->current_period_starts_at->equalTo($renewing->current_period_ends_at))->toBeTrue()
        ->and($bought->current_period_ends_at->equalTo($renewing->current_period_ends_at->copy()->addMonths((int) $second->plan->duration_months)))->toBeTrue()
        ->and($payment->period_starts_at->equalTo($bought->current_period_starts_at))->toBeTrue()
        ->and($payment->period_ends_at->equalTo($bought->current_period_ends_at))->toBeTrue()
        ->and(PromoCodeRedemption::query()->where('promo_code_id', $promo->getKey())->count())->toBe(1)
        ->and((int) $promo->fresh()->uses_count)->toBe(1)
        ->and(Subscription::query()->renewingWithProvider()->where('user_id', $user->getKey())->pluck('provider_subscription_id')->all())->toBe(['sub-first']);
});

it('cancels only the second provider subscription', function (): void {
    paidTwice();
    $held = subscriptionByKey('sub-second');

    Queue::assertPushed(CancelProviderSubscription::class, 1);
    Queue::assertPushed(CancelProviderSubscription::class, fn (CancelProviderSubscription $job): bool => $job->subscriptionId === (int) $held->getKey());

    (new CancelProviderSubscription((int) $held->getKey()))->handle(app(ProviderCancellationService::class));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/subscriptions/sub-second'));
    expect(Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE')->count())->toBe(1)
        ->and($held->fresh()->provider_cancel_confirmed_at)->not->toBeNull()
        ->and($held->fresh()->grantsAccess())->toBeFalse()
        ->and(subscriptionByKey('sub-first')->provider_cancel_requested_at)->toBeNull();
});

it('waits for the order when the second subscription arrives first and then cancels it', function (): void {
    [, , $first, $second] = offerOrders();
    deliverOrder($first, 'order-1');
    deliverSubscription($second, 'sub-second')->assertStatus(503);
    deliverOrder($second, 'order-2');
    deliverSubscription($second, 'sub-second')->assertOk()->assertJsonPath('result', 'duplicate_subscription_held');

    Queue::assertPushed(CancelProviderSubscription::class, 1);
    expect(subscriptionByKey('sub-second')->provider_cancel_requested_at)->not->toBeNull();
});

it('keeps the bought period behind a first subscription linked after both orders', function (): void {
    [, , $first, $second] = offerOrders();
    deliverOrder($first, 'order-1');
    deliverOrder($second, 'order-2');
    deliverSubscription($first, 'sub-first', 2)->assertOk();
    $renewing = subscriptionByKey('sub-first');
    $bought = boughtRow($second);

    expect($bought->current_period_starts_at->equalTo($renewing->current_period_ends_at))->toBeTrue()
        ->and(paymentOf($second)->period_starts_at->equalTo($renewing->current_period_ends_at))->toBeTrue();
});

it('adds nothing when the second order and subscription are delivered again', function (): void {
    [, , , $second] = paidTwice();
    $before = [Subscription::query()->count(), Payment::query()->count(), boughtRow($second)->current_period_ends_at->toDateTimeString()];

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($second, [], [], 'order-2'))->assertJsonPath('result', 'replayed');
    deliverSubscription($second, 'sub-second')->assertJsonPath('result', 'replayed');

    expect([Subscription::query()->count(), Payment::query()->count(), boughtRow($second)->current_period_ends_at->toDateTimeString()])->toBe($before);
});

it('changes neither period on a state event of the second subscription', function (string $event, array $attributes): void {
    [, , , $second] = paidTwice();
    $snapshot = fn (): array => [
        boughtRow($second)->only(['status', 'current_period_starts_at', 'current_period_ends_at', 'ends_at', 'auto_renew']),
        subscriptionByKey('sub-first')->only(['status', 'current_period_ends_at', 'ends_at', 'auto_renew']),
    ];
    $before = $snapshot();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent($event, 'sub-second', [
        ...$attributes,
        'updated_at' => now()->addMinute()->toIso8601ZuluString(),
    ]))->assertOk()->assertJsonPath('result', 'held_subscription_synced');

    expect($snapshot())->toEqual($before)
        ->and(subscriptionByKey('sub-second')->grantsAccess())->toBeFalse();
})->with([
    'updated' => ['subscription_updated', ['status' => 'active', 'renews_at' => '2031-01-01T00:00:00Z']],
    'cancelled' => ['subscription_cancelled', ['status' => 'cancelled', 'ends_at' => '2031-01-01T00:00:00Z']],
    'expired' => ['subscription_expired', ['status' => 'expired', 'ends_at' => '2020-01-01T00:00:00Z']],
]);

it('ignores a failed payment of the second subscription', function (): void {
    paidTwice();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent('subscription_payment_failed', 'sub-second'))
        ->assertOk()->assertJsonPath('result', 'held_subscription');

    expect(subscriptionByKey('sub-second')->grantsAccess())->toBeFalse();
});

it('records a charge of the second subscription with an error event and grants nothing', function (): void {
    [, , $first, $second] = paidTwice();
    $ends = [boughtRow($second)->current_period_ends_at->toDateTimeString(), subscriptionByKey('sub-first')->current_period_ends_at->toDateTimeString()];

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent('subscription_payment_success', 'sub-second', [
        'total' => (int) $first->amount_minor,
        'identifier' => 'INV-second',
    ]))->assertOk()->assertJsonPath('result', 'duplicate_charge_recorded');

    $charge = Payment::query()->where('external_transaction_id', 'INV-second')->firstOrFail();
    $event = PaymentEvent::query()->where('event', PaymentEvent::DUPLICATE_SUBSCRIPTION_CHARGED)->sole();

    expect($charge->status)->toBe(PaymentStatus::Paid)
        ->and($charge->subscription_id)->toBeNull()
        ->and($event->severity)->toBe(PaymentEvent::SEVERITY_ERROR)
        ->and($event->payment_id)->toBe($charge->getKey())
        ->and([boughtRow($second)->current_period_ends_at->toDateTimeString(), subscriptionByKey('sub-first')->current_period_ends_at->toDateTimeString()])->toBe($ends);
});

it('moves the bought period and its payment behind a renewed first subscription', function (int $daysLater): void {
    [, , , $second] = paidTwice();
    $renewing = subscriptionByKey('sub-first');
    $this->travel($daysLater)->days();
    $renewsAt = $renewing->current_period_ends_at->copy()->addMonth();

    LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $renewing, $renewsAt);
    $bought = boughtRow($second);
    $payment = paymentOf($second);

    expect($bought->current_period_starts_at->equalTo($renewsAt))->toBeTrue()
        ->and($bought->current_period_ends_at->equalTo($renewsAt->copy()->addSeconds($payment->period_starts_at->diffInSeconds($payment->period_ends_at))))->toBeTrue()
        ->and($payment->period_starts_at->equalTo($renewsAt))->toBeTrue()
        ->and($payment->period_ends_at->equalTo($bought->current_period_ends_at))->toBeTrue();
})->with(['before the old end' => 5, 'after the old end passed' => 32]);

it('removes only the second period when the second payment is refunded', function (): void {
    [, , $first, $second] = paidTwice();
    $renewing = subscriptionByKey('sub-first');
    $end = $renewing->current_period_ends_at->toDateTimeString();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent('order_refunded', 'order-2', (int) $second->amount_minor, (int) $second->amount_minor))
        ->assertOk()->assertJsonPath('result', 'refund_recorded');

    expect(paymentOf($second)->status)->toBe(PaymentStatus::Refunded)
        ->and(paymentOf($first)->status)->toBe(PaymentStatus::Paid)
        ->and(boughtRow($second)->grantsAccess())->toBeFalse()
        ->and($renewing->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($renewing->fresh()->current_period_ends_at->toDateTimeString())->toBe($end)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::REFUND_PERIOD_UNRESOLVED)->count())->toBe(0);
});

it('keeps the cancellation fields of a provider row through a renewal charge', function (): void {
    [, , $first] = offerOrders();
    deliverOrder($first, 'order-1');
    deliverSubscription($first, 'sub-first')->assertOk();
    $row = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, subscriptionByKey('sub-first'));
    $at = now()->subHour()->startOfSecond();
    $row->forceFill([
        'cancel_at_period_end' => true,
        'cancel_requested_at' => $at,
        'cancelled_at' => $at,
        'auto_renew' => false,
        'provider_cancel_requested_at' => $at,
        'provider_cancel_confirmed_at' => $at,
    ])->save();
    $fields = ['cancel_at_period_end', 'cancel_requested_at', 'cancelled_at', 'provider_cancel_requested_at', 'provider_cancel_confirmed_at'];
    $before = $row->fresh()->only($fields);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent('subscription_payment_success', 'sub-first', [
        'total' => (int) $first->amount_minor,
        'identifier' => 'INV-late',
    ]))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    expect($row->fresh()->only($fields))->toEqual($before);
});
