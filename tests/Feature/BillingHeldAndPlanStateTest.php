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
use Illuminate\Support\Str;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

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

it('returns the row to the plan held before when the refunded one has no running payment', function (bool $renewed, string $expected): void {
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
        ->and($row->fresh()->plan_id)->toBe(planId($expected))
        ->and(PaymentEvent::query()->where('event', PaymentEvent::REFUND_PERIOD_UNRESOLVED)->count())->toBe(0);
})->with(['purchase only' => [false, 'plus'], 'after a renewal' => [true, 'premium']]);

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

it('does not enable renewal when a held first charge settles for a banned or closed owner', function (Closure $close): void {
    $user = stateBuyer();
    $card = PaymentMethod::query()->create(['user_id' => $user->getKey(), 'provider' => 'click_card', 'card_token' => 'TOK-HELD', 'card_number_masked' => '**** **** **** 1234', 'card_type' => 'uzcard', 'status' => PaymentMethod::STATUS_ACTIVE, 'verified_at' => now()]);
    $this->fakeClick(clickAnswer(987654, 2), clickAnswer(987654, 2), chargeStatus: 1);
    $held = app(CheckoutService::class)->chargeWithToken($user->fresh(), 'premium', $card, null, true, renewalAcceptedVia: 'checkbox')['intent'];
    expect(data_get($held->metadata, 'charge_pending'))->toBeTrue();
    $close($user, $held);
    $this->travel(30)->minutes();

    $swept = app(CheckoutService::class)->reconcilePendingCardCharges();

    $row = Subscription::query()->findOrFail($held->fresh()->subscription_id);
    expect($swept)->toBe(['paid' => 1, 'failed' => 0, 'pending' => 0])
        ->and((bool) $row->auto_renew)->toBeFalse()
        ->and($row->payment_method_id)->toBeNull()
        ->and($row->renewal_amount_minor)->toBeNull();

    $this->travelTo($row->current_period_ends_at->copy()->subHours(6));
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(1);
})->with([
    'banned before Click confirms' => [fn (User $user, PaymentIntent $held) => $user->forceFill(['is_ban' => true])->save()],
    'closed after the callback activated it' => [function (User $user, PaymentIntent $held): void {
        app(CheckoutService::class)->confirmPaid($held->fresh(), '987654', ['provider' => 'click_card']);
        $user->delete();
    }],
]);

it('takes back only the unused time of refunded automatic renewals when the plan changes', function (int $days, Closure $arrange, Closure $expectedEnd, Closure $expectedPaymentEnd): void {
    $user = stateBuyer();
    $first = statePay($user, 'premium');
    $renewal = statePay($user, 'premium', ['renewal_origin' => true, 'renewal_subscription_id' => $first->subscription_id]);
    $renewal->forceFill(['status' => PaymentStatus::Refunded, 'refunded_at' => now()])->save();
    $this->travel($days)->days();
    $row = Subscription::query()->findOrFail($first->subscription_id);
    $arrange($renewal->fresh(), $row);
    $end = $row->fresh()->current_period_ends_at;
    $paymentEnd = $renewal->fresh()->period_ends_at;

    statePay($user, 'plus');

    expect($row->fresh()->current_period_ends_at->toDateTimeString())->toBe($expectedEnd($end, $renewal)->toDateTimeString())
        ->and($renewal->fresh()->period_ends_at->toDateTimeString())->toBe($expectedPaymentEnd($paymentEnd)->toDateTimeString());
})->with([
    'a running renewal loses only what is left of it' => [
        100,
        fn (Payment $renewal, Subscription $row) => grantDays($row),
        fn ($end, Payment $renewal) => $end->copy()->subSeconds($renewal->period_ends_at->getTimestamp() - now()->getTimestamp())->addMonth(),
        fn ($paymentEnd) => now(),
    ],
    'a payment the buyer made keeps its time' => [
        0,
        fn (Payment $renewal, Subscription $row) => $renewal->intent->forceFill(['metadata' => array_diff_key((array) $renewal->intent->metadata, ['renewal_origin' => true])])->save(),
        fn ($end, Payment $renewal) => $end->copy()->addMonth(),
        fn ($paymentEnd) => $paymentEnd,
    ],
    'a renewal with no stored start keeps its time' => [
        0,
        fn (Payment $renewal, Subscription $row) => $renewal->forceFill(['period_starts_at' => null])->save(),
        fn ($end, Payment $renewal) => $end->copy()->addMonth(),
        fn ($paymentEnd) => $paymentEnd,
    ],
    'a renewal still paid keeps its time' => [
        0,
        fn (Payment $renewal, Subscription $row) => $renewal->forceFill(['status' => PaymentStatus::Paid])->save(),
        fn ($end, Payment $renewal) => $end->copy()->addMonth(),
        fn ($paymentEnd) => $paymentEnd,
    ],
    'a renewal already over is left as it was' => [
        0,
        fn (Payment $renewal, Subscription $row) => $renewal->forceFill(['period_starts_at' => now()->subMonths(2), 'period_ends_at' => now()->subMonth()])->save(),
        fn ($end, Payment $renewal) => $end->copy()->addMonth(),
        fn ($paymentEnd) => $paymentEnd,
    ],
    'more refunded than left never reaches into the past' => [
        0,
        fn (Payment $renewal, Subscription $row) => $row->forceFill(['current_period_ends_at' => now()->addDay(), 'ends_at' => now()->addDay()])->save(),
        fn ($end, Payment $renewal) => now()->addMonth(),
        fn ($paymentEnd) => now(),
    ],
]);

it('moves the plan back after a refund only when no running payment of it remains', function (Closure $arrange, string $expected): void {
    $user = stateBuyer();
    $kept = statePay($user, 'premium');
    $refunded = statePay($user, 'premium');
    $other = statePay($user, 'premium');
    $row = Subscription::query()->findOrFail($refunded->subscription_id);
    $other->forceFill(['plan_id' => planId('plus'), 'period_starts_at' => now(), 'period_ends_at' => now()->addYear()])->save();
    $arrange($kept->fresh());
    grantDays($row->fresh());

    stateRefund($refunded);

    expect($row->fresh()->grantsAccess())->toBeTrue()
        ->and($row->fresh()->plan_id)->toBe(planId($expected));
})->with([
    'another payment of the plan is running' => [fn (Payment $kept) => null, 'premium'],
    'its other payment has run out' => [fn (Payment $kept) => $kept->forceFill(['period_starts_at' => now()->subMonths(4), 'period_ends_at' => now()->subMonth()])->save(), 'plus'],
    'its other payment was refunded' => [fn (Payment $kept) => $kept->forceFill(['status' => PaymentStatus::Refunded, 'refunded_at' => now()])->save(), 'plus'],
]);

it('leaves renewal and later periods alone when the refunded period is already over', function (): void {
    $user = stateBuyer();
    $first = statePay($user, 'premium');
    $second = statePay($user, 'premium');
    $row = Subscription::query()->findOrFail($first->subscription_id);
    $card = PaymentMethod::query()->create(['user_id' => $user->getKey(), 'provider' => 'click_card', 'card_token' => 'TOK-OVER', 'card_number_masked' => '**** 1234', 'card_type' => 'uzcard', 'status' => PaymentMethod::STATUS_ACTIVE, 'verified_at' => now()]);
    $row->forceFill(['auto_renew' => true, 'payment_method_id' => $card->getKey(), 'renewal_amount_minor' => 100])->save();
    $this->travelTo($first->period_ends_at->copy()->addDay());
    $end = $row->fresh()->current_period_ends_at;

    stateRefund($first);

    expect($first->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and((bool) $row->fresh()->auto_renew)->toBeTrue()
        ->and($row->fresh()->payment_method_id)->toBe($card->getKey())
        ->and($row->fresh()->renewal_amount_minor)->toBe(100)
        ->and($row->fresh()->current_period_ends_at->equalTo($end))->toBeTrue()
        ->and($second->fresh()->period_ends_at->equalTo($second->period_ends_at))->toBeTrue();
});

function stateHeldRow(User $user, string $plan, int $days = 30, array $row = [], ?string $bought = 'lemon_squeezy', array $intent = [], string $paid = 'paid'): Subscription
{
    $subscription = Subscription::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'plan_id' => planId($plan),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addDays($days),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addDays($days),
    ], $row));

    if ($bought !== null) {
        $provider = PaymentProvider::query()->where('code', $bought)->firstOrFail();
        $attributes = ['user_id' => $user->getKey(), 'plan_id' => planId($plan), 'provider_id' => $provider->getKey(), 'amount_minor' => 100, 'currency' => 'UZS'];
        $order = PaymentIntent::query()->create($attributes + ['public_id' => (string) Str::ulid(), 'status' => 'paid', 'metadata' => $intent, 'subscription_id' => $subscription->getKey()]);
        Payment::query()->create($attributes + ['public_id' => (string) Str::ulid(), 'payment_intent_id' => $order->getKey(), 'subscription_id' => $subscription->getKey(), 'status' => $paid]);
    }

    return $subscription;
}

it('names a second renewing subscription only for a row that would really renew beside it', function (Closure $held, bool $counted): void {
    $user = stateBuyer();
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'plus');
    $row = $held($user);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-second', []);

    expect(PaymentEvent::query()->where('event', PaymentEvent::SECOND_RENEWING_SUBSCRIPTION)->get()
        ->map(fn (PaymentEvent $event) => (int) data_get($event->context, 'other_subscription_id'))->all())
        ->toBe($counted ? [$row->getKey()] : []);
})->with([
    'bought at the provider, link pending' => [fn (User $user) => stateHeldRow($user, 'vip'), true],
    'its paid period is over' => [fn (User $user) => stateHeldRow($user, 'vip', -1), false],
    'its purchase was refunded' => [fn (User $user) => stateHeldRow($user, 'vip', paid: 'refunded'), false],
    'bought on another rail' => [fn (User $user) => stateHeldRow($user, 'vip', bought: 'click'), false],
    'only a renewal charge stands on it' => [fn (User $user) => stateHeldRow($user, 'vip', intent: ['renewal_origin' => true]), false],
    'the provider renews it' => [fn (User $user) => stateHeldRow($user, 'vip', row: ['provider_subscription_id' => 'sub-live', 'auto_renew' => true], bought: null), true],
    'the provider has cancelled its renewal' => [fn (User $user) => stateHeldRow($user, 'vip', row: ['provider_subscription_id' => 'sub-ending', 'auto_renew' => true, 'cancel_at_period_end' => true]), false],
    'a team seat' => [fn (User $user) => stateHeldRow($user, 'vip', row: ['provider_subscription_id' => 'sub-seat', 'auto_renew' => true, 'organization_subscription_id' => OrganizationTestSupport::licence(OrganizationTestSupport::organization())->getKey()]), false],
]);

it('prefers the renewing row of the same plan when another plan renews too', function (): void {
    $user = stateBuyer();
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'plus');
    $same = stateHeldRow($user, 'plus', row: ['provider_subscription_id' => 'sub-same', 'auto_renew' => true], bought: null);
    stateHeldRow($user, 'vip', row: ['provider_subscription_id' => 'sub-other', 'auto_renew' => true], bought: null);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-same-plan', []);

    $added = Subscription::query()->findOrFail($intent->fresh()->subscription_id);
    expect(PaymentEvent::query()->where('event', PaymentEvent::SECOND_RENEWING_SUBSCRIPTION)->count())->toBe(0)
        ->and($added->getKey())->not->toBe($same->getKey())
        ->and($added->current_period_starts_at->equalTo($same->current_period_ends_at))->toBeTrue();
});

it('queues a purchase behind a cancelled provider row only while that row still covers the account', function (Closure $held, ?int $startsInDays): void {
    $user = stateBuyer();
    $held($user);
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $intent = app(CheckoutService::class)->createProviderOriginIntent($user, $plus, 'click', (int) $plus->price_minor, currency: 'UZS');

    app(CheckoutService::class)->confirmPaid($intent, 'ext-behind-cover', []);

    $added = Subscription::query()->findOrFail($intent->fresh()->subscription_id);
    expect($added->current_period_starts_at->toDateTimeString())->toBe(now()->addDays($startsInDays ?? 0)->toDateTimeString())
        ->and($added->current_period_ends_at->toDateTimeString())->toBe(now()->addDays($startsInDays ?? 0)->addMonth()->toDateTimeString());
})->with([
    'cancelled and still paid for' => [fn (User $user) => stateHeldRow($user, 'vip', 20, ['provider_subscription_id' => 'sub-c', 'cancel_at_period_end' => true], null), 20],
    'the later of two covers' => [function (User $user): void {
        stateHeldRow($user, 'vip', 40, ['provider_subscription_id' => 'sub-long', 'cancel_at_period_end' => true], null);
        stateHeldRow($user, 'vip', 20, ['provider_subscription_id' => 'sub-short', 'cancel_at_period_end' => true], null);
    }, 40],
    'still renewing' => [fn (User $user) => stateHeldRow($user, 'vip', 20, ['provider_subscription_id' => 'sub-r', 'auto_renew' => true], null), null],
    'already over' => [fn (User $user) => stateHeldRow($user, 'vip', -1, ['provider_subscription_id' => 'sub-o', 'cancel_at_period_end' => true], null), null],
    'a team seat' => [fn (User $user) => stateHeldRow($user, 'vip', 20, ['provider_subscription_id' => 'sub-t', 'cancel_at_period_end' => true, 'organization_subscription_id' => OrganizationTestSupport::licence(OrganizationTestSupport::organization())->getKey()], null), null],
]);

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

it('stores on a newly held row whether its own payload was already cancelled', function (string $status, bool $ended): void {
    $user = stateBuyer();
    $intent = LemonSqueezyTestSupport::startCheckout($user);
    lsOrder($this, $intent, 'order-a');
    Subscription::query()->findOrFail($intent->fresh()->subscription_id)->forceFill(['status' => SubscriptionStatus::Refunded->value])->save();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-held', ['status' => $status]))
        ->assertOk()
        ->assertJsonPath('result', 'subscription_refunded');

    expect((bool) byKey('sub-held')->cancel_at_period_end)->toBe($ended);
})->with(['cancelled' => ['cancelled', true], 'active' => ['active', false]]);

it('falls back to the plan of the running payment that ends last', function (string $earlier, string $later): void {
    $user = stateBuyer();
    $first = statePay($user, 'premium');
    $second = statePay($user, 'premium');
    $refunded = statePay($user, 'premium');
    $row = Subscription::query()->findOrFail($refunded->subscription_id);
    $first->forceFill(['plan_id' => planId($later), 'period_starts_at' => now(), 'period_ends_at' => now()->addYear()])->save();
    $second->forceFill(['plan_id' => planId($earlier), 'period_starts_at' => now(), 'period_ends_at' => now()->addMonths(2)])->save();
    grantDays($row->fresh());

    stateRefund($refunded);

    expect($row->fresh()->plan_id)->toBe(planId($later));
})->with([['vip', 'plus'], ['plus', 'vip']]);
