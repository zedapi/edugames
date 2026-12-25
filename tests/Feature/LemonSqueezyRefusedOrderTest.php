<?php

use App\Jobs\CancelProviderSubscription;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\Webhooks\LemonSqueezyWebhookService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    Queue::fake();
});

function refusedOrderAttributes(PaymentIntent $intent, string $refusal): array
{
    return match ($refusal) {
        'variant_mismatch' => ['first_order_item' => ['variant_id' => 999999]],
        'currency_mismatch' => ['currency' => 'USD'],
        'amount_mismatch' => ['total' => (int) $intent->amount_minor + 100000],
        default => [],
    };
}

function deliverRefusedOrder(PaymentIntent $intent, string $refusal, string $orderId = '7001'): TestResponse
{
    return LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::orderCreated($intent, refusedOrderAttributes($intent, $refusal), [], $orderId))
        ->assertOk()
        ->assertJsonPath('result', $refusal);
}

function deliverCreatedFor(PaymentIntent $intent, string $key, array $attributes = ['order_id' => 7001]): TestResponse
{
    return LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::subscriptionCreated($intent, $key, $attributes));
}

function createdAttributes(string $refusal): array
{
    return ['order_id' => 7001, ...($refusal === 'variant_mismatch' ? ['variant_id' => 999999] : [])];
}

function expectHeldAndCancelled(string $key): void
{
    $row = Subscription::query()->where('provider_subscription_id', $key)->sole();

    expect($row->cancellation_reason)->toBe('provider_unlinked_subscription')
        ->and($row->grantsAccess())->toBeFalse()
        ->and($row->provider_cancel_requested_at)->not->toBeNull();
    Queue::assertPushed(CancelProviderSubscription::class, fn (CancelProviderSubscription $job): bool => $job->subscriptionId === (int) $row->getKey());
}

function refusedOrderIntent(): PaymentIntent
{
    return LemonSqueezyTestSupport::startCheckout(User::factory()->create(['email_verified_at' => now()]));
}

it('holds and cancels the subscription of a refused order that arrives after it', function (string $refusal): void {
    $intent = refusedOrderIntent();
    deliverRefusedOrder($intent, $refusal);

    deliverCreatedFor($intent, 'sub-refused', createdAttributes($refusal))
        ->assertOk()
        ->assertJsonPath('result', 'refused_order_subscription_held');

    expectHeldAndCancelled('sub-refused');
    expect($intent->fresh()->status)->toBe('pending')
        ->and($intent->fresh()->subscription_id)->toBeNull();
})->with(['variant_mismatch', 'currency_mismatch', 'amount_mismatch']);

it('holds and cancels the subscription of a refused order that arrived before it', function (string $refusal): void {
    $intent = refusedOrderIntent();

    deliverCreatedFor($intent, 'sub-refused', createdAttributes($refusal))->assertStatus(503);
    expect(Subscription::query()->where('provider_subscription_id', 'sub-refused')->exists())->toBeFalse();

    deliverRefusedOrder($intent, $refusal);
    $this->travel(6)->minutes();
    app(LemonSqueezyWebhookService::class)->settleDeferredEvents();

    expectHeldAndCancelled('sub-refused');
})->with(['variant_mismatch', 'currency_mismatch', 'amount_mismatch']);

it('links the subscription of an accepted order beside a refused one of the same checkout', function (): void {
    $intent = refusedOrderIntent();
    deliverRefusedOrder($intent, 'amount_mismatch');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], '7002'))->assertJsonPath('result', 'activated');

    deliverCreatedFor($intent, 'sub-refused')->assertJsonPath('result', 'refused_order_subscription_held');
    deliverCreatedFor($intent, 'sub-good', ['order_id' => 7002])->assertJsonPath('result', 'subscription_linked');

    expectHeldAndCancelled('sub-refused');
    expect(Subscription::query()->where('provider_subscription_id', 'sub-good')->sole())
        ->provider_cancel_requested_at->toBeNull()
        ->and(Subscription::query()->where('provider_subscription_id', 'sub-good')->sole()->renewsWithProvider())->toBeTrue();
});

it('reads a subscription without an order id by whether its checkout was paid', function (bool $paid, string $result): void {
    $intent = refusedOrderIntent();
    deliverRefusedOrder($intent, 'amount_mismatch');

    if ($paid) {
        LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], '7002'))->assertJsonPath('result', 'activated');
    }

    deliverCreatedFor($intent, 'sub-unnamed', [])->assertJsonPath('result', $result);
})->with([[false, 'refused_order_subscription_held'], [true, 'subscription_linked']]);

it('links the subscription of an order that is accepted when it is sent again', function (): void {
    $intent = refusedOrderIntent();
    deliverRefusedOrder($intent, 'amount_mismatch');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], '7001'))->assertJsonPath('result', 'activated');

    deliverCreatedFor($intent, 'sub-resent')->assertJsonPath('result', 'subscription_linked');
});

function refusalEvent(string $reason): PaymentEvent
{
    return PaymentEvent::query()->where('event', 'lemon_squeezy.webhook_refused')->get()
        ->sole(fn (PaymentEvent $event): bool => data_get($event->context, 'reason') === $reason);
}

it('records a paid order refused for its variant, currency or amount as an error naming the checkout', function (string $refusal): void {
    $intent = refusedOrderIntent();

    deliverRefusedOrder($intent, $refusal);

    expect(refusalEvent($refusal))
        ->severity->toBe('error')
        ->payment_intent_id->toBe($intent->getKey());
})->with(['variant_mismatch', 'currency_mismatch', 'amount_mismatch']);

it('records no refusal for an unpaid order naming another variant', function (): void {
    $intent = refusedOrderIntent();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, ['status' => 'pending', ...refusedOrderAttributes($intent, 'variant_mismatch')], [], '7001'))
        ->assertOk()->assertJsonPath('result', 'order_not_paid');

    expect(PaymentEvent::query()->where('severity', 'error')->count())->toBe(0);
});

it('refuses a subscription naming another variant than its accepted order', function (): void {
    $intent = refusedOrderIntent();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], '7001'))->assertJsonPath('result', 'activated');

    deliverCreatedFor($intent, 'sub-other', ['order_id' => 7001, 'variant_id' => 999999])
        ->assertOk()
        ->assertJsonPath('result', 'variant_mismatch');

    expect(Subscription::query()->where('provider_subscription_id', 'sub-other')->exists())->toBeFalse()
        ->and(refusalEvent('variant_mismatch'))
        ->severity->toBe('error')
        ->payment_intent_id->toBe($intent->getKey());
});
