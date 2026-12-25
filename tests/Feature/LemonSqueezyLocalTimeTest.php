<?php

use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\Webhooks\LemonSqueezyWebhookService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

const LOCAL_TIME_EVENT = 'billing.lemon_squeezy.local_time_overwritten';

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo('2026-05-01 10:00:00');
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    Queue::fake();
});

function localTimeRow(User $user, string $plan, array $row = []): Subscription
{
    $subscription = new Subscription;
    $subscription->forceFill([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $plan)->value('id'),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => '2026-04-21 10:00:00',
        'ends_at' => '2026-07-30 15:00:00',
        'current_period_starts_at' => '2026-04-21 10:00:00',
        'current_period_ends_at' => '2026-07-30 15:00:00',
        ...$row,
    ])->save();

    return $subscription;
}

function localTimeCheckout(User $user, string $plan = 'premium'): PaymentIntent
{
    return LemonSqueezyTestSupport::startCheckout($user, $plan);
}

function localTimeOrder(PaymentIntent $intent, string $order = '7001', string $result = 'activated', array $attributes = []): void
{
    LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::orderCreated($intent, $attributes, [], $order))
        ->assertOk()->assertJsonPath('result', $result);
}

function localTimeCreated(PaymentIntent $intent, string $key = 'sub-local'): Illuminate\Testing\TestResponse
{
    return LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::subscriptionCreated($intent, $key, [
        'status' => 'active',
        'renews_at' => '2026-06-01T05:00:00Z',
        'ends_at' => null,
    ]));
}

function localTimeEvents(): Illuminate\Support\Collection
{
    return PaymentEvent::query()->where('event', LOCAL_TIME_EVENT)->get();
}

it('reports the local time a provider purchase overwrites, once, in either order of its events', function (string $plan, array $row, bool $orderFirst): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = localTimeCheckout($user);
    $local = localTimeRow($user, $plan, $row);

    if ($orderFirst) {
        localTimeOrder($intent);
        localTimeCreated($intent)->assertOk()->assertJsonPath('result', 'subscription_linked');
    } else {
        localTimeCreated($intent)->assertStatus(503);
        localTimeOrder($intent);
        $this->travel(6)->minutes();
        app(LemonSqueezyWebhookService::class)->settleDeferredEvents();
    }

    localTimeOrder($intent, result: 'replayed');
    localTimeCreated($intent)->assertOk()->assertJsonPath('result', 'replayed');

    $event = localTimeEvents()->sole();
    $stored = $local->fresh();

    expect($event->severity)->toBe('error')
        ->and((int) $event->subscription_id)->toBe($local->getKey())
        ->and((int) $event->payment_id)->toBe((int) $intent->fresh()->payment->getKey())
        ->and($event->context)->toEqual([
            'subscription_id' => $local->getKey(),
            'plan_code' => $plan,
            'source' => $row['source'] ?? 'admin',
            'period_starts_at' => '2026-04-21T10:00:00+05:00',
            'period_ends_at' => '2026-07-30T15:00:00+05:00',
            'days_left' => 90,
        ])
        ->and($stored->provider_subscription_id)->toBe('sub-local')
        ->and($stored->plan->code)->toBe('premium')
        ->and($stored->ends_at->toDateTimeString())->toBe('2026-06-01 10:00:00');
})->with([
    'a paid period' => ['plus', ['source' => 'payment']],
    'a gift' => ['gift', []],
    'a row without stored period dates' => ['vip', ['current_period_starts_at' => null, 'current_period_ends_at' => null]],
])->with(['order first' => [true], 'subscription first' => [false]]);

it('reports nothing when the purchase overwrites no local time', function (Closure $arrange): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = localTimeCheckout($user);
    $arrange($user);

    localTimeOrder($intent);
    localTimeCreated($intent)->assertOk();

    expect(localTimeEvents())->toHaveCount(0);
})->with([
    'no row at all' => [fn (User $user) => null],
    'a period ending at this moment' => [fn (User $user) => localTimeRow($user, 'plus', ['ends_at' => now(), 'current_period_ends_at' => now()])],
    'the free plan' => [fn (User $user) => localTimeRow($user, 'free')],
    'an organisation seat' => [fn (User $user) => localTimeRow($user, 'team', ['organization_subscription_id' => OrganizationTestSupport::licence(OrganizationTestSupport::organization())->getKey()])],
]);

it('reports nothing for a row that waits for its own provider link', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $first = localTimeCheckout($user);
    $second = localTimeCheckout($user, 'vip');
    localTimeOrder($first);

    localTimeOrder($second, '7002');

    expect($second->fresh()->subscription_id)->toBe($first->fresh()->subscription_id)
        ->and(localTimeEvents())->toHaveCount(0);
});

it('reports nothing for the added period of a second order of the same plan', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    [$first, $second, $third] = [localTimeCheckout($user), localTimeCheckout($user), localTimeCheckout($user, 'vip')];
    localTimeOrder($first);
    localTimeCreated($first, 'sub-first')->assertJsonPath('result', 'subscription_linked');
    localTimeOrder($second, '7002');
    localTimeCreated($second, 'sub-second')->assertJsonPath('result', 'duplicate_subscription_held');
    Subscription::query()->where('provider_subscription_id', 'sub-first')->update(['status' => 'expired']);
    $this->travelTo('2026-06-10 10:00:00');

    localTimeOrder($third, '7003');

    expect($third->fresh()->subscription_id)->toBe($second->fresh()->subscription_id)
        ->and(localTimeEvents())->toHaveCount(0);
});

it('reports nothing for a held or a refused order', function (bool $held): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = localTimeCheckout($user);
    $local = localTimeRow($user, 'plus');

    if ($held) {
        LemonSqueezyTestSupport::linkProviderSubscription(localTimeRow($user, 'premium', ['source' => 'payment']), 'sub-renewing');
        localTimeOrder($intent);
        localTimeCreated($intent)->assertJsonPath('result', 'duplicate_subscription_held');
    } else {
        localTimeOrder($intent, result: 'amount_mismatch', attributes: ['total' => (int) $intent->amount_minor + 100000]);
        localTimeCreated($intent)->assertJsonPath('result', 'refused_order_subscription_held');
    }

    expect(localTimeEvents())->toHaveCount(0)
        ->and($local->fresh()->plan->code)->toBe('plus')
        ->and($local->fresh()->ends_at->toDateTimeString())->toBe('2026-07-30 15:00:00');
})->with(['held' => [true], 'refused' => [false]]);

it('reports nothing for a provider renewal or a purchase on a local rail', function (bool $renewal): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    if ($renewal) {
        $row = LemonSqueezyTestSupport::linkProviderSubscription(localTimeRow($user, 'premium', ['source' => 'payment']), 'sub-renewed');
        LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $row);
        LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent('subscription_payment_success', 'sub-renewed', ['total' => 12_300_000, 'identifier' => 'INV-local']))
            ->assertJsonPath('result', 'renewal_recorded');
    } else {
        localTimeRow($user, 'plus');
        $plan = Plan::query()->where('code', 'premium')->firstOrFail();
        app(CheckoutService::class)->confirmPaid(
            app(CheckoutService::class)->createProviderOriginIntent($user, $plan, 'click', (int) $plan->price_minor, currency: 'UZS'),
            'click-7001',
            [],
        );
    }

    expect(PaymentIntent::query()->where('user_id', $user->getKey())->sole()->status)->toBe('paid')
        ->and(localTimeEvents())->toHaveCount(0);
})->with(['provider renewal' => [true], 'local rail' => [false]]);

it('names the overwritten time in the panel languages', function (): void {
    expect(__('admin.payment_events.events', locale: 'en')[LOCAL_TIME_EVENT])->toBe('International purchase replaced unused plan days')
        ->and(__('admin.payment_events.events', locale: 'uz')[LOCAL_TIME_EVENT])->toBe('Xalqaro obuna olinganda eski tarifning qolgan kunlari yo\'qoldi');
});
