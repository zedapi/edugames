<?php

use App\Models\PaymentTransaction;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

/**
 * Two stores share one provider code and therefore one `provider_id`, so a numeric id from
 * the new store could repeat one the live store already used. The stored resource type is
 * what keeps the match unique, and a store qualifier may never move into `external_id`:
 * every charge row written before this change carries none and must stay matchable.
 */
it('settles a refund against the charge of its own resource type', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], '7001'))->assertOk();

    $charge = PaymentTransaction::query()->where('type', 'charge')->latest('id')->firstOrFail();

    expect($charge->external_id)->toBe('ORD-7001');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'subscription_payment_refunded',
        '7001',
        (int) $intent->amount_minor,
        (int) $intent->amount_minor,
        [],
        'subscription-invoices',
    ))->assertOk()->assertJsonPath('result', 'refund_unmatched');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        '7001',
        (int) $intent->amount_minor,
        (int) $intent->amount_minor,
    ))->assertOk()->assertJsonPath('result', 'refund_recorded');

    expect(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1)
        ->and((int) PaymentTransaction::query()->where('type', 'refund')->firstOrFail()->payment_id)
        ->toBe((int) $charge->payment_id);
});
