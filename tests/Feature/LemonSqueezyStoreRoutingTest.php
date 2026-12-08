<?php

use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
});

/**
 * A live provider-managed subscription that names the store it was sold by.
 *
 * @return array{0: User, 1: Subscription}
 */
function lemonSqueezyStoreRoutingSubscription(string $storeKey): array
{
    LemonSqueezyTestSupport::fakeCheckoutApi();

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $order = LemonSqueezyTestSupport::orderCreated($intent);
    LemonSqueezyTestSupport::post(
        test(),
        $order,
        LemonSqueezyTestSupport::signature($order),
    )->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
        'sub-routing-'.$storeKey,
    );

    $subscription->forceFill(['store_key' => $storeKey])->save();

    return [$user, $subscription->fresh()];
}

it('verifies a delivery against the store whose secret signed it', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    $payload = LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-usd-1', [
        'store_id' => (int) LemonSqueezyTestSupport::USD_STORE_ID,
    ]);

    LemonSqueezyTestSupport::post(
        $this,
        $payload,
        LemonSqueezyTestSupport::signature($payload, LemonSqueezyTestSupport::USD_SIGNING_SECRET),
    )->assertOk();
});

it('answers unauthorized when no configured store secret signs the delivery', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    $payload = LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-usd-2', []);

    LemonSqueezyTestSupport::post($this, $payload, LemonSqueezyTestSupport::signature($payload, 'not-a-configured-secret'))
        ->assertStatus(401);
});

/**
 * Two stores share one provider code, so the payload's own store must be the one whose
 * secret verified it: otherwise a delivery signed by the store we still trust could name
 * resources belonging to another.
 */
it('refuses a delivery whose store id disagrees with the secret that signed it', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    $payload = LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-usd-3', [
        'store_id' => (int) LemonSqueezyTestSupport::USD_STORE_ID,
    ]);

    LemonSqueezyTestSupport::post($this, $payload)
        ->assertStatus(400)
        ->assertJsonPath('error', 'store_mismatch');
});

it('handles a delivery that names no store with the store that signed it', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-usd-4', []))
        ->assertOk();
});

/**
 * The bound price record belongs to the store that delivered the renewal, so reading it
 * with the live store's api key would answer 404 on every new-store subscription and turn
 * the price-binding check into permanent silence.
 */
it('reads the bound price with the credentials of the store that delivered the event', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    LemonSqueezyTestSupport::fakeCheckoutApi();

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    $order = LemonSqueezyTestSupport::orderCreated($intent, ['store_id' => (int) LemonSqueezyTestSupport::USD_STORE_ID]);
    LemonSqueezyTestSupport::post($this, $order, LemonSqueezyTestSupport::signature($order, LemonSqueezyTestSupport::USD_SIGNING_SECRET))
        ->assertOk();

    $authorizations = [];

    Http::fake([
        'api.lemonsqueezy.com/v1/prices/*' => function (Request $request) use (&$authorizations, $intent) {
            $authorizations[] = (string) $request->header('Authorization')[0];

            return Http::response([
                'data' => ['id' => 'price-usd-1', 'attributes' => ['unit_price' => (int) $intent->amount_minor]],
            ], 200);
        },
    ]);

    $created = LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-usd-1', [
        'store_id' => (int) LemonSqueezyTestSupport::USD_STORE_ID,
        'first_subscription_item' => ['price_id' => 'price-usd-1'],
    ]);

    LemonSqueezyTestSupport::post($this, $created, LemonSqueezyTestSupport::signature($created, LemonSqueezyTestSupport::USD_SIGNING_SECRET))
        ->assertOk()
        ->assertJsonPath('result', 'subscription_linked');

    expect($authorizations)->toContain('Bearer '.LemonSqueezyTestSupport::USD_API_KEY)
        ->and($authorizations)->not->toContain('Bearer ls-test-api-key')
        ->and(Subscription::query()->where('provider_subscription_id', 'sub-usd-1')->exists())->toBeTrue();
});

/**
 * Every later action on a subscription — the portal link, the cancellation, the invoice —
 * resolves the store that sold it. Asking the default store would answer 404 for an old
 * subscription once the new store exists, and the cancellation path is one of the duties
 * this slug rests on.
 */
it('asks the store a subscription was sold by for its portal link', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    [$user, $subscription] = lemonSqueezyStoreRoutingSubscription('usd');
    $authorizations = [];

    Http::fake([
        'api.lemonsqueezy.com/v1/subscriptions/*' => function (Request $request) use (&$authorizations) {
            $authorizations[] = (string) $request->header('Authorization')[0];

            return Http::response([
                'data' => ['attributes' => ['urls' => ['customer_portal' => 'https://usd-store.lemonsqueezy.com/billing/portal-1']]],
            ], 200);
        },
    ]);

    $this->actingAs($user)
        ->get('/uz/payments/subscriptions/'.$subscription->getKey().'/portal')
        ->assertRedirect('https://usd-store.lemonsqueezy.com/billing/portal-1');

    expect($authorizations)->toContain('Bearer '.LemonSqueezyTestSupport::USD_API_KEY);
});

it('cancels at the store a subscription was sold by', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    [$user, $subscription] = lemonSqueezyStoreRoutingSubscription('usd');
    $authorizations = [];

    Http::fake([
        'api.lemonsqueezy.com/v1/subscriptions/*' => function (Request $request) use (&$authorizations) {
            $authorizations[] = (string) $request->header('Authorization')[0];

            return Http::response(['data' => ['attributes' => ['status' => 'cancelled']]], 200);
        },
    ]);

    $this->actingAs($user)
        ->post('/uz/payments/subscriptions/'.$subscription->getKey().'/cancel')
        ->assertRedirect();

    expect($authorizations)->toContain('Bearer '.LemonSqueezyTestSupport::USD_API_KEY)
        ->and((bool) $subscription->fresh()->cancel_at_period_end)->toBeTrue();
});

it('keeps asking the live store for a subscription it sold', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    [$user, $subscription] = lemonSqueezyStoreRoutingSubscription('default');
    $authorizations = [];

    Http::fake([
        'api.lemonsqueezy.com/v1/subscriptions/*' => function (Request $request) use (&$authorizations) {
            $authorizations[] = (string) $request->header('Authorization')[0];

            return Http::response([
                'data' => ['attributes' => ['urls' => ['customer_portal' => 'https://store.lemonsqueezy.com/billing/portal-2']]],
            ], 200);
        },
    ]);

    $this->actingAs($user)
        ->get('/uz/payments/subscriptions/'.$subscription->getKey().'/portal')
        ->assertRedirect('https://store.lemonsqueezy.com/billing/portal-2');

    expect($authorizations)->toContain('Bearer ls-test-api-key')
        ->and($authorizations)->not->toContain('Bearer '.LemonSqueezyTestSupport::USD_API_KEY);
});

/**
 * Two stanzas may hold the same signing secret — the operator picks each webhook's secret —
 * so every match is kept and the payload decides. Letting the last match win would refuse
 * the live store's own deliveries as a store mismatch: paid orders, never granted.
 */
it('resolves the store by the payload when two stores share a secret', function (): void {
    LemonSqueezyTestSupport::configureUsdStore([
        'api_key' => LemonSqueezyTestSupport::USD_API_KEY,
        'signing_secret' => LemonSqueezyTestSupport::SIGNING_SECRET,
        'store_id' => LemonSqueezyTestSupport::USD_STORE_ID,
        'store_domain' => 'usd-store.lemonsqueezy.com',
        'currency' => 'USD',
    ]);

    $live = LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-shared-1', [
        'store_id' => (int) LemonSqueezyTestSupport::STORE_ID,
    ]);

    LemonSqueezyTestSupport::post($this, $live)->assertOk();

    $usd = LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-shared-2', [
        'store_id' => (int) LemonSqueezyTestSupport::USD_STORE_ID,
    ]);

    LemonSqueezyTestSupport::post($this, $usd)->assertOk();

    $unnamed = LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-shared-3', []);

    LemonSqueezyTestSupport::post($this, $unnamed)
        ->assertStatus(400)
        ->assertJsonPath('error', 'store_ambiguous');
});

it('refuses a delivery whose store id is not a scalar', function (): void {
    $payload = LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-unreadable-1', [
        'store_id' => ['nested'],
    ]);

    LemonSqueezyTestSupport::post($this, $payload)
        ->assertStatus(400)
        ->assertJsonPath('error', 'store_id_unreadable');
});

it('closes the rail for a store configured without its own domain', function (): void {
    LemonSqueezyTestSupport::configureUsdStore([
        'api_key' => LemonSqueezyTestSupport::USD_API_KEY,
        'signing_secret' => LemonSqueezyTestSupport::USD_SIGNING_SECRET,
        'store_id' => LemonSqueezyTestSupport::USD_STORE_ID,
        'currency' => 'USD',
    ]);

    expect(app(App\Services\Billing\CheckoutService::class)->isProviderAvailable(LemonSqueezyTestSupport::PROVIDER_CODE))
        ->toBeFalse();
});

/**
 * The flat keys are the live store's and nothing renames that store: a renameable default
 * would have handed the live api key to a stanza configured as dollars, and every legacy
 * subscription, payment and price row names the literal `default`.
 */
it('keeps the flat credentials with the live store, which cannot be renamed', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    expect(App\Services\Billing\Providers\LemonSqueezyStores::defaultKey())->toBe('default')
        ->and(App\Services\Billing\Providers\LemonSqueezyStores::value('usd', 'api_key'))
        ->toBe(LemonSqueezyTestSupport::USD_API_KEY)
        ->and(App\Services\Billing\Providers\LemonSqueezyStores::value('default', 'api_key'))
        ->toBe('ls-test-api-key')
        ->and(App\Services\Billing\Providers\LemonSqueezyStores::currency('usd'))->toBe('USD');
});

/**
 * SEC-08: the redirect guard accepts either domain field, so either satisfies completeness.
 * Requiring `store_domain` alone made a store wired with a custom checkout domain read
 * incomplete, which closed the rail for the live soum store too.
 */
it('counts a store wired with only a custom checkout domain as complete', function (): void {
    LemonSqueezyTestSupport::configureUsdStore([
        'api_key' => LemonSqueezyTestSupport::USD_API_KEY,
        'signing_secret' => LemonSqueezyTestSupport::USD_SIGNING_SECRET,
        'store_id' => LemonSqueezyTestSupport::USD_STORE_ID,
        'checkout_domain' => 'pay-usd.edugames.uz',
        'currency' => 'USD',
    ]);

    expect(App\Services\Billing\Providers\LemonSqueezyStores::configured())->toContain('usd')
        ->and(app(App\Services\Billing\CheckoutService::class)->isProviderAvailable(LemonSqueezyTestSupport::PROVIDER_CODE))
        ->toBeTrue();
});

/**
 * SEC-10: a signed delivery refused before its store is known used to leave one log line
 * and nothing else — no audit row exists yet at that point, because the audit id is derived
 * from an event name read later. The refusal is a durable payment event instead.
 */
it('records a payment event for a signed delivery it cannot attribute to a store', function (): void {
    LemonSqueezyTestSupport::configureUsdStore([
        'api_key' => LemonSqueezyTestSupport::USD_API_KEY,
        'signing_secret' => LemonSqueezyTestSupport::SIGNING_SECRET,
        'store_id' => LemonSqueezyTestSupport::USD_STORE_ID,
        'store_domain' => 'usd-store.lemonsqueezy.com',
        'currency' => 'USD',
    ]);

    $payload = LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-ambiguous-1', []);

    LemonSqueezyTestSupport::post($this, $payload)
        ->assertStatus(400)
        ->assertJsonPath('error', 'store_ambiguous');

    $event = App\Models\PaymentEvent::query()->latest('id')->firstOrFail();

    expect($event->event)->toBe(App\Models\PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY)
        ->and((string) data_get($event->context, 'reason'))->toBe('store_ambiguous');
});

it('returns 404 for a subscription owned by someone else and for a missing id without calling the provider', function (): void {
    [$owner, $subscription] = lemonSqueezyStoreRoutingSubscription('default');
    $stranger = User::factory()->create(['email_verified_at' => now()]);
    Http::fake();

    $this->actingAs($stranger)
        ->get('/uz/payments/subscriptions/'.$subscription->getKey().'/portal')
        ->assertNotFound();

    $this->actingAs($stranger)
        ->post('/uz/payments/subscriptions/'.$subscription->getKey().'/cancel')
        ->assertNotFound();

    $this->actingAs($stranger)
        ->get('/uz/payments/subscriptions/999999999/portal')
        ->assertNotFound();

    $this->actingAs($owner)
        ->get('/uz/payments/subscriptions/999999999/portal')
        ->assertNotFound();

    Http::assertNothingSent();
});
