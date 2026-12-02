<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    Http::fake([
        'api.lemonsqueezy.com/v1/checkouts' => Http::response([
            'data' => ['id' => 'checkout-currency-1', 'attributes' => ['url' => 'https://usd-store.lemonsqueezy.com/checkout/hosted-1']],
        ], 201),
    ]);
});

function lemonSqueezyCurrencyCheckout(string $planCode = 'premium'): PaymentIntent
{
    $user = User::factory()->create(['email_verified_at' => now()]);

    return LemonSqueezyTestSupport::startCheckout($user, $planCode);
}

it('creates the hosted checkout on the store the price row names', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);

    $intent = lemonSqueezyCurrencyCheckout();

    Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), '/checkouts')
        && (string) $request->header('Authorization')[0] === 'Bearer '.LemonSqueezyTestSupport::USD_API_KEY
        && (int) data_get($request->data(), 'data.attributes.custom_price') === 1199);

    expect(data_get($intent->metadata, 'provider_binding.store_key'))->toBe(LemonSqueezyTestSupport::USD_STORE_KEY);
});

/**
 * The store's currency is a billing unit, not a label: `custom_price` is read in it, so a
 * soum amount sent to a dollar store charges $29 000 and a dollar amount sent to the soum
 * store charges 4.99 soum. Both directions refuse before any provider call.
 */
it('refuses a soum intent against a dollar store', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);
    LemonSqueezyTestSupport::configureUsdStore(['currency' => 'USD']);

    // The row says dollars; the intent is forced back to soum, which is the shape a
    // mis-sequenced price change would leave behind.
    $user = User::factory()->create(['email_verified_at' => now()]);

    expect(function () use ($user): void {
        $intent = app(App\Services\Billing\CheckoutService::class)->createIntent($user, 'premium', LemonSqueezyTestSupport::PROVIDER_CODE, null);
    })->not->toThrow(ValidationException::class);

    config(['edugames.payments.lemon_squeezy.stores.usd.currency' => 'UZS']);

    $user2 = User::factory()->create(['email_verified_at' => now()]);

    expect(fn () => app(App\Services\Billing\CheckoutService::class)->createIntent($user2, 'premium', LemonSqueezyTestSupport::PROVIDER_CODE, null))
        ->toThrow(ValidationException::class);

    $failed = PaymentIntent::query()->where('user_id', $user2->getKey())->latest('id')->firstOrFail();

    expect($failed->status)->toBe('failed')
        ->and(Payment::query()->where('payment_intent_id', $failed->getKey())->firstOrFail()->status)->toBe(PaymentStatus::Failed);

    Http::assertNotSent(fn ($request): bool => str_contains((string) $request->url(), '/checkouts')
        && (string) $request->header('Authorization')[0] === 'Bearer ls-test-api-key');
});

it('refuses the rail when the store carries no floor for the intent currency', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);
    config(['edugames.payments.lemon_squeezy.stores.usd.min_amount_minor' => ['UZS' => 100000]]);

    $user = User::factory()->create(['email_verified_at' => now()]);

    expect(fn () => app(App\Services\Billing\CheckoutService::class)->createIntent($user, 'premium', LemonSqueezyTestSupport::PROVIDER_CODE, null))
        ->toThrow(ValidationException::class);

    Http::assertNothingSent();
});

it('keeps the soum store usable when no currency is configured for it', function (): void {
    config(['edugames.payments.lemon_squeezy.stores.default.currency' => null]);
    // The hosted address the stub returns belongs to the second store, so that store is
    // configured here only to make the address allowable.
    LemonSqueezyTestSupport::configureUsdStore();

    $intent = lemonSqueezyCurrencyCheckout();

    expect($intent->currency)->toBe('UZS')
        ->and($intent->status)->toBe('pending');
});

it('refuses an amount below the floor of the store that sells the plan', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 50);

    $user = User::factory()->create(['email_verified_at' => now()]);

    expect(fn () => app(App\Services\Billing\CheckoutService::class)->createIntent($user, 'premium', LemonSqueezyTestSupport::PROVIDER_CODE, null))
        ->toThrow(ValidationException::class);
});

/**
 * SEC-12: a store wired with one domain whose provider serves another returns a usable
 * address this platform will not follow. The buyer sees only "unavailable", so the refused
 * host is recorded for whoever has to wire the store.
 */
it('records the host of a checkout address it refuses to follow', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);
    config(['edugames.payments.lemon_squeezy.stores.usd.store_domain' => 'elsewhere.lemonsqueezy.com']);

    $user = App\Models\User::factory()->create(['email_verified_at' => now()]);

    expect(fn () => app(App\Services\Billing\CheckoutService::class)->createIntent($user, 'premium', LemonSqueezyTestSupport::PROVIDER_CODE, null))
        ->toThrow(ValidationException::class);

    $event = App\Models\PaymentEvent::query()->latest('id')->firstOrFail();

    expect($event->event)->toBe(App\Models\PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY)
        ->and((string) data_get($event->context, 'reason'))->toBe('checkout_link_refused')
        ->and((string) data_get($event->context, 'host'))->toBe('usd-store.lemonsqueezy.com');
});
