<?php

use App\Enums\PaymentStatus;
use App\Models\Plan;
use App\Models\PlanProviderPrice;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

function lemonSqueezyMovePriceRow(string $planCode, string $variantId): void
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();

    PlanProviderPrice::query()
        ->where('plan_id', $plan->getKey())
        ->where('provider_code', LemonSqueezyTestSupport::PROVIDER_CODE)
        ->update(['provider_variant_id' => $variantId]);
}

/**
 * The plan's price row moves to another store at a price change. A buyer who opened the
 * hosted checkout minutes before that move pays against the old variant, so the order is
 * asserted against the variant its own intent was bound to — otherwise the charge is taken
 * and the activation refused.
 */
it('confirms an order whose variant matches the intent binding after the price row moved', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    expect(data_get($intent->metadata, 'provider_binding.variant_id'))->toBe(LemonSqueezyTestSupport::variantFor('premium'));

    lemonSqueezyMovePriceRow('premium', 'variant-usd-1');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))
        ->assertOk()
        ->assertJsonPath('result', 'activated');

    expect($intent->fresh()->payment->status)->toBe(PaymentStatus::Paid)
        ->and($user->activeSubscription()->exists())->toBeTrue();
});

it('refuses an order naming a variant the intent was never bound to', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    lemonSqueezyMovePriceRow('premium', 'variant-usd-1');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'first_order_item' => ['variant_id' => 'variant-usd-1'],
    ]))->assertOk()->assertJsonPath('result', 'variant_mismatch');

    expect($intent->fresh()->payment->status)->not->toBe(PaymentStatus::Paid);
});

/**
 * An intent written before the adapter bound a variant still falls back to the plan's row,
 * which is the behaviour every live intent had until this change.
 */
it('falls back to the price row when the intent carries no binding', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    $metadata = $intent->metadata ?: [];
    unset($metadata['provider_binding']['variant_id']);
    $intent->forceFill(['metadata' => $metadata])->save();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent->fresh()))
        ->assertOk()
        ->assertJsonPath('result', 'activated');
});

/**
 * After the price row moves to the other store, every grandfathered subscription would
 * report variant drift on every state event the provider sends — burying the real one —
 * unless the detector compares against the variant that subscription itself renews on.
 */
it('logs no variant drift for a subscription whose own variant still matches', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-variant-1'))->assertOk();

    lemonSqueezyMovePriceRow('premium', 'variant-usd-1');

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent('subscription_updated', 'sub-variant-1', [
        'status' => 'active',
        'variant_id' => (int) LemonSqueezyTestSupport::variantFor('premium'),
        'renews_at' => now()->addMonths(3)->toIso8601ZuluString(),
        'updated_at' => now()->addMinute()->utc()->toIso8601ZuluString(),
    ]))->assertOk();

    Log::shouldNotHaveReceived('warning', ['lemon_squeezy.subscription_variant_drift', \Mockery::any()]);
});

it('still reports drift when the provider renews a subscription on another variant', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-variant-2'))->assertOk();

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent('subscription_updated', 'sub-variant-2', [
        'status' => 'active',
        'variant_id' => 'variant-elsewhere-1',
        'renews_at' => now()->addMonths(3)->toIso8601ZuluString(),
        'updated_at' => now()->addMinute()->utc()->toIso8601ZuluString(),
    ]))->assertOk();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'lemon_squeezy.subscription_variant_drift'
            && (string) ($context['observed_variant_id'] ?? '') === 'variant-elsewhere-1'
            && (string) ($context['configured_variant_id'] ?? '') === LemonSqueezyTestSupport::variantFor('premium'))
        ->once();
});
