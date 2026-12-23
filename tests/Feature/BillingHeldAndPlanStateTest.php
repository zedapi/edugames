<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\CancelProviderSubscription;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->bootQueueScenario();
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    Http::fake(['api.lemonsqueezy.com/*' => Http::response(['data' => ['attributes' => ['status' => 'active']]], 500)]);
    config(['broadcasting.default' => 'null', 'edugames.payments.click.merchant_id' => 'merchant-1']);
    PaymentProvider::query()->updateOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);
});

function stateBuyer(): User
{
    return User::factory()->create(['email_verified_at' => now()]);
}

function statePay(User $user, string $plan, array $metadata = []): Payment
{
    $intent = app(CheckoutService::class)->createIntent($user->fresh(), $plan, 'click', null)['intent']->fresh();
    $intent->forceFill(['metadata' => array_merge((array) $intent->metadata, $metadata)])->save();
    app(CheckoutService::class)->confirmPaid($intent, 'charge-'.$intent->public_id, []);

    return Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();
}

function stateRefund(Payment $payment): void
{
    app(RefundService::class)->recordProviderInitiatedRefund($payment->fresh(), (int) $payment->amount_minor, 'state-refund-'.$payment->getKey(), 'Refunded.', 'state-key-'.$payment->getKey());
}

function planId(string $code): int
{
    return (int) Plan::query()->where('code', $code)->value('id');
}

function grantDays(Subscription $row): void
{
    $end = $row->current_period_ends_at->copy()->addDays(10);
    $row->forceFill(['current_period_ends_at' => $end, 'ends_at' => $end])->save();
}

it('drops the unused time of a refunded renewal when the plan changes', function (): void {
    $user = stateBuyer();
    $first = statePay($user, 'premium');
    $renewal = statePay($user, 'premium', ['renewal_origin' => true, 'renewal_subscription_id' => $first->subscription_id]);
    $renewal->forceFill(['status' => PaymentStatus::Refunded, 'refunded_at' => now()])->save();

    statePay($user, 'plus');
    $row = Subscription::query()->findOrFail($first->subscription_id);

    expect($row->current_period_ends_at->equalTo($first->period_ends_at->copy()->addMonth()))->toBeTrue()
        ->and($renewal->fresh()->period_ends_at->equalTo(now()))->toBeTrue();
});

it('returns the row to the plan held before when the refunded one has no running payment', function (bool $renewed): void {
    $user = stateBuyer();
    statePay($user, 'plus');
    $premium = statePay($user, 'premium');
    $row = Subscription::query()->findOrFail($premium->subscription_id);
    $again = $renewed
        ? statePay($user, 'premium', ['renewal_origin' => true, 'renewal_subscription_id' => $row->getKey()])
        : null;

    grantDays($row->fresh());
    stateRefund($premium);

    if ($again !== null) {
        expect($row->fresh()->plan_id)->toBe(planId('premium'));
        grantDays($row->fresh());
        stateRefund($again);
        $again->forceFill(['status' => PaymentStatus::Refunded, 'refunded_at' => now()])->save();
    }

    expect($row->fresh()->grantsAccess())->toBeTrue()
        ->and($row->fresh()->plan_id)->toBe($again === null ? planId('plus') : $row->fresh()->plan_id)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::REFUND_PERIOD_UNRESOLVED)->count())->toBe(0);
})->with(['purchase only' => false, 'after a renewal' => true]);

it('walks past the renewal to the plan the purchase replaced', function (): void {
    $user = stateBuyer();
    statePay($user, 'plus');
    $premium = statePay($user, 'premium');
    $row = Subscription::query()->findOrFail($premium->subscription_id);
    $renewal = statePay($user, 'premium', ['renewal_origin' => true, 'renewal_subscription_id' => $row->getKey()]);
    $premium->forceFill(['status' => PaymentStatus::Refunded, 'refunded_at' => now()])->save();
    grantDays($row->fresh());
    $method = new ReflectionMethod(RefundService::class, 'removeRefundedTime');

    DB::transaction(fn () => $method->invoke(app(RefundService::class), $row->fresh(), $renewal->fresh(), Plan::query()->where('code', 'free')->first(), 'refund'));

    expect($row->fresh()->plan_id)->toBe(planId('plus'));
});

it('returns the row to free when the plan held before was the free one', function (): void {
    $user = stateBuyer();
    $plus = statePay($user, 'plus');
    $row = Subscription::query()->findOrFail($plus->subscription_id);
    $plus->intent->forceFill(['metadata' => array_merge((array) $plus->intent->metadata, ['previous_plan_id' => planId('free')])])->save();
    grantDays($row);

    stateRefund($plus);

    expect($row->fresh()->plan_id)->toBe(planId('free'))
        ->and($row->fresh()->statusValue())->toBe(SubscriptionStatus::Refunded->value);
});

it('keeps the plan without an event when an older payment of it has no stored period', function (): void {
    $user = stateBuyer();
    $first = statePay($user, 'premium');
    $second = statePay($user, 'premium');
    $first->forceFill(['period_starts_at' => null, 'period_ends_at' => null])->save();

    stateRefund($second);

    expect(Subscription::query()->findOrFail($first->subscription_id)->plan_id)->toBe(planId('premium'))
        ->and(PaymentEvent::query()->where('event', PaymentEvent::REFUND_PERIOD_UNRESOLVED)->count())->toBe(0);
});

it('does not switch renewal back on when a held renewal charge fails', function (): void {
    $user = stateBuyer();
    $this->fakeClick(clickAnswer(987654, 1), clickAnswer(987654, 1), chargeStatus: 1);
    [$card, $intent] = $this->processingRenewal($user);
    $card->fresh()->forceFill(['auto_renew' => false])->save();
    $this->fakeClick(clickAnswer(987654, -1), clickAnswer(987654, -1));
    $this->travel(40)->minutes();

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('failed')
        ->and((bool) $card->fresh()->auto_renew)->toBeFalse();
});

it('does not enable renewal when a held first charge settles for a banned owner', function (): void {
    $user = stateBuyer();
    $card = PaymentMethod::query()->create(['user_id' => $user->getKey(), 'provider' => 'click_card', 'card_token' => 'TOK-HELD', 'card_number_masked' => '**** **** **** 1234', 'card_type' => 'uzcard', 'status' => PaymentMethod::STATUS_ACTIVE, 'verified_at' => now()]);
    $this->fakeClick(clickAnswer(987654, 2), clickAnswer(987654, 2), chargeStatus: 1);
    $held = app(CheckoutService::class)->chargeWithToken($user->fresh(), 'premium', $card, null, true, renewalAcceptedVia: 'checkbox')['intent'];
    expect(data_get($held->metadata, 'charge_pending'))->toBeTrue();
    $user->forceFill(['is_ban' => true])->save();
    $this->travel(30)->minutes();

    app(CheckoutService::class)->reconcilePendingCardCharges();

    $row = Subscription::query()->findOrFail($held->fresh()->subscription_id);
    expect((bool) $row->auto_renew)->toBeFalse()
        ->and($row->payment_method_id)->toBeNull();
});

function lsOrder(object $test, PaymentIntent $intent, string $order): void
{
    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::orderCreated($intent, [], [], $order))->assertOk();
}

function lsSubscription(object $test, PaymentIntent $intent, string $id): object
{
    return LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::subscriptionCreated($intent, $id))->assertOk();
}

function byKey(string $id): ?Subscription
{
    return Subscription::query()->where('provider_subscription_id', $id)->first();
}

it('adds the period of a second order for the same plan and cancels its subscription', function (string $sequence): void {
    $user = stateBuyer();
    $first = LemonSqueezyTestSupport::startCheckout($user);
    $second = LemonSqueezyTestSupport::startCheckout($user);
    expect($second->getKey())->not->toBe($first->getKey());

    foreach (explode(',', $sequence) as $step) {
        $intent = str_ends_with($step, '1') ? $first : $second;
        str_starts_with($step, 'order')
            ? lsOrder($this, $intent, 'order-'.$intent->getKey())
            : lsSubscription($this, $intent, 'sub-'.substr($step, -1));
    }

    $months = (int) Plan::query()->where('code', 'premium')->value('duration_months');
    $payments = Payment::query()->where('user_id', $user->getKey())->orderBy('id')->get();
    $added = Subscription::query()->findOrFail($payments[1]->subscription_id);

    expect($payments[1]->subscription_id)->not->toBe($payments[0]->subscription_id)
        ->and($added->current_period_starts_at->equalTo(byKey('sub-1')->current_period_ends_at))->toBeTrue()
        ->and($added->current_period_ends_at->equalTo($added->current_period_starts_at->copy()->addMonths($months)))->toBeTrue()
        ->and(byKey('sub-2')->grantsAccess())->toBeFalse()
        ->and(byKey('sub-2')->provider_cancel_requested_at)->not->toBeNull()
        ->and(byKey('sub-1')->renewsWithProvider())->toBeTrue();
})->with(['order1,sub1,order2,sub2', 'order1,order2,sub1,sub2']);

it('writes one event naming both payments for a second renewing subscription on another plan', function (): void {
    $user = stateBuyer();
    $first = LemonSqueezyTestSupport::startCheckout($user);
    $second = LemonSqueezyTestSupport::startCheckout($user, 'vip');
    lsOrder($this, $first, 'order-a');
    lsSubscription($this, $first, 'sub-1');
    expect(PaymentEvent::query()->where('event', PaymentEvent::SECOND_RENEWING_SUBSCRIPTION)->count())->toBe(0);

    lsOrder($this, $second, 'order-b');

    $payments = Payment::query()->where('user_id', $user->getKey())->orderBy('id')->pluck('id');
    $event = PaymentEvent::query()->where('event', PaymentEvent::SECOND_RENEWING_SUBSCRIPTION)->sole();
    expect($event->severity)->toBe(PaymentEvent::SEVERITY_ERROR)
        ->and((int) $event->payment_id)->toBe((int) $payments[1])
        ->and((int) data_get($event->context, 'other_payment_id'))->toBe((int) $payments[0]);
});

it('holds and cancels a subscription a refusal would leave renewing', function (string $refusal): void {
    $user = stateBuyer();
    $intent = LemonSqueezyTestSupport::startCheckout($user);
    lsOrder($this, $intent, 'order-a');
    $row = Subscription::query()->findOrFail($intent->fresh()->subscription_id);

    if ($refusal === 'subscription_already_linked') {
        lsSubscription($this, $intent, 'sub-1');
        LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-b'))->assertOk();
        expect(PaymentEvent::query()->where('event', PaymentEvent::ORDER_UNMATCHED)->where('external_id', 'ORD-order-b')->count())->toBe(1);
    } elseif ($refusal === 'subscription_returned_to_free') {
        $row->forceFill(['plan_id' => planId('free')])->save();
    } else {
        $row->forceFill(['status' => SubscriptionStatus::Refunded->value])->save();
    }

    $before = $row->fresh()->toArray();

    lsSubscription($this, $intent, 'sub-2')->assertJsonPath('result', $refusal);
    lsSubscription($this, $intent, 'sub-2')->assertJsonPath('result', $refusal);

    expect(byKey('sub-2')->getKey())->not->toBe($row->getKey())
        ->and(byKey('sub-2')->grantsAccess())->toBeFalse()
        ->and(byKey('sub-2')->provider_cancel_requested_at)->not->toBeNull()
        ->and(Subscription::query()->where('provider_subscription_id', 'sub-2')->count())->toBe(1)
        ->and($row->fresh()->toArray())->toBe($before)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY)->where('context->reason', $refusal)->where('severity', PaymentEvent::SEVERITY_ERROR)->count())->toBe(1);
    Queue::assertPushed(CancelProviderSubscription::class);
})->with(['subscription_already_linked', 'subscription_returned_to_free', 'subscription_refunded']);
