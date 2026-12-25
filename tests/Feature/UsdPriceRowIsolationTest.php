<?php

use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

/**
 * The owner's question: a dollar price written on the international rail must not reach the
 * plan, the local rails or an amount already charged. Every case here runs with the dollar
 * row live, which is the one state the rest of the suite proves the rail's own behaviour in.
 */
beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);
    Storage::fake('local');
});

it('leaves every local rail quoting soum while the dollar row is live', function (string $providerCode): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $resolved = app(CheckoutService::class)->resolvedPrice($plan, $providerCode);

    // The literal is the point: a markup read back through the same row the dollar price
    // lives on would move with it and the case would pass under a rail-blind resolver.
    expect($resolved['currency'])->toBe('UZS')
        ->and($resolved['absolute'])->toBeFalse()
        ->and($resolved['amount_minor'])->toBe(9_600_000)
        ->and($resolved['amount_minor'])->toBe((int) $plan->price_minor);
})->with(['paynet', 'click', 'click_card']);

it('leaves the plan row itself in soum', function (): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    expect((int) $plan->price_minor)->toBe(9_600_000)
        ->and(strtoupper((string) ($plan->currency ?: 'UZS')))->toBe('UZS');
});

it('leaves a plan with no dollar row quoting soum on the international rail', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $resolved = app(CheckoutService::class)->resolvedPrice($plan, LemonSqueezyTestSupport::PROVIDER_CODE);

    expect($resolved['currency'])->toBe('UZS')
        ->and($resolved['store_key'])->toBe('default');
});

it('states an older soum charge in soum on the payment history page', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    Payment::query()->create([
        'public_id' => 'pay-isolation-soum',
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => PaymentProvider::query()->where('code', 'paynet')->firstOrFail()->getKey(),
        'amount_minor' => 6_900_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now(),
    ]);

    $content = $this->actingAs($user)->get('/uz/payments')->assertOk()->getContent();

    expect($content)->toContain("69\u{A0}000\u{A0}".e(__('pricing.currency_label', [], 'uz')))
        ->and($content)->not->toContain("69\u{A0}000\u{A0}USD");
});

it('states a dollar charge in dollars beside it', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    Payment::query()->create([
        'public_id' => 'pay-isolation-usd',
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => PaymentProvider::query()->where('code', LemonSqueezyTestSupport::PROVIDER_CODE)->firstOrFail()->getKey(),
        'amount_minor' => 1199,
        'currency' => 'USD',
        'status' => 'paid',
        'paid_at' => now(),
    ]);

    $content = $this->actingAs($user)->get('/uz/payments')->assertOk()->getContent();

    expect($content)->toContain("11.99\u{A0}USD")
        ->and($content)->not->toContain("11.99\u{A0}".e(__('pricing.currency_label', [], 'uz')));
});
