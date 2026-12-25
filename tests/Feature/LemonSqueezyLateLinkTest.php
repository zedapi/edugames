<?php

use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Billing\Webhooks\LemonSqueezyWebhookService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo('2026-05-01 10:00:00');
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

function lateLinkIntent(): PaymentIntent
{
    return LemonSqueezyTestSupport::startCheckout(User::factory()->create(['email_verified_at' => now()]));
}

function lateLinkProviderHolds(array $attributes, int $status = 200): void
{
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => Http::response(['data' => ['attributes' => $attributes]], $status)]);
}

function lateLinkStateReads(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'GET' && str_contains($request->url(), '/subscriptions/'))->count();
}

function deliverRefusedState(string $key = 'sub-late'): void
{
    LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::subscriptionEvent('subscription_cancelled', $key, [
        'status' => 'cancelled',
        'ends_at' => '2026-06-01T05:00:00Z',
        'updated_at' => '2026-05-01T05:02:00Z',
    ]))->assertOk()->assertJsonPath('result', 'subscription_unmatched');
}

function deliverLateCreated(PaymentIntent $intent): Illuminate\Testing\TestResponse
{
    return LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-late', [
        'status' => 'active',
        'renews_at' => '2026-06-01T05:00:00Z',
        'ends_at' => null,
        'updated_at' => '2026-05-01T05:00:00Z',
    ]));
}

function lateLinkRow(): Subscription
{
    return Subscription::query()->where('provider_subscription_id', 'sub-late')->sole();
}

const LATE_CANCELLED = ['status' => 'cancelled', 'renews_at' => null, 'ends_at' => '2026-06-01T05:00:00Z', 'updated_at' => '2026-05-01T05:02:00Z'];

it('applies the provider\'s current state when a late creation follows a refused state event', function (): void {
    lateLinkProviderHolds(LATE_CANCELLED);
    $intent = lateLinkIntent();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    deliverRefusedState();

    deliverLateCreated($intent)->assertOk()->assertJsonPath('result', 'subscription_linked');

    expect(lateLinkStateReads())->toBe(1)
        ->and(lateLinkRow()->renewsWithProvider())->toBeFalse()
        ->and(lateLinkRow()->cancel_at_period_end)->toBeTrue()
        ->and(lateLinkRow()->grantsAccess())->toBeTrue()
        ->and(lateLinkRow()->ends_at->toDateTimeString())->toBe('2026-06-01 10:00:00')
        ->and(WebhookEvent::query()->where('external_event_id', 'lemon_squeezy:subscription_created:sub-late')->sole()->status)->toBe('processed');
});

it('applies the provider\'s current state when a deferred creation is settled after a refused state event', function (): void {
    lateLinkProviderHolds(['status' => 'expired', 'ends_at' => '2026-05-01T05:03:00Z', 'updated_at' => '2026-05-01T05:03:00Z']);
    $intent = lateLinkIntent();
    deliverLateCreated($intent)->assertStatus(503);
    deliverRefusedState();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $this->travel(6)->minutes();
    app(LemonSqueezyWebhookService::class)->settleDeferredEvents();

    expect(lateLinkStateReads())->toBe(1)
        ->and(lateLinkRow()->statusValue())->toBe('expired')
        ->and(lateLinkRow()->grantsAccess())->toBeFalse();
});

it('asks for no state when no earlier state event of that subscription was refused', function (): void {
    lateLinkProviderHolds(LATE_CANCELLED);
    $intent = lateLinkIntent();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    deliverRefusedState('sub-later');

    deliverLateCreated($intent)->assertOk()->assertJsonPath('result', 'subscription_linked');

    expect(lateLinkStateReads())->toBe(0)
        ->and(lateLinkRow()->renewsWithProvider())->toBeTrue();
});

it('keeps the created state and reports it when the provider does not answer', function (): void {
    lateLinkProviderHolds([], 503);
    $intent = lateLinkIntent();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    deliverRefusedState();

    deliverLateCreated($intent)->assertOk()->assertJsonPath('result', 'subscription_linked');

    expect(lateLinkRow()->renewsWithProvider())->toBeTrue()
        ->and(PaymentEvent::query()->where('event', 'lemon_squeezy.provider_state_unordered')->sole())
        ->severity->toBe('error')
        ->subscription_id->toBe(lateLinkRow()->getKey())
        ->context->toMatchArray(['reason' => 'state_unread_after_refusal']);
});

it('reads the provider\'s state outside the transaction that links the row', function (): void {
    $levels = [];
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return Http::response(['data' => ['attributes' => LATE_CANCELLED]]);
    }]);
    $intent = lateLinkIntent();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    deliverRefusedState();
    $outside = DB::transactionLevel();

    deliverLateCreated($intent)->assertOk();

    expect($levels)->toBe([$outside]);
});
