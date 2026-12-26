<?php

use Illuminate\Support\Facades\Bus;
use App\Services\Billing\PaymentReceiptService;
use App\Jobs\SendPaymentReceiptEmailJob;
use App\Services\Profile\AccountDeletionService;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->bootQueueScenario();
    config([
        'edugames.payments.click.merchant_id' => 'merchant-1',
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.merchant_code' => 'paynet-merchant',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    foreach (['click', 'click_card', 'paynet'] as $code) {
        PaymentProvider::query()->updateOrCreate(['code' => $code], ['name' => $code, 'is_active' => true]);
    }
});

function creditOrder(User $user, string $planCode, string $provider = 'click'): PaymentIntent
{
    return app(CheckoutService::class)->createIntent($user->fresh(), $planCode, $provider, null)['intent']->fresh();
}

function settleOrder(PaymentIntent $intent): Payment
{
    app(CheckoutService::class)->confirmPaid($intent, 'charge-'.$intent->public_id, []);

    return Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();
}

function buyerWithPlus(): User
{
    $user = User::factory()->create(['username' => 'credit_buyer']);
    settleOrder(creditOrder($user, 'plus'));

    return $user;
}

function clickWebhook(PaymentIntent $intent, int $clickTransId, int $action, ?PaymentTransaction $prepared = null): TestResponse
{
    $payload = [
        'click_trans_id' => $clickTransId,
        'service_id' => '12345',
        'click_paydoc_id' => $clickTransId + 1,
        'merchant_trans_id' => (string) data_get($intent->metadata, 'merchant_reference'),
        'amount' => Money::major((int) $intent->amount_minor),
        'action' => $action,
        'error' => 0,
        'sign_time' => (string) now()->timestamp,
    ];

    if ($prepared !== null) {
        $payload['merchant_prepare_id'] = $prepared->getKey();
    }

    $payload['sign_string'] = signClickWebhook($payload, 'secret-key', $action === 1);

    return test()->postJson('/payments/click/webhook', $payload);
}

function preparedCharge(PaymentIntent $intent, int $clickTransId): PaymentTransaction
{
    return PaymentTransaction::query()->create([
        'payment_id' => $intent->payment->getKey(),
        'provider_id' => $intent->provider_id,
        'external_id' => (string) $clickTransId,
        'type' => 'charge',
        'status' => 'prepared',
        'amount_minor' => $intent->amount_minor,
        'payload' => ['merchant_trans_id' => data_get($intent->metadata, 'merchant_reference')],
    ]);
}

function creditOf(PaymentIntent $intent): int
{
    return (int) data_get($intent->metadata, 'proration_credit_minor');
}

function rowState(User $user): array
{
    $row = Subscription::query()->where('user_id', $user->getKey())->whereHas('plan', fn ($plan) => $plan->where('code', '!=', 'free'))->sole();

    return [(int) $row->plan_id, $row->current_period_ends_at->toDateTimeString()];
}

function savedCard(User $user): PaymentMethod
{
    return PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-CREDIT',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

function withheldEvents(): int
{
    return PaymentEvent::query()->where('event', PaymentEvent::UPGRADE_CREDIT_WITHHELD)->where('severity', PaymentEvent::SEVERITY_ERROR)->count();
}

it('records the credit basis on the order and grants a single upgrade', function (): void {
    $user = buyerWithPlus();
    $basis = Payment::query()->where('user_id', $user->getKey())->sole();
    $order = creditOrder($user, 'premium');

    expect(creditOf($order))->toBeGreaterThan(0)
        ->and((int) data_get($order->metadata, 'proration_basis_payment_id'))->toBe((int) $basis->getKey());

    clickWebhook($order, 5001, 1, preparedCharge($order, 5001))->assertJsonPath('error', 0);

    expect(rowState($user)[0])->toBe((int) $order->plan_id)
        ->and($order->fresh()->status)->toBe('paid');
});

it('refuses the second credited order at Click Complete once the first is paid', function (): void {
    $user = buyerWithPlus();
    $first = creditOrder($user, 'premium');
    $second = creditOrder($user, 'premium');
    expect(creditOf($second))->toBeGreaterThan(0);
    $prepared = preparedCharge($second, 5002);

    settleOrder($first);
    $state = rowState($user);

    clickWebhook($second, 5002, 1, $prepared)->assertJsonPath('error', -9);

    expect(rowState($user))->toBe($state)
        ->and($second->fresh()->status)->toBe('cancelled')
        ->and($second->payment->fresh()->status)->toBe(PaymentStatus::Cancelled);
});

it('refuses the stale order at Click Prepare without opening a transaction', function (): void {
    $user = buyerWithPlus();
    $first = creditOrder($user, 'premium');
    $second = creditOrder($user, 'premium');
    settleOrder($first);

    clickWebhook($second, 5003, 0)->assertJsonPath('error', -9);

    expect(PaymentTransaction::query()->where('external_id', '5003')->count())->toBe(0);
});

it('offers no way to continue an upgrade order whose credit no longer stands', function (): void {
    $user = User::factory()->create(['username' => 'credit_buyer']);
    settleOrder(creditOrder($user, 'plus'));
    $basis = settleOrder(creditOrder($user, 'plus'));
    $this->travel(1)->minutes();
    $order = creditOrder($user, 'premium', 'paynet');
    $result = '/en/payments/return/paynet?intent='.$order->public_id;
    $resume = route('checkout.resume', ['locale' => 'en']);

    $this->actingAs($user->fresh())->get($result)->assertOk()->assertSee($resume);

    $basis->forceFill(['status' => PaymentStatus::Refunded, 'refunded_at' => now()])->save();

    $this->get($result)->assertOk()->assertDontSee($resume);
    $this->postJson('/en/checkout/resume', ['intent' => $order->public_id])->assertStatus(422);
});

it('refuses the second credited order at Paynet Perform', function (): void {
    $user = buyerWithPlus();
    $first = creditOrder($user, 'premium', 'paynet');
    $second = creditOrder($user, 'premium', 'paynet');
    settleOrder($first);
    $state = rowState($user);

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'PerformTransaction',
            'params' => [
                'serviceId' => 'paynet-service',
                'transactionId' => '990200',
                'amount' => (int) $second->amount_minor,
                'fields' => ['username' => $user->username],
            ],
        ])
        ->assertJsonPath('error.code', 302);

    expect(rowState($user))->toBe($state)
        ->and($second->fresh()->status)->toBe('cancelled')
        ->and($second->payment->fresh()->status)->toBe(PaymentStatus::Cancelled);
});

it('never charges the saved card when the basis is replaced before the charge', function (): void {
    $user = buyerWithPlus();
    $card = savedCard($user);
    $first = creditOrder($user, 'premium');
    $paid = false;
    PaymentIntent::created(function () use (&$paid, $first): void {
        if (! $paid) {
            $paid = true;
            settleOrder($first);
        }
    });
    Http::fake();

    expect(fn () => app(CheckoutService::class)->chargeWithToken($user->fresh(), 'premium', $card, null, false))
        ->toThrow(ValidationException::class, __('billing.errors.amount_changed', ['amount' => Money::nonBreaking(Money::formatLocalized((int) Plan::query()->where('code', 'premium')->value('price_minor')))]));

    Http::assertNothingSent();
    expect($paid)->toBeTrue()
        ->and(PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->first()->status)->toBe('failed');
});

it('records a taken card charge and grants nothing when the basis moved during the charge', function (): void {
    $user = buyerWithPlus();
    $card = savedCard($user);
    $first = creditOrder($user, 'premium');
    $state = null;
    Http::fake(['*card_token/payment' => function () use ($first, $user, &$state) {
        settleOrder($first);
        $state = rowState($user);

        return Http::response(['payment_id' => 987654, 'payment_status' => 2, 'error_code' => 0, 'error_note' => 'Success']);
    }]);

    $result = app(CheckoutService::class)->chargeWithToken($user->fresh(), 'premium', $card, null, false);
    $payment = $result['intent']->payment->fresh();

    expect($payment->status)->toBe(PaymentStatus::Paid)
        ->and($payment->subscription_id)->toBeNull()
        ->and($payment->period_ends_at)->toBeNull()
        ->and(rowState($user))->toBe($state)
        ->and(withheldEvents())->toBe(1);
});

it('sends no activation receipt and claims no active plan for a withheld upgrade', function (): void {
    $user = buyerWithPlus();
    $card = savedCard($user);
    $first = creditOrder($user, 'premium');
    Http::fake(['*card_token/payment' => function () use ($first) {
        settleOrder($first);
        Bus::fake([SendPaymentReceiptEmailJob::class]);

        return Http::response(['payment_id' => 987654, 'payment_status' => 2, 'error_code' => 0, 'error_note' => 'Success']);
    }]);

    $payment = app(CheckoutService::class)->chargeWithToken($user->fresh(), 'premium', $card, null, false)['intent']->payment->fresh();
    $document = app(PaymentReceiptService::class)->data($payment, 'en');

    Bus::assertNotDispatched(SendPaymentReceiptEmailJob::class);
    expect($document['documentSubtitle'])->toBe(__('billing.receipt.activation_withheld', [], 'en'))
        ->and($document['receipt']['end_date'])->toBe('')
        ->and($document['security']['points'])->not->toContain(__('billing.receipt.note', [], 'en'));
});

it('tells the buyer of a withheld upgrade that the plan is not active', function (bool $withheld): void {
    $user = buyerWithPlus();
    $card = savedCard($user);
    $first = creditOrder($user, 'premium');
    Http::fake(['*card_token/payment' => function () use ($first, $withheld) {
        if ($withheld) {
            settleOrder($first);
        }

        return Http::response(['payment_id' => 987654, 'payment_status' => 2, 'error_code' => 0, 'error_note' => 'Success']);
    }]);
    $intent = app(CheckoutService::class)->chargeWithToken($user->fresh(), 'premium', $card, null, false)['intent'];
    $see = $withheld ? 'assertSee' : 'assertDontSee';
    $hide = $withheld ? 'assertDontSee' : 'assertSee';

    $this->actingAs($user->fresh());
    $this->get(route('payments.return', ['locale' => 'uz', 'provider' => 'click', 'intent' => $intent->public_id]))
        ->assertOk()
        ->{$see}(__('billing.result.withheld.message', [], 'uz'))
        ->{$hide}(__('billing.result.paid.message', [], 'uz'))
        ->{$hide}(__('billing.result.unlocked_title', [], 'uz'))
        ->assertSee(__('billing.receipt.download', [], 'uz'));
    $this->get('/uz/payments')->assertOk()->{$see}('data-activation-withheld', false);
})->with(['withheld' => true, 'granted' => false]);

it('treats a held card charge as taken and a normal held upgrade as granted', function (bool $replaced): void {
    $user = buyerWithPlus();
    $card = savedCard($user);
    $first = creditOrder($user, 'premium');
    $this->fakeClick(clickAnswer(987654, 2), clickAnswer(987654, 2), chargeStatus: 1);

    $held = app(CheckoutService::class)->chargeWithToken($user->fresh(), 'premium', $card, null, false)['intent'];
    expect(data_get($held->metadata, 'charge_pending'))->toBeTrue();

    if ($replaced) {
        settleOrder($first);
    }
    $state = rowState($user);

    $this->travelTo($this->now->copy()->addMinutes(30));
    app(CheckoutService::class)->reconcilePendingCardCharges();

    expect($held->fresh()->status)->toBe('paid')
        ->and($held->payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(withheldEvents())->toBe($replaced ? 1 : 0)
        ->and(rowState($user) === $state)->toBe($replaced);
})->with(['basis replaced' => true, 'basis unchanged' => false]);

it('records a held card charge taken for a closed account once and asks for a refund', function (): void {
    $user = buyerWithPlus();
    $card = savedCard($user);
    $this->fakeClick(clickAnswer(987654, 2), clickAnswer(987654, 2), chargeStatus: 1);
    $held = app(CheckoutService::class)->chargeWithToken($user->fresh(), 'premium', $card, null, false)['intent'];
    app(AccountDeletionService::class)->delete($user->fresh());
    expect($held->fresh()->status)->toBe('pending');
    $rows = Subscription::query()->where('user_id', $user->getKey())->count();

    $this->travelTo($this->now->copy()->addMinutes(30));
    app(CheckoutService::class)->reconcilePendingCardCharges();
    app(CheckoutService::class)->reconcilePendingCardCharges();

    expect($held->fresh()->status)->toBe('paid')
        ->and(data_get($held->fresh()->metadata, 'charge_pending'))->toBeFalse()
        ->and($held->payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($held->payment->fresh()->subscription_id)->toBeNull()
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe($rows)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::CHARGE_FOR_CLOSED_ACCOUNT)->count())->toBe(1)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::CARD_CHARGE_UNCONFIRMED)->count())->toBe(0);
});

it('refuses an order opened before its basis was refunded and credits nothing afterwards', function (): void {
    $user = User::factory()->create(['username' => 'credit_buyer']);
    settleOrder(creditOrder($user, 'plus'));
    $latest = settleOrder(creditOrder($user, 'plus'));
    $order = creditOrder($user, 'premium');
    $prepared = preparedCharge($order, 5004);
    expect(creditOf($order))->toBeGreaterThan(0);

    $latest->forceFill(['status' => PaymentStatus::Refunded, 'refunded_at' => now()])->save();
    $state = rowState($user);

    clickWebhook($order, 5004, 1, $prepared)->assertJsonPath('error', -9);
    $quote = app(CheckoutService::class)->quote(Plan::query()->where('code', 'premium')->firstOrFail(), $user->fresh(), null, 'click');

    expect(rowState($user))->toBe($state)
        ->and($quote['change_type'])->toBe('upgrade_uncredited')
        ->and($quote['proration_credit_minor'])->toBe(0);
});

it('credits nothing while the basis has an open refund', function (string $claim): void {
    $user = buyerWithPlus();
    $basis = Payment::query()->where('user_id', $user->getKey())->sole();
    $order = creditOrder($user, 'premium');

    $claim === 'request'
        ? RefundRequest::query()->create(['public_id' => (string) Illuminate\Support\Str::ulid(), 'payment_id' => $basis->getKey(), 'user_id' => $user->getKey(), 'status' => RefundRequest::STATUS_PENDING, 'reason' => 'Asked.'])
        : PaymentTransaction::query()->create(['payment_id' => $basis->getKey(), 'provider_id' => $basis->provider_id, 'type' => 'refund', 'status' => 'processing', 'amount_minor' => $basis->amount_minor]);

    $quote = app(CheckoutService::class)->quote(Plan::query()->where('code', 'premium')->firstOrFail(), $user->fresh(), null, 'click');

    expect($quote['proration_credit_minor'])->toBe(0)
        ->and($quote['change_type'])->toBe('upgrade_uncredited')
        ->and(fn () => settleOrder($order))->toThrow(App\Exceptions\Billing\UpgradeCreditChangedException::class);
})->with(['request', 'refund']);

it('refuses an unpaid credited order that names no basis', function (): void {
    $user = buyerWithPlus();
    $order = creditOrder($user, 'premium');
    $metadata = $order->metadata;
    unset($metadata['proration_basis_payment_id']);
    $order->forceFill(['metadata' => $metadata])->save();

    expect(fn () => settleOrder($order))->toThrow(App\Exceptions\Billing\UpgradeCreditChangedException::class);
});

it('puts no upgrade credit on a self-renewing rail even for a recurring offer', function (): void {
    $user = buyerWithPlus();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $quote = app(CheckoutService::class)->quote($premium, $user->fresh(), null, 'lemon_squeezy', false, true);

    expect($quote['proration_credit_minor'])->toBe(0)
        ->and($quote['proration_basis_payment_id'])->toBeNull();
});

it('records a charge the international rail already took instead of refusing it', function (): void {
    $user = buyerWithPlus();
    $first = creditOrder($user, 'premium');
    $second = creditOrder($user, 'premium');
    settleOrder($first);
    $state = rowState($user);
    $second->forceFill(['provider_id' => PaymentProvider::query()->firstOrCreate(['code' => 'lemon_squeezy'], ['name' => 'Lemon Squeezy'])->getKey()])->save();

    $payment = settleOrder($second);

    expect($payment->status)->toBe(PaymentStatus::Paid)
        ->and($payment->subscription_id)->toBeNull()
        ->and(rowState($user))->toBe($state)
        ->and(withheldEvents())->toBe(1);
});

it('does not refuse a held card charge when Click confirms it through the webhook', function (): void {
    $user = buyerWithPlus();
    $card = savedCard($user);
    $first = creditOrder($user, 'premium');
    $this->fakeClick(clickAnswer(987654, 2), clickAnswer(987654, 2), chargeStatus: 1);
    $held = app(CheckoutService::class)->chargeWithToken($user->fresh(), 'premium', $card, null, false)['intent']->fresh();
    settleOrder($first);
    $state = rowState($user);

    clickWebhook($held, 5005, 1, preparedCharge($held, 5005))->assertJsonPath('error', 0);

    expect($held->payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(rowState($user))->toBe($state)
        ->and(withheldEvents())->toBe(1);
});

it('sends a withheld confirmation one warning notice and no success notice, replay included', function (): void {
    $user = buyerWithPlus();
    $first = creditOrder($user, 'premium');
    $second = creditOrder($user, 'premium');
    settleOrder($first);
    $second->forceFill(['provider_id' => PaymentProvider::query()->firstOrCreate(['code' => 'lemon_squeezy'], ['name' => 'Lemon Squeezy'])->getKey()])->save();
    $recipient = fn () => App\Models\Notification::query()->whereIn('id', App\Models\NotificationRecipient::query()->where('user_id', $user->getKey())->select('notification_id'));
    $successes = $recipient()->where('message_key', 'like', 'notifications.billing.payment_success%')->count();

    settleOrder($second);
    settleOrder($second->fresh());

    $notice = $recipient()->where('message_key', 'notifications.billing.payment_withheld_message')->sole();

    expect($notice->type)->toBe('warning')
        ->and($notice->title)->toBe(__('notifications.billing.payment_withheld_title', [], $user->preferredLocale()))
        ->and($notice->message)->toContain($second->payment->fresh()->displayReference())
        ->and($recipient()->where('message_key', 'like', 'notifications.billing.payment_success%')->count())->toBe($successes);
});

it('words the withheld notices in the buyer\'s language', function (string $locale, string $pageTitle, string $pageMessage, string $noticeTitle, string $before, string $after): void {
    $user = buyerWithPlus();
    $user->forceFill(['locale' => $locale, 'email_verified_at' => now()])->save();
    $first = creditOrder($user, 'premium');
    $second = creditOrder($user, 'premium');
    settleOrder($first);
    $second->forceFill(['provider_id' => PaymentProvider::query()->firstOrCreate(['code' => 'lemon_squeezy'], ['name' => 'Lemon Squeezy'])->getKey()])->save();
    settleOrder($second);
    $payment = $second->payment->fresh();

    $notice = App\Models\Notification::query()->where('message_key', 'notifications.billing.payment_withheld_message')->sole();

    expect($notice->title)->toBe($noticeTitle)
        ->and($notice->message)->toBe($before.Money::fromMinor((int) $second->amount_minor, 'UZS').$after.$payment->displayReference().'</code>.');

    $this->actingAs($user->fresh())
        ->get(route('payments.return', ['locale' => $locale, 'provider' => 'click', 'intent' => $second->public_id]))
        ->assertOk()
        ->assertSee($pageTitle)
        ->assertSee($pageMessage);
})->with([
    'uz' => [
        'uz',
        "Bu to'lov tarifni yoqmadi",
        "To'lov qabul qilindi, lekin bu to'lov hech qanday tarifni yoqmadi. Yordam markaziga murojaat qiling.",
        "Bu to'lov hech qanday tarifni yoqmadi",
        "To'lovingiz (",
        " so'm) qabul qilindi, lekin u hech qanday tarifni yoqmadi. Yordam markaziga murojaat qiling. To'lov ID: <code>",
    ],
    'ru' => [
        'ru',
        'Этот платёж не активировал тариф',
        'Платёж получен, но этот платёж не активировал тариф. Обратитесь в поддержку.',
        'Этот платёж не активировал тариф',
        'Ваш платёж ',
        ' сум получен, но он не активировал тариф. Обратитесь в поддержку. ID платежа: <code>',
    ],
]);
