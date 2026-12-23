<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\CancelProviderSubscription;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\PlanPriceCampaignHold;
use App\Models\PlanProviderPrice;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Profile\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    $this->providerAnswers = (object) ['status' => 500];
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => fn () => Http::response(
        ['data' => ['attributes' => ['status' => 'active', 'renews_at' => now()->addMonths(2)->toIso8601ZuluString()]]],
        $this->providerAnswers->status,
    )]);
    config([
        'broadcasting.default' => 'null',
        'edugames.payments.click.merchant_id' => 'merchant-1',
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.merchant_code' => 'paynet-merchant',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);

    foreach (['click', 'paynet'] as $code) {
        PaymentProvider::query()->updateOrCreate(['code' => $code], ['name' => ucfirst($code), 'is_active' => true]);
    }

    $this->openAdminPanel();
});

function edgeBuyer(): User
{
    return User::factory()->create(['email_verified_at' => now()]);
}

function edgeOrder(User $user, string $plan, string $provider = 'click'): PaymentIntent
{
    return app(CheckoutService::class)->createIntent($user, $plan, $provider, null)['intent']
        ->fresh(['payment', 'plan', 'provider', 'user']);
}

function edgePay(User $user, string $plan): Payment
{
    $intent = edgeOrder($user, $plan);
    app(CheckoutService::class)->confirmPaid($intent, 'charge-'.$intent->public_id, []);

    return Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();
}

function cancelledProviderPeriod(User $user, string $plan = 'premium'): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $plan)->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'ends_at' => now()->addMonth(),
        'provider_subscription_id' => 'sub-cover',
        'auto_renew' => false,
        'cancel_at_period_end' => true,
    ]);
}

function closeAccount(User $user, string $door): void
{
    $door === 'admin'
        ? app(AdminUserManagementService::class)->softDeleteByAdmin(auth('admin')->user(), $user)
        : app(AccountDeletionService::class)->delete($user);
}

it('requests cancellation when a banned or closed owner subscription is linked', function (string $state): void {
    $user = edgeBuyer();
    $intent = LemonSqueezyTestSupport::startCheckout($user);
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    $state === 'banned'
        ? $user->forceFill(['is_ban' => true])->save()
        : closeAccount($user, 'self');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent))->assertOk();

    $row = Subscription::query()->where('provider_subscription_id', 'sub-2001')->firstOrFail();
    expect($row->provider_cancel_requested_at)->not->toBeNull()
        ->and($intent->fresh()->status)->toBe('paid');
    Queue::assertPushed(CancelProviderSubscription::class, fn (CancelProviderSubscription $job): bool => $job->subscriptionId === (int) $row->getKey());
})->with(['banned', 'closed']);

it('queues the same or a lower plan behind a cancelled provider period and extends it on repeat', function (string $plan): void {
    $user = edgeBuyer();
    $cover = cancelledProviderPeriod($user);
    $months = (int) Plan::query()->where('code', $plan)->value('duration_months');

    $first = edgePay($user, $plan);
    $second = edgePay($user, $plan);
    $queued = Subscription::query()->findOrFail($first->subscription_id);
    $end = $cover->current_period_ends_at->copy();

    expect($second->subscription_id)->toBe($queued->getKey())
        ->and($queued->current_period_starts_at->equalTo($end))->toBeTrue()
        ->and($first->period_starts_at->equalTo($end))->toBeTrue()
        ->and($second->period_starts_at->equalTo($first->period_ends_at))->toBeTrue()
        ->and($queued->current_period_ends_at->equalTo($second->period_ends_at))->toBeTrue()
        ->and($second->period_ends_at->equalTo($end->copy()->addMonths($months)->addMonths($months)))->toBeTrue()
        ->and($cover->fresh()->current_period_ends_at->equalTo($end))->toBeTrue();
})->with(['premium', 'plus']);

it('starts a higher plan now and moves the queued period behind it', function (): void {
    $user = edgeBuyer();
    cancelledProviderPeriod($user);
    $lower = edgePay($user, 'plus');

    $higher = edgePay($user, 'vip');
    $row = Subscription::query()->findOrFail($higher->subscription_id);
    $queued = Subscription::query()->findOrFail($lower->subscription_id);

    expect($row->current_period_starts_at->equalTo(now()))->toBeTrue()
        ->and($queued->current_period_starts_at->equalTo($row->current_period_ends_at))->toBeTrue()
        ->and($lower->fresh()->period_starts_at->equalTo($row->current_period_ends_at))->toBeTrue()
        ->and($user->fresh()->activeSubscription->getKey())->toBe($row->getKey());
});

it('records a dispute event for the operator and leaves access alone', function (string $event): void {
    $user = edgeBuyer();
    $row = cancelledProviderPeriod($user);
    $before = $row->fresh()->toArray();

    LemonSqueezyTestSupport::post($this, [
        'meta' => ['event_name' => $event, 'test_mode' => false],
        'data' => ['type' => 'disputes', 'id' => 'dispute-1', 'attributes' => ['amount' => 5000, 'order_id' => 77]],
    ])->assertOk()->assertJsonPath('result', 'dispute_recorded');

    expect(PaymentEvent::query()->where('event', PaymentEvent::PAYMENT_DISPUTE)->sole()->severity)->toBe(PaymentEvent::SEVERITY_ERROR)
        ->and(WebhookEvent::query()->sole()->status)->toBe(WebhookEvent::STATUS_PROCESSED)
        ->and($row->fresh()->toArray())->toBe($before);
})->with(['dispute_created', 'dispute_resolved']);

it('settles an early subscription delivery from its stored row', function (): void {
    $user = edgeBuyer();
    $intent = LemonSqueezyTestSupport::startCheckout($user);
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent))->assertStatus(503);
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    $stored = WebhookEvent::query()->where('status', WebhookEvent::STATUS_RECEIVED)->sole();
    $count = WebhookEvent::query()->count();
    $this->travel(10)->minutes();

    $this->artisan('billing:settle-deferred-webhooks')->assertExitCode(0);

    expect($stored->fresh()->status)->toBe(WebhookEvent::STATUS_PROCESSED)
        ->and(WebhookEvent::query()->count())->toBe($count)
        ->and(Subscription::query()->where('provider_subscription_id', 'sub-2001')->exists())->toBeTrue();
});

function unresolvedRenewal(object $test): array
{
    $user = edgeBuyer();
    $intent = LemonSqueezyTestSupport::startCheckout($user);
    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-2001', ['renews_at' => now()->addDay()->toIso8601ZuluString()]))->assertOk();
    $test->travel(2)->days();
    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::invoiceEvent('subscription_payment_success', 'sub-2001', [
        'total' => (int) $intent->amount_minor,
        'identifier' => 'INV-late',
    ]))->assertStatus(503);

    return [
        WebhookEvent::query()->where('status', WebhookEvent::STATUS_RECEIVED)->sole(),
        Subscription::query()->where('provider_subscription_id', 'sub-2001')->firstOrFail(),
    ];
}

it('writes the renewed period read from the provider and closes the original row', function (): void {
    [$stored, $row] = unresolvedRenewal($this);
    $this->providerAnswers->status = 200;
    $this->travel(10)->minutes();

    $this->artisan('billing:settle-deferred-webhooks')->assertExitCode(0);

    expect($stored->fresh()->status)->toBe(WebhookEvent::STATUS_PROCESSED)
        ->and($row->fresh()->current_period_ends_at->greaterThan(now()->addMonth()))->toBeTrue()
        ->and(Payment::query()->where('external_transaction_id', 'INV-late')->count())->toBe(1);
});

it('stops after the attempt ceiling and alerts once', function (): void {
    [$stored] = unresolvedRenewal($this);
    $this->travel(10)->minutes();

    foreach (range(1, 38) as $ignored) {
        $this->artisan('billing:settle-deferred-webhooks')->assertExitCode(0);
    }

    expect((int) $stored->fresh()->retry_attempts)->toBe(36)
        ->and($stored->fresh()->status)->toBe(WebhookEvent::STATUS_RECEIVED)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_UNSETTLED)->count())->toBe(1);
});

it('alerts once on a delivery whose handler failed and processes nothing', function (): void {
    $provider = app(CheckoutService::class)->resolveProviderRow('lemon_squeezy');
    $row = WebhookEvent::query()->create([
        'provider_id' => $provider->getKey(),
        'external_event_id' => 'lemon_squeezy:order_created:failed',
        'status' => WebhookEvent::STATUS_RECEIVED,
        'payload' => ['meta' => ['event_name' => 'order_created']],
    ]);
    $this->travel(2)->hours();

    $this->artisan('billing:settle-deferred-webhooks')->assertExitCode(0);
    $this->artisan('billing:settle-deferred-webhooks')->assertExitCode(0);

    expect($row->fresh()->status)->toBe(WebhookEvent::STATUS_RECEIVED)
        ->and((int) $row->fresh()->retry_attempts)->toBe(0)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_UNSETTLED)->count())->toBe(1);
});

it('expires pending orders when an account closes', function (string $door): void {
    $user = edgeBuyer();
    $intent = edgeOrder($user, 'plus');

    closeAccount($user, $door);

    expect($intent->fresh()->status)->toBe('expired')
        ->and($intent->payment->fresh()->status)->toBe(PaymentStatus::Expired);
})->with(['self', 'admin']);

it('refuses Click Complete for a pending order whose account is closed', function (): void {
    $user = edgeBuyer();
    $intent = edgeOrder($user, 'plus');
    $user->delete();

    $this->clickCompletes($intent, 555)->assertOk()->assertJsonPath('error', -9);

    expect($intent->fresh()->status)->toBe('cancelled')
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(WebhookEvent::query()->where('status', WebhookEvent::STATUS_RECEIVED)->count())->toBe(0);
});

it('refuses Paynet Perform for a pending order whose account is closed', function (): void {
    $user = edgeBuyer();
    $intent = edgeOrder($user, 'plus', 'paynet');
    $user->delete();

    $this->withBasicAuth('paynet-user', 'paynet-pass')
        ->postJson('/payments/paynet/webhook', [
            'jsonrpc' => '2.0',
            'method' => 'PerformTransaction',
            'id' => 1,
            'params' => [
                'serviceId' => 'paynet-service',
                'transactionId' => '990300',
                'amount' => (int) $intent->amount_minor,
                'fields' => ['order_id' => $intent->public_id],
            ],
        ])->assertOk()->assertJsonPath('error.code', 302);

    expect($intent->payment->fresh()->status)->not->toBe(PaymentStatus::Paid);
});

it('records a charge taken for a closed account and cancels its subscription', function (): void {
    $user = edgeBuyer();
    $intent = LemonSqueezyTestSupport::startCheckout($user);
    closeAccount($user, 'self');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent))
        ->assertOk()->assertJsonPath('result', 'closed_account_subscription_held');

    $held = Subscription::query()->where('provider_subscription_id', 'sub-2001')->firstOrFail();
    expect($intent->fresh()->payment->status)->toBe(PaymentStatus::Paid)
        ->and($held->grantsAccess())->toBeFalse()
        ->and($held->provider_cancel_requested_at)->not->toBeNull()
        ->and(PaymentEvent::query()->where('event', PaymentEvent::CHARGE_FOR_CLOSED_ACCOUNT)->sole()->severity)->toBe(PaymentEvent::SEVERITY_ERROR)
        ->and(WebhookEvent::query()->where('status', WebhookEvent::STATUS_RECEIVED)->count())->toBe(0);
});

it('starts no campaign window on a rail the campaign does not price', function (): void {
    PlanPriceCampaign::query()->create(['plan_id' => Plan::query()->where('code', 'plus')->value('id'), 'name' => 'Window', 'amount_minor' => 1_900_000, 'is_active' => true]);
    $user = edgeBuyer();
    PlanProviderPrice::query()
        ->where('plan_id', Plan::query()->where('code', 'plus')->value('id'))
        ->where('provider_code', 'lemon_squeezy')
        ->firstOrFail()
        ->forceFill(['price_minor' => 6_000_000, 'currency' => 'UZS'])
        ->save();
    $this->actingAs($user)->postJson('/uz/checkout/hold', ['plan_code' => 'plus', 'payment_method' => 'lemon_squeezy'])->assertOk();

    expect(PlanPriceCampaignHold::query()->count())->toBe(0);
});

it('counts a campaign amount as published for as long as it still resolves a payment', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    PlanPriceCampaign::query()->create(['plan_id' => $plan->getKey(), 'name' => 'Ended', 'amount_minor' => 1_900_000, 'is_active' => true, 'ends_at' => now()->subDays(3)]);
    Plan::query()->toBase()->update(['updated_at' => now()->subDays(30)]);
    $intent = edgeOrder(edgeBuyer(), 'plus');
    $intent->payment->forceFill(['status' => 'paid', 'paid_at' => now(), 'amount_minor' => (int) $plan->price_minor - 1_900_000])->save();
    $intent->forceFill(['status' => 'paid', 'confirmed_at' => now()])->save();

    expect(app(BillingInvariantMonitor::class)->snapshot()['paid_payments_outside_published_prices'])->toBe(0);
});
