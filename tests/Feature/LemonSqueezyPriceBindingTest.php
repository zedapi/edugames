<?php

use App\Models\PaymentEvent;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

/**
 * The detector used to return without a word on three paths, which reads exactly like a
 * bound price that matches. The first order on a new store has to be provable, so the
 * success path records too — at `warning`, the lowest level production keeps.
 */
it('records a positive verification when the bound price matches the charge', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    Http::fake([
        'api.lemonsqueezy.com/v1/prices/*' => Http::response([
            'data' => ['id' => 'price-verified-1', 'attributes' => ['unit_price' => (int) $intent->amount_minor]],
        ], 200),
    ]);

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-verified-1', [
        'first_subscription_item' => ['price_id' => 'price-verified-1'],
    ]))->assertOk();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.price_binding_verified'
            && (string) ($context['price_id'] ?? '') === 'price-verified-1'
            && (int) ($context['renews_on_minor'] ?? 0) === (int) $intent->amount_minor
            && (int) ($context['charged_minor'] ?? 0) === (int) $intent->amount_minor
            && (string) ($context['store_key'] ?? '') === 'default')
        ->once();
});

it('verifies a campaign order whose discount cancelled the rail markup instead of the charge', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $intent->forceFill(['metadata' => array_merge((array) $intent->metadata, ['campaign_discount_minor' => 2_700_000])])->save();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    Http::fake([
        'api.lemonsqueezy.com/v1/prices/*' => Http::response([
            'data' => ['id' => 'price-campaign-1', 'attributes' => ['unit_price' => (int) $intent->amount_minor]],
        ], 200),
    ]);

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-campaign-1', [
        'first_subscription_item' => ['price_id' => 'price-campaign-1'],
    ]))->assertOk();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.price_binding_verified'
            && (int) ($context['campaign_discount_minor'] ?? 0) === 2_700_000
            && (int) ($context['charged_minor'] ?? 0) === (int) $intent->amount_minor
            && (int) ($context['renews_on_minor'] ?? 0) === (int) $intent->amount_minor)
        ->once();
    expect(PaymentEvent::query()->where('event', PaymentEvent::PRICE_BINDING_DRIFT)->count())->toBe(0);
});

it('surfaces a subscription whose payload names no bound price', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-unverified-1'))
        ->assertOk();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.price_binding_unverified'
            && (string) ($context['reason'] ?? '') === 'price_id_missing')
        ->once();
});

it('surfaces a failed price lookup instead of passing silently', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    Http::fake([
        'api.lemonsqueezy.com/v1/prices/*' => Http::response(['errors' => [['status' => '404']]], 404),
    ]);

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-unverified-2', [
        'first_subscription_item' => ['price_id' => 'price-missing-1'],
    ]))->assertOk();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.price_binding_unverified'
            && (string) ($context['price_id'] ?? '') === 'price-missing-1')
        ->once();
});
