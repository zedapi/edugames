<?php

use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Billing\CheckoutService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->bootQueueScenario();
    config([
        'broadcasting.default' => 'null',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.checkout_url' => 'https://my.click.uz/services/pay',
        'edugames.payments.paynet.checkout_url' => 'https://paynet.uz/checkout',
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);
    activeLocalPaymentProviders();
    $this->payer = User::factory()->create(['email_verified_at' => now(), 'username' => 'local_payer']);
});

function providerPlanOf(User $user, array $attributes = []): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'lemon_squeezy',
        'provider_subscription_id' => 'sub-'.$user->getKey(),
        'auto_renew' => true,
        'cancel_at_period_end' => false,
        'starts_at' => now(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
        'ends_at' => now()->addMonth(),
        ...$attributes,
    ]);
}

function localOrder(User $user, string $providerCode, array $attributes = [], array $metadata = []): PaymentIntent
{
    $result = app(CheckoutService::class)->createIntent($user, 'premium', $providerCode === 'click_card' ? 'click' : $providerCode, null);
    $intent = $result['intent']->fresh();
    $intent->forceFill(['metadata' => array_merge((array) $intent->metadata, $metadata), ...$attributes])->save();

    if ($providerCode === 'click_card') {
        $cardRail = PaymentProvider::query()->where('code', 'click_card')->value('id');
        $intent->forceFill(['provider_id' => $cardRail])->save();
        $intent->payment->forceFill(['provider_id' => $cardRail])->save();
    }

    return $intent->fresh(['payment']);
}

function licenceOrder(User $owner, string $providerCode, array $attributes = []): PaymentIntent
{
    $licence = OrganizationTestSupport::licence(OrganizationTestSupport::organization($owner));
    $intent = localOrder(User::factory()->create(['email_verified_at' => now()]), $providerCode);
    $owned = ['user_id' => $owner->getKey(), 'organization_subscription_id' => $licence->getKey(), 'plan_id' => $licence->plan_id];
    $intent->payment->forceFill($owned)->save();
    $intent->forceFill([...$owned, ...$attributes])->save();

    return $intent->fresh(['payment']);
}

function paynetCall(string $method, array $params): TestResponse
{
    return test()->withBasicAuth('paynet-user', 'paynet-pass')->postJson('/payments/paynet/webhook', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => ['serviceId' => 'paynet-service', ...$params],
    ])->assertOk();
}

function clickCall(string $reference, int $amountMinor, int $clickTransId, ?int $prepareId = null): TestResponse
{
    $payload = [
        'click_trans_id' => $clickTransId,
        'service_id' => '12345',
        'click_paydoc_id' => $clickTransId + 1,
        'merchant_trans_id' => $reference,
        'amount' => Money::major($amountMinor),
        'action' => $prepareId === null ? 0 : 1,
        'error' => 0,
        'sign_time' => (string) now()->timestamp,
        ...($prepareId === null ? [] : ['merchant_prepare_id' => $prepareId]),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'secret-key', $prepareId !== null);

    return test()->postJson('/payments/click/webhook', $payload)->assertOk();
}

function premiumPriceMinor(): int
{
    return (int) Plan::query()->where('code', 'premium')->value('price_minor');
}

function besideRenewalEvents(): int
{
    return PaymentEvent::query()->where('event', 'billing.checkout.charge_beside_provider_renewal')->count();
}

it('answers a Paynet lookup as unknown while the payer\'s subscription renews by itself', function (string $status, string $by): void {
    $order = localOrder($this->payer, 'paynet');
    providerPlanOf($this->payer, ['status' => $status]);

    paynetCall('GetInformation', ['fields' => $by === 'username' ? ['username' => 'local_payer'] : ['account' => $order->public_id]])
        ->assertJsonPath('error.code', 302);

    expect(WebhookEvent::query()->sole()->status)->toBe('ignored')
        ->and(PaymentEvent::query()->count())->toBe(0);
})->with(['active', 'trialing', 'past_due'])->with(['username', 'order']);

it('answers a Paynet lookup for a payer whose subscription does not renew', function (?array $attributes): void {
    if ($attributes !== null) {
        providerPlanOf($this->payer, $attributes);
    }

    providerPlanOf(User::factory()->create());

    paynetCall('GetInformation', ['fields' => ['username' => 'local_payer']])
        ->assertJsonPath('error', null)
        ->assertJsonPath('result.status', '0');
})->with([
    'no provider subscription' => [null],
    'already ending' => [['auto_renew' => false, 'cancel_at_period_end' => true]],
    'expired' => [['status' => 'expired']],
]);

it('answers a Paynet lookup only while a licence order is open on that rail', function (string $case, bool $answered): void {
    providerPlanOf($this->payer);
    match ($case) {
        'open licence order' => licenceOrder($this->payer, 'paynet'),
        'closed licence order' => licenceOrder($this->payer, 'paynet', ['status' => 'cancelled']),
        'licence order on another rail' => licenceOrder($this->payer, 'click'),
        'licence order of another owner' => licenceOrder(User::factory()->create(), 'paynet'),
    };

    $response = paynetCall('GetInformation', ['fields' => ['username' => 'local_payer']]);

    expect($response->json('error.code'))->toBe($answered ? null : 302);
})->with([
    ['open licence order', true],
    ['closed licence order', false],
    ['licence order on another rail', false],
    ['licence order of another owner', false],
]);

it('refuses a personal Paynet order beside a renewing subscription', function (): void {
    localOrder($this->payer, 'paynet');
    providerPlanOf($this->payer);

    paynetCall('GetInformation', ['fields' => ['username' => 'local_payer']])->assertJsonPath('error.code', 302);
});

it('refuses a Click prepare while the payer\'s subscription renews by itself', function (string $by): void {
    $reference = $by === 'username' ? 'local_payer' : localOrder($this->payer, 'click')->public_id;
    providerPlanOf($this->payer);

    clickCall($reference, premiumPriceMinor(), 700001)->assertJsonPath('error', -9);

    expect(PaymentTransaction::query()->count())->toBe(0)
        ->and(WebhookEvent::query()->sole()->status)->toBe('ignored')
        ->and(PaymentEvent::query()->count())->toBe(0);
})->with(['username', 'order']);

it('prepares a Click payment the renewal rule does not cover', function (string $case): void {
    $order = match ($case) {
        'ending subscription', 'no provider subscription' => localOrder($this->payer, 'click'),
        'licence order' => licenceOrder($this->payer, 'click'),
        'scheduled card renewal' => localOrder($this->payer, 'click_card', [], ['renewal_origin' => true]),
        'card charge already sent' => localOrder($this->payer, 'click_card', [], ['charge_attempted_at' => now()->toIso8601String()]),
        'card charge being processed' => localOrder($this->payer, 'click_card', [], ['charge_pending' => true]),
    };

    if ($case !== 'no provider subscription') {
        providerPlanOf($this->payer, $case === 'ending subscription' ? ['auto_renew' => false, 'cancel_at_period_end' => true] : []);
    }

    clickCall($order->public_id, (int) $order->amount_minor, 700002)->assertJsonPath('error', 0);

    expect(PaymentTransaction::query()->sole()->status)->toBe('prepared');
})->with(['ending subscription', 'no provider subscription', 'licence order', 'scheduled card renewal', 'card charge already sent', 'card charge being processed']);

it('keeps the "already paid" answer of a settled Click order', function (): void {
    $order = localOrder($this->payer, 'click', ['status' => 'paid']);
    $order->payment->forceFill(['status' => 'paid'])->save();
    providerPlanOf($this->payer);

    clickCall($order->public_id, (int) $order->amount_minor, 700003)->assertJsonPath('error', -4);
});

it('grants a prepared Click payment that completes beside a new renewal and records it once', function (): void {
    $order = localOrder($this->payer, 'click');
    $prepareId = (int) clickCall($order->public_id, (int) $order->amount_minor, 700004)->assertJsonPath('error', 0)->json('merchant_prepare_id');
    $renewing = providerPlanOf($this->payer);

    clickCall($order->public_id, (int) $order->amount_minor, 700004, $prepareId)->assertJsonPath('error', 0);
    clickCall($order->public_id, (int) $order->amount_minor, 700004, $prepareId);

    $event = PaymentEvent::query()->where('event', 'billing.checkout.charge_beside_provider_renewal')->sole();
    expect($order->fresh()->status)->toBe('paid')
        ->and($order->fresh()->subscription_id)->not->toBeNull()
        ->and($event->severity)->toBe('error')
        ->and((int) $event->payment_id)->toBe((int) $order->payment->getKey())
        ->and((int) $event->subscription_id)->toBe((int) $renewing->getKey())
        ->and((int) $event->user_id)->toBe((int) $this->payer->getKey())
        ->and((int) $event->amount_minor)->toBe((int) $order->amount_minor)
        ->and($event->external_id)->toBe('700004');
});

it('grants a Paynet payment performed beside a renewal and records it once', function (): void {
    providerPlanOf($this->payer);
    $perform = fn (): TestResponse => paynetCall('PerformTransaction', [
        'transactionId' => '7600001',
        'amount' => premiumPriceMinor(),
        'fields' => ['username' => 'local_payer'],
    ]);

    $payment = Payment::query()->whereKey($perform()->assertJsonPath('error', null)->json('result.providerTrnId'))->sole();
    $perform();

    expect($payment->status->value)->toBe('paid')
        ->and($payment->subscription_id)->not->toBeNull()
        ->and(besideRenewalEvents())->toBe(1);
});

it('records nothing for a payment without a renewing subscription beside it', function (): void {
    providerPlanOf($this->payer, ['auto_renew' => false, 'cancel_at_period_end' => true]);

    paynetCall('PerformTransaction', ['transactionId' => '7600002', 'amount' => premiumPriceMinor(), 'fields' => ['username' => 'local_payer']])
        ->assertJsonPath('error', null);

    expect(Payment::query()->where('status', 'paid')->count())->toBe(1)
        ->and(besideRenewalEvents())->toBe(0);
});

it('records nothing for a licence payment of somebody whose subscription renews', function (): void {
    $order = licenceOrder($this->payer, 'paynet');
    providerPlanOf($this->payer);

    app(CheckoutService::class)->confirmPaid($order, '7600003', []);

    expect($order->fresh()->status)->toBe('paid')
        ->and(besideRenewalEvents())->toBe(0);
});

it('records nothing for the provider\'s own order', function (): void {
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    $order = LemonSqueezyTestSupport::startCheckout($this->payer);
    providerPlanOf($this->payer);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($order))->assertOk();

    expect($order->fresh()->status)->toBe('paid')
        ->and(besideRenewalEvents())->toBe(0);
});

it('tells a returning buyer to turn the renewal off instead of calling the order expired', function (bool $providerPaymentRecorded): void {
    $order = localOrder($this->payer, 'click');
    $this->travel(1)->minutes();
    providerPlanOf($this->payer);

    if ($providerPaymentRecorded) {
        localOrderPayment($order);
    }

    $this->actingAs($this->payer)
        ->postJson('/uz/checkout/resume', ['intent' => $order->public_id])
        ->assertStatus(422)
        ->assertJsonPath('errors.intent.0.message', __('billing.errors.provider_subscription_active', ['link' => __('billing.history_title', [], 'uz')], 'uz'));
})->with(['no payment recorded' => [false], 'provider payment recorded' => [true]]);

function localOrderPayment(PaymentIntent $order): Payment
{
    $payment = $order->payment->replicate(['public_id', 'payment_intent_id']);
    $payment->forceFill(['public_id' => (string) Str::ulid(), 'status' => 'paid', 'paid_at' => now()])->save();

    return $payment;
}

it('keeps the other resume answers beside a renewing subscription', function (string $case, string $message): void {
    $order = localOrder($this->payer, 'click', $case === 'expired order' ? ['status' => 'expired'] : []);

    if ($case === 'charge opened') {
        clickCall($order->public_id, (int) $order->amount_minor, 700005)->assertJsonPath('error', 0);
    }

    providerPlanOf($this->payer);

    $this->actingAs($this->payer)
        ->postJson('/uz/checkout/resume', ['intent' => $order->public_id])
        ->assertStatus(422)
        ->assertJsonPath('errors.intent.0.message', __($message, [], 'uz'));
})->with([
    'expired order' => ['expired order', 'billing.errors.payment_session_expired'],
    'charge opened' => ['charge opened', 'billing.result.pending.message'],
]);

function orderPage(PaymentIntent $order, string $locale = 'uz'): TestResponse
{
    return test()->actingAs($order->user)
        ->get("/{$locale}/payments/return/click?intent={$order->public_id}")
        ->assertOk();
}

function orderPageMain(TestResponse $page): string
{
    return Str::betweenFirst((string) $page->getContent(), '<div class="dashboard-page">', '</section>');
}

function renewalSentence(string $locale): string
{
    return e(__('billing.errors.provider_subscription_active', ['link' => __('billing.history_title', [], $locale)], $locale));
}

it('asks on the result page to stop the renewal before an open order is paid', function (string $rail, string $locale, string $title): void {
    $order = localOrder($this->payer, $rail);
    providerPlanOf($this->payer);

    $main = orderPageMain(orderPage($order, $locale)->assertViewHas('state', 'renewing'));

    expect($main)
        ->toContain('<h1 class="dashboard-page-title">'.e($title).'</h1>')
        ->toContain('<p class="dashboard-page-subtitle">'.renewalSentence($locale).'</p>')
        ->toMatch('#<a href="[^"]*/'.$locale.'/payments\#auto" class="[^"]*bg-brand-500[^>]*>.*?</svg>\s*'.preg_quote(e(__('billing.history_title', [], $locale)), '#').'\s*</a>#s')
        ->not->toContain(e(__('billing.result.pending.title', [], $locale)))
        ->not->toContain(e(__('billing.result.pending.message', [], $locale)))
        ->not->toContain('/checkout/resume')
        ->not->toContain('/pricing')
        ->and($order->fresh()->status)->toBe('pending');
})->with(['click', 'paynet', 'click_card'])->with([
    'en' => ['en', 'Stop the automatic renewal first'],
    'uz' => ['uz', "Avval avtomatik uzaytirishni to'xtating"],
    'ru' => ['ru', 'Сначала остановите автопродление'],
    'de' => ['de', 'Beenden Sie zuerst die automatische Verlängerung'],
    'es' => ['es', 'Detenga primero la renovación automática'],
]);

it('makes the open order payable again on the result page once the renewal is off', function (): void {
    $order = localOrder($this->payer, 'click');
    $subscription = providerPlanOf($this->payer);
    orderPage($order)->assertViewHas('state', 'renewing')->assertViewHas('resumable', false);

    $subscription->forceFill(['auto_renew' => false, 'cancel_at_period_end' => true])->save();

    expect(orderPageMain(orderPage($order)->assertViewHas('state', 'pending')->assertViewHas('resumable', true)))
        ->toContain('/uz/checkout/resume')
        ->not->toContain(renewalSentence('uz'));
});

it('keeps an order pending beside a renewal while its money may be on the way', function (string $case): void {
    $order = localOrder($this->payer, $case === 'card charge sent' ? 'click_card' : 'click');

    match ($case) {
        'charge opened' => clickCall($order->public_id, (int) $order->amount_minor, 700020)->assertJsonPath('error', 0),
        'card charge sent' => $order->forceFill(['metadata' => [...(array) $order->metadata, 'charge_pending' => true]])->save(),
    };

    providerPlanOf($this->payer);

    expect(orderPageMain(orderPage($order)->assertViewHas('state', 'pending')))
        ->toContain(e(__('billing.result.pending.message', [], 'uz')))
        ->not->toContain(renewalSentence('uz'));
})->with(['charge opened', 'card charge sent']);

it('shows a settled or closed order beside a renewal as it is', function (string $status): void {
    $order = localOrder($this->payer, 'click', ['status' => $status]);
    providerPlanOf($this->payer);

    expect(orderPageMain(orderPage($order)->assertViewHas('state', $status)))->not->toContain(renewalSentence('uz'));
})->with(['paid', 'expired', 'cancelled', 'failed']);

it('shows a licence order beside a personal renewal as pending', function (): void {
    $order = licenceOrder($this->payer, 'click');
    providerPlanOf($this->payer);

    orderPage($order)->assertViewHas('state', 'pending');
});

it('gives the result page and the resume refusal the same answer after another payment', function (): void {
    $order = localOrder($this->payer, 'click');
    $this->travel(1)->minutes();
    $subscription = providerPlanOf($this->payer);
    localOrderPayment($order);

    orderPage($order)->assertViewHas('state', 'renewing');
    $this->from("/uz/payments/return/click?intent={$order->public_id}")->followingRedirects()
        ->post('/uz/checkout/resume', ['intent' => $order->public_id])
        ->assertOk()
        ->assertViewHas('state', 'renewing')
        ->assertSee(html_entity_decode(renewalSentence('uz'), ENT_QUOTES));

    $subscription->forceFill(['auto_renew' => false, 'cancel_at_period_end' => true])->save();

    orderPage($order)->assertViewHas('state', 'overtaken');
});
