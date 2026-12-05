<?php

use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\Providers\LemonSqueezyPaymentProvider;
use App\Support\Pricing\PublicPricingFactsBuilder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
});

/**
 * The live store's credentials are the flat configuration keys, so an environment written
 * before stores existed keeps the rail purchasable and keeps verifying its deliveries.
 */
it('keeps the rail purchasable on an environment that names no store map', function (): void {
    expect(app(CheckoutService::class)->isProviderAvailable(LemonSqueezyPaymentProvider::CODE))->toBeTrue()
        ->and(app(CheckoutService::class)->providerOptions())->toHaveKey(LemonSqueezyPaymentProvider::CODE)
        ->and(app(PublicPricingFactsBuilder::class)->build('uz')->internationalRailAvailable)->toBeTrue();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-1', []))
        ->assertOk();
});

it('treats a store stanza carrying no credentials as absent', function (): void {
    LemonSqueezyTestSupport::configureUsdStore(['currency' => 'USD']);

    expect(app(CheckoutService::class)->isProviderAvailable(LemonSqueezyPaymentProvider::CODE))->toBeTrue()
        ->and(app(PublicPricingFactsBuilder::class)->build('uz')->internationalRailAvailable)->toBeTrue();
});

/**
 * A half-written second store is the state between writing one credential and the rest.
 * The rail is taken out of the radio list rather than offered and thrown on, while the
 * live store keeps renewing its own subscriptions.
 */
it('closes the rail while a configured store is incomplete and keeps the live store verifying', function (): void {
    LemonSqueezyTestSupport::configureUsdStore([
        'api_key' => LemonSqueezyTestSupport::USD_API_KEY,
        'currency' => 'USD',
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $providers = $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->viewData('providers');

    expect(app(CheckoutService::class)->isProviderAvailable(LemonSqueezyPaymentProvider::CODE))->toBeFalse()
        ->and(app(CheckoutService::class)->providerOptions())->not->toHaveKey(LemonSqueezyPaymentProvider::CODE)
        ->and($providers)->not->toHaveKey(LemonSqueezyPaymentProvider::CODE)
        ->and(app(PublicPricingFactsBuilder::class)->build('uz')->internationalRailAvailable)->toBeFalse();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent('customer_updated', 'cus-2', []))
        ->assertOk();
});
