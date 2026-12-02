<?php

use App\Filament\Resources\PlanPriceCampaigns\PlanPriceCampaignResource;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\PlanPriceCampaignHold;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PlanPriceCampaignService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    Queue::fake();

    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
    ]);

    Http::fake([
        '*card_token/payment' => Http::response([
            'payment_id' => 987654,
            'payment_status' => 2,
            'error_code' => 0,
            'error_note' => 'Success',
        ]),
        '*' => Http::response([], 200),
    ]);
});

function campaignCardMethod(User $user): PaymentMethod
{
    return PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-CAMPAIGN',
        'card_number_masked' => '**** **** **** 4321',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

function campaignFor(string $planCode = 'plus', int $amountMinor = 1_900_000, array $attributes = []): PlanPriceCampaign
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();

    return PlanPriceCampaign::query()->create(array_merge([
        'plan_id' => $plan->getKey(),
        'name' => 'Launch',
        'amount_minor' => $amountMinor,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDay(),
        'hold_minutes' => 10,
        'is_active' => true,
    ], $attributes));
}

function campaignHoldFor(User $user, PlanPriceCampaign $campaign, ?int $minutesLeft = 10): PlanPriceCampaignHold
{
    return PlanPriceCampaignHold::query()->create([
        'user_id' => $user->getKey(),
        'campaign_id' => $campaign->getKey(),
        'started_at' => now()->subMinutes(max(0, 10 - (int) $minutesLeft)),
        'expires_at' => now()->addMinutes((int) $minutesLeft),
        'lapsed_on' => app(PlanPriceCampaignService::class)->localDay(),
    ]);
}

function campaignQuote(User $user, string $planCode = 'plus', string $provider = 'click'): array
{
    return app(CheckoutService::class)->quote(
        Plan::query()->where('code', $planCode)->firstOrFail(),
        $user,
        null,
        $provider,
        true,
    );
}

it('restores the campaign amount inside a live hold and quotes the list price outside one', function (): void {
    $campaign = campaignFor();
    $inside = User::factory()->create();
    $outside = User::factory()->create();
    campaignHoldFor($inside, $campaign);

    $held = campaignQuote($inside);
    $unheld = campaignQuote($outside);

    expect($held['campaign_discount_minor'])->toBe(1_900_000)
        ->and($held['amount_before_minor'])->toBe(4_800_000)
        ->and($held['amount_after_minor'])->toBe(2_900_000)
        ->and($held['campaign_price_minor'])->toBe(2_900_000)
        ->and($held['campaign_percent'])->toBe(39)
        ->and($unheld['campaign_discount_minor'])->toBe(0)
        ->and($unheld['amount_after_minor'])->toBe(4_800_000);
});

it('never lets a caller that freezes a recurring price see the campaign', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    $quote = app(CheckoutService::class)->quote(
        Plan::query()->where('code', 'plus')->firstOrFail(),
        $user,
        null,
        'click_card',
    );

    expect($quote['campaign_discount_minor'])->toBe(0)
        ->and($quote['amount_after_minor'])->toBe(4_800_000);
});

it('does not re-open a lapsed hold on the same local day but opens one the next day', function (): void {
    $campaign = campaignFor('plus', 1_900_000, ['ends_at' => now()->addDays(5)]);
    $user = User::factory()->create();
    $campaigns = app(PlanPriceCampaignService::class);

    $this->actingAs($user)
        ->postJson('/uz/checkout/hold', ['plan_code' => 'plus', 'payment_method' => 'click'])
        ->assertOk()
        ->assertJsonPath('campaign_discount_minor', 1_900_000);

    $hold = PlanPriceCampaignHold::query()->sole();
    $hold->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->actingAs($user)
        ->postJson('/uz/checkout/hold', ['plan_code' => 'plus', 'payment_method' => 'click'])
        ->assertOk()
        ->assertJsonPath('campaign_discount_minor', 0)
        ->assertJsonPath('amount_after_minor', 4_800_000);

    expect(PlanPriceCampaignHold::query()->count())->toBe(1);

    $this->travel(1)->day();
    app()->forgetInstance(PlanPriceCampaignService::class);

    $this->actingAs($user)
        ->postJson('/uz/checkout/hold', ['plan_code' => 'plus', 'payment_method' => 'click'])
        ->assertOk()
        ->assertJsonPath('campaign_discount_minor', 1_900_000);

    expect(PlanPriceCampaignHold::query()->count())->toBe(2)
        ->and($campaigns->localDay())->not->toBe('');
});

it('re-opens a closed window whenever the buyer asks, for the campaign own length', function (): void {
    $this->travelTo(Carbon::parse('2026-11-20 11:00:00'));
    campaignFor('plus', 1_900_000, ['ends_at' => now()->addDays(5)]);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/uz/checkout/hold/restart', ['plan_code' => 'plus', 'payment_method' => 'click'])
        ->assertOk()
        ->assertJsonPath('campaign_discount_minor', 1_900_000);

    foreach ([1, 2] as $ignored) {
        PlanPriceCampaignHold::query()->sole()->forceFill([
            'started_at' => now()->subHours(3),
            'expires_at' => now()->subHours(3)->addMinutes(10),
        ])->save();
        app()->forgetInstance(PlanPriceCampaignService::class);

        $this->actingAs($user)
            ->postJson('/uz/checkout/hold', ['plan_code' => 'plus', 'payment_method' => 'click'])
            ->assertOk()
            ->assertJsonPath('campaign_discount_minor', 0);

        app()->forgetInstance(PlanPriceCampaignService::class);

        $this->actingAs($user)
            ->postJson('/uz/checkout/hold/restart', ['plan_code' => 'plus', 'payment_method' => 'click'])
            ->assertOk()
            ->assertJsonPath('campaign_discount_minor', 1_900_000)
            ->assertJsonPath('amount_after_minor', 2_900_000);

        $hold = PlanPriceCampaignHold::query()->sole();

        expect($hold->expires_at->getTimestamp() - now()->getTimestamp())->toBeGreaterThan(540)
            ->and($hold->expires_at->getTimestamp() - now()->getTimestamp())->toBeLessThanOrEqual(600)
            ->and($hold->started_at->getTimestamp())->toBe(now()->getTimestamp());
    }

    expect(PlanPriceCampaignHold::query()->count())->toBe(1);
});

it('never re-opens a window past the campaign end or past the local day it is dated to', function (): void {
    $this->travelTo(Carbon::parse('2026-11-20 11:00:00'));
    $campaign = campaignFor('plus', 1_900_000, ['ends_at' => now()->addMinutes(4)]);
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign, 0)->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->actingAs($user)
        ->postJson('/uz/checkout/hold/restart', ['plan_code' => 'plus', 'payment_method' => 'click'])
        ->assertOk()
        ->assertJsonPath('campaign_discount_minor', 1_900_000);

    expect(PlanPriceCampaignHold::query()->sole()->expires_at->getTimestamp())
        ->toBe($campaign->ends_at->getTimestamp());

    $this->travelTo(Carbon::parse('2026-11-20 23:55:00'));
    $campaign->forceFill(['ends_at' => now()->addDays(3)])->save();
    PlanPriceCampaignHold::query()->sole()->forceFill(['expires_at' => now()->subMinute()])->save();
    app()->forgetInstance(PlanPriceCampaignService::class);

    $this->actingAs($user)
        ->postJson('/uz/checkout/hold/restart', ['plan_code' => 'plus', 'payment_method' => 'click'])
        ->assertOk()
        ->assertJsonPath('campaign_discount_minor', 1_900_000);

    expect(PlanPriceCampaignHold::query()->sole()->expires_at->getTimestamp())
        ->toBe(Carbon::parse('2026-11-21 00:00:00')->getTimestamp());
});

it('leaves a window that is still running where the server put it', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    $expiresAt = campaignHoldFor($user, $campaign, 4)->expires_at->getTimestamp();

    $this->actingAs($user)
        ->postJson('/uz/checkout/hold/restart', ['plan_code' => 'plus', 'payment_method' => 'click'])
        ->assertOk()
        ->assertJsonPath('campaign_discount_minor', 1_900_000);

    expect(PlanPriceCampaignHold::query()->sole()->expires_at->getTimestamp())->toBe($expiresAt);
});

it('re-opens no window for an impersonated session', function (): void {
    $campaign = campaignFor();
    $admin = User::factory()->create();
    $target = User::factory()->create();
    $lapsedAt = campaignHoldFor($target, $campaign, 0)->forceFill(['expires_at' => now()->subMinute()]);
    $lapsedAt->save();

    $this->actingAs($target)
        ->withSession([AdminImpersonationService::SESSION_IMPERSONATOR_ID => $admin->getKey()])
        ->postJson('/uz/checkout/hold/restart', ['plan_code' => 'plus', 'payment_method' => 'click'])
        ->assertForbidden();

    expect(PlanPriceCampaignHold::query()->sole()->expires_at->getTimestamp())
        ->toBe($lapsedAt->expires_at->getTimestamp());
});

it('tells the order why the reduction is gone once the window closes, and only then', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();

    // Before any window: no reduction, and nothing to explain.
    expect(campaignQuote($user)['campaign_lapsed'])->toBeFalse();

    $hold = campaignHoldFor($user, $campaign);

    expect(campaignQuote($user)['campaign_lapsed'])->toBeFalse();

    $hold->forceFill(['expires_at' => now()->subMinute()])->save();
    app()->forgetInstance(PlanPriceCampaignService::class);

    $lapsed = campaignQuote($user);

    expect($lapsed['campaign_discount_minor'])->toBe(0)
        ->and($lapsed['campaign_lapsed'])->toBeTrue()
        ->and($lapsed['amount_after_minor'])->toBe(4_800_000)
        // The terminal rail carries the campaign too (O-286), so the closed window is
        // reported there as well, and the quote falls back to the list price.
        ->and(campaignQuote($user, 'plus', 'paynet')['campaign_lapsed'])->toBeTrue()
        ->and(campaignQuote($user, 'plus', 'paynet')['amount_after_minor'])->toBe(4_800_000);
});

it('stops restoring the amount once the campaign window closes', function (): void {
    $campaign = campaignFor('plus', 1_900_000, ['ends_at' => now()->addMinutes(5)]);
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign, 30);

    expect(campaignQuote($user)['campaign_discount_minor'])->toBe(1_900_000);

    $this->travel(10)->minutes();
    app()->forgetInstance(PlanPriceCampaignService::class);

    expect(campaignQuote($user)['campaign_discount_minor'])->toBe(0);
});

it('applies the campaign over a smaller promo and reserves no redemption for the loser', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    $promo = PromoCode::query()->create([
        'code' => 'SMALL10',
        'type' => 'fixed',
        'value_minor' => 500_000,
        'currency' => 'UZS',
        'per_user_limit' => 1,
        'is_active' => true,
    ]);

    $quote = app(CheckoutService::class)->quote(
        Plan::query()->where('code', 'plus')->firstOrFail(),
        $user,
        'SMALL10',
        'click',
        true,
    );

    expect($quote['campaign_discount_minor'])->toBe(1_900_000)
        ->and($quote['discount_amount_minor'])->toBe(0)
        ->and($quote['promo_code'])->toBeNull()
        ->and($quote['amount_after_minor'])->toBe(2_900_000);

    app(CheckoutService::class)->createIntent($user, 'plus', 'click', 'SMALL10', '213.230.64.1');

    expect(PromoCodeRedemption::query()->where('promo_code_id', $promo->getKey())->count())->toBe(0)
        ->and((int) $promo->fresh()->uses_count)->toBe(0);
});

it('applies a larger promo over the campaign and records no campaign on the intent', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    PromoCode::query()->create([
        'code' => 'BIGGER50',
        'type' => 'fixed',
        'value_minor' => 2_500_000,
        'currency' => 'UZS',
        'per_user_limit' => 1,
        'is_active' => true,
    ]);

    $quote = app(CheckoutService::class)->quote(
        Plan::query()->where('code', 'plus')->firstOrFail(),
        $user,
        'BIGGER50',
        'click',
        true,
    );

    expect($quote['campaign_discount_minor'])->toBe(0)
        ->and($quote['discount_amount_minor'])->toBe(2_500_000)
        ->and($quote['promo_code'])->toBe('BIGGER50')
        ->and($quote['amount_after_minor'])->toBe(2_300_000);
});

it('charges the intent at the amount the modal showed and refuses a stale one', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    $this->actingAs($user)
        ->postJson('/uz/checkout', [
            'plan_code' => 'plus',
            'payment_method' => 'click',
            'expected_amount_minor' => 2_900_000,
        ])
        ->assertOk();

    $intent = PaymentIntent::query()->latest('id')->sole();

    expect((int) $intent->amount_minor)->toBe(2_900_000)
        ->and((int) data_get($intent->metadata, 'campaign_discount_minor'))->toBe(1_900_000)
        ->and((int) data_get($intent->metadata, 'amount_before_minor'))->toBe(4_800_000)
        ->and((int) data_get($intent->metadata, 'campaign.id'))->toBe($campaign->getKey());

    $this->actingAs($user)
        ->postJson('/uz/checkout', [
            'plan_code' => 'plus',
            'payment_method' => 'click',
            'expected_amount_minor' => 1_000_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('amount');
});

it('refuses a saved-card charge whose screen amount no longer matches the quote', function (): void {
    $user = User::factory()->create();
    campaignHoldFor($user, campaignFor());

    expect(fn () => app(CheckoutService::class)->chargeWithToken(
        $user,
        'plus',
        campaignCardMethod($user),
        null,
        false,
        '213.230.64.1',
        null,
        4_800_000,
    ))->toThrow(Illuminate\Validation\ValidationException::class);

    expect(PaymentIntent::query()->count())->toBe(0);
});

it('renews a saved-card subscription at the campaign amount it opened at', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    $result = app(CheckoutService::class)->chargeWithToken(
        $user,
        'plus',
        campaignCardMethod($user),
        null,
        true,
        '213.230.64.1',
        'checkout_card_auto_renew',
        2_900_000,
    );

    $subscription = Subscription::query()->where('user_id', $user->getKey())->sole();

    expect((int) $result['intent']->amount_minor)->toBe(2_900_000)
        ->and((int) $subscription->renewal_amount_minor)->toBe(2_900_000);
});

it('quotes the campaign price on the terminal rail while the campaign runs', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    $quote = campaignQuote($user, 'plus', 'paynet');

    // A checkout started on the site hands Paynet this amount explicitly, and the campaign is
    // what puts it back on a tariff button the terminal can collect.
    expect($quote['campaign_discount_minor'])->toBe(1_900_000)
        ->and($quote['amount_after_minor'])->toBe(2_900_000);
});

it('resolves a provider-origin payment taken at the campaign amount to its plan', function (): void {
    $campaign = campaignFor('plus', 1_900_000, ['is_active' => false]);
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    expect(app(CheckoutService::class)->resolveActivePublicPlanByExactAmountMinor(2_900_000, $user, 'click'))->toBeNull();

    $campaign->forceFill(['is_active' => true])->save();
    app()->forgetInstance(PlanPriceCampaignService::class);
    $checkout = app(CheckoutService::class);

    expect($checkout->resolveActivePublicPlanByExactAmountMinor(2_900_000, $user, 'click')?->code)->toBe('plus')
        ->and($checkout->resolveActivePublicPlanByExactAmountMinor(4_800_000, $user, 'click')?->code)->toBe('plus');
});

it('refuses the campaign amount to a buyer who never held its window', function (): void {
    $campaign = campaignFor();
    $holder = User::factory()->create();
    campaignHoldFor($holder, $campaign);
    $stranger = User::factory()->create();

    $checkout = app(CheckoutService::class);

    expect($checkout->resolveActivePublicPlanByExactAmountMinor(2_900_000, $stranger, 'click'))->toBeNull()
        ->and($checkout->resolveActivePublicPlanByExactAmountMinor(2_900_000, $holder, 'click')?->code)->toBe('plus')
        // The list price is nobody's campaign and keeps resolving for either of them.
        ->and($checkout->resolveActivePublicPlanByExactAmountMinor(4_800_000, $stranger, 'click')?->code)->toBe('plus');
});

it('resolves a tariff button the terminal collects to its plan for any buyer', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);
    $stranger = User::factory()->create();

    $checkout = app(CheckoutService::class);

    // The button is the rail's price, so pressing it pays whether the buyer ever opened a
    // campaign window or not (O-287); on a rail with no buttons the window still decides.
    expect($checkout->resolveActivePublicPlanByExactAmountMinor(2_900_000, $user, 'paynet')?->code)->toBe('plus')
        ->and($checkout->resolveActivePublicPlanByExactAmountMinor(2_900_000, $stranger, 'paynet')?->code)->toBe('plus')
        ->and($checkout->resolveActivePublicPlanByExactAmountMinor(2_900_000, $user, 'click')?->code)->toBe('plus')
        ->and($checkout->resolveActivePublicPlanByExactAmountMinor(2_900_000, $stranger, 'click'))->toBeNull();
});

it('refuses the campaign amount to a caller that names neither payer nor rail', function (): void {
    $campaign = campaignFor();
    campaignHoldFor(User::factory()->create(), $campaign);

    expect(app(CheckoutService::class)->resolveActivePublicPlanByExactAmountMinor(2_900_000))->toBeNull();
});

/**
 * Owner decision 2026-11-20: a buyer typing the amount into the Click app or a terminal has no
 * session, so the published amount keeps granting the plan after the window closes. Withdrawing
 * the campaign in the admin panel is what ends it — the clock is not.
 */
it('keeps resolving the campaign amount after the window closes until the campaign is withdrawn', function (): void {
    $campaign = campaignFor('plus', 1_900_000, ['ends_at' => now()->subHour()]);
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    // The buyer-facing discount is gone with the window; only the resolver still knows the amount.
    expect(campaignQuote($user)['campaign_discount_minor'])->toBe(0)
        ->and(app(CheckoutService::class)->resolveActivePublicPlanByExactAmountMinor(2_900_000, $user, 'click')?->code)->toBe('plus');

    $campaign->forceFill(['is_active' => false])->save();
    app()->forgetInstance(PlanPriceCampaignService::class);

    expect(app(CheckoutService::class)->resolveActivePublicPlanByExactAmountMinor(2_900_000, $user, 'click'))->toBeNull();
});

it('never applies a campaign that would bring the order to zero', function (): void {
    $campaign = campaignFor('plus', 4_800_000);
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    $quote = campaignQuote($user);

    expect($quote['campaign_discount_minor'])->toBe(0)
        ->and($quote['amount_after_minor'])->toBe(4_800_000);
});

it('starts no hold for an impersonated session', function (): void {
    campaignFor();
    $admin = User::factory()->create();
    $target = User::factory()->create();

    $this->actingAs($target)
        ->withSession([AdminImpersonationService::SESSION_IMPERSONATOR_ID => $admin->getKey()])
        ->postJson('/uz/checkout/hold', ['plan_code' => 'plus', 'payment_method' => 'click'])
        ->assertForbidden();

    expect(PlanPriceCampaignHold::query()->count())->toBe(0);
});

it('drops a campaign-priced link from the resume card once the hold lapses', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    $hold = campaignHoldFor($user, $campaign);

    $this->actingAs($user)
        ->postJson('/uz/checkout', [
            'plan_code' => 'plus',
            'payment_method' => 'click',
            'expected_amount_minor' => 2_900_000,
        ])
        ->assertOk();

    $checkout = app(CheckoutService::class);

    expect($checkout->resumableIntentFor($user->fresh()))->not->toBeNull();

    $hold->forceFill(['expires_at' => now()->subMinute()])->save();
    app()->forgetInstance(PlanPriceCampaignService::class);

    expect(app(CheckoutService::class)->resumableIntentFor($user->fresh()))->toBeNull();
});

it('expires the buyer other pending campaign intents when a new one is minted', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    $first = app(CheckoutService::class)->createIntent($user, 'plus', 'click', null, '213.230.64.1')['intent'];
    app()->forgetInstance(PlanPriceCampaignService::class);
    $second = app(CheckoutService::class)->createIntent($user, 'plus', 'click', null, '213.230.64.1')['intent'];

    expect($first->fresh()->status)->toBe('expired')
        ->and($second->fresh()->status)->toBe('pending')
        ->and(Payment::query()->whereKey($first->payment->getKey())->sole()->status->value)->toBe('expired');
});

it('spends only the window of the plan the buyer opened checkout on', function (): void {
    $plus = campaignFor('plus', 1_900_000);
    $vip = campaignFor('vip', 6_000_000);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/uz/checkout/hold', ['plan_code' => 'plus', 'payment_method' => 'click'])
        ->assertOk()
        ->assertJsonPath('campaign_discount_minor', 1_900_000);

    expect(PlanPriceCampaignHold::query()->pluck('campaign_id')->all())->toBe([$plus->getKey()]);

    $this->travel(30)->minutes();
    app()->forgetInstance(PlanPriceCampaignService::class);

    $this->actingAs($user)
        ->postJson('/uz/checkout/hold', ['plan_code' => 'vip', 'payment_method' => 'click'])
        ->assertOk()
        ->assertJsonPath('campaign_discount_minor', 6_000_000)
        ->assertJsonPath('amount_after_minor', 19_900_000);

    expect(PlanPriceCampaignHold::query()->pluck('campaign_id')->sort()->values()->all())
        ->toBe(collect([$plus->getKey(), $vip->getKey()])->sort()->values()->all());
});

it('restores the campaign amount on the international rail over that rail markup', function (): void {
    LemonSqueezyTestSupport::configure();
    activeLocalPaymentProviders();
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    $quote = campaignQuote($user, 'plus', LemonSqueezyTestSupport::PROVIDER_CODE);

    expect($quote['campaign_discount_minor'])->toBe(1_900_000)
        ->and($quote['base_amount_minor'])->toBe(4_800_000)
        ->and($quote['provider_markup_amount_minor'])->toBeGreaterThan(0)
        ->and($quote['amount_after_minor'])
        ->toBe(4_800_000 + (int) $quote['provider_markup_amount_minor'] - 1_900_000);
});

it('quotes the list price where the rail carries an absolute price in its own currency', function (): void {
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::configureUsdStore();
    LemonSqueezyTestSupport::moveToUsdStore('plus', 499, 'variant-usd-plus');
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    Log::spy();

    $quote = campaignQuote($user, 'plus', LemonSqueezyTestSupport::PROVIDER_CODE);

    expect($quote['currency'])->toBe('USD')
        ->and($quote['campaign_discount_minor'])->toBe(0)
        ->and($quote['amount_after_minor'])->toBe(499);

    // The reduction is never compared with a price in another currency at all: reaching the
    // zero-total refusal instead would log an error on every dollar-priced page render.
    Log::shouldNotHaveReceived('error');
});

it('refuses a campaign whose reduction plus an upgrade credit would reach zero', function (): void {
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $campaign = campaignFor('premium', 9_500_000);
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
    Payment::query()->create([
        'public_id' => 'pay-campaign-credit',
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'subscription_id' => Subscription::query()->where('user_id', $user->getKey())->value('id'),
        'provider_id' => PaymentProvider::query()->where('code', 'click')->firstOrFail()->getKey(),
        'amount_minor' => 4_800_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now()->subDay(),
    ]);

    $quote = campaignQuote($user, 'premium');

    expect($quote['proration_credit_minor'])->toBeGreaterThan(0)
        ->and($quote['campaign_discount_minor'])->toBe(0)
        ->and($quote['amount_after_minor'])->toBeGreaterThan(0)
        ->and($quote['amount_after_minor'])
        ->toBe((int) $premium->price_minor - (int) $quote['proration_credit_minor']);
});

it('refuses a campaign amount that reaches the plan price in the admin form', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    expect(fn () => PlanPriceCampaignResource::normalizeFormData([
        'plan_id' => $plan->getKey(),
        'name' => 'Launch',
        'amount_minor' => (int) $plan->price_minor,
        'is_active' => true,
    ]))->toThrow(Illuminate\Validation\ValidationException::class);
});

it('refuses a second overlapping active campaign on one plan in the admin form', function (): void {
    $campaign = campaignFor();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    expect(fn () => PlanPriceCampaignResource::normalizeFormData([
        'plan_id' => $plan->getKey(),
        'name' => 'Second',
        'amount_minor' => 1_000_000,
        'starts_at' => now()->addHour(),
        'ends_at' => now()->addHours(2),
        'is_active' => true,
    ]))->toThrow(Illuminate\Validation\ValidationException::class);

    expect(PlanPriceCampaignResource::normalizeFormData([
        'plan_id' => $plan->getKey(),
        'name' => 'Later',
        'amount_minor' => 1_000_000,
        'starts_at' => $campaign->ends_at->copy()->addMinute(),
        'ends_at' => $campaign->ends_at->copy()->addDay(),
        'is_active' => true,
    ])['hold_minutes'])->toBe(PlanPriceCampaign::DEFAULT_HOLD_MINUTES);
});

it('reports no invariant violation while a campaign purchase is the newest paid intent', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    app(CheckoutService::class)->chargeWithToken(
        $user,
        'plus',
        campaignCardMethod($user),
        null,
        true,
        '213.230.64.1',
        'checkout_card_auto_renew',
        2_900_000,
    );

    expect(app(BillingInvariantMonitor::class)->violations())->toBe([]);
});

it('counts no unpublished amount for a grandfathered renewal after the campaign ended', function (): void {
    $campaign = campaignFor('plus', 1_900_000, ['ends_at' => now()->subHour()]);
    $user = User::factory()->create();

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonths(2),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => true,
        'renewal_amount_minor' => 2_900_000,
    ]);

    $provider = PaymentProvider::query()->where('code', 'click_card')->firstOrFail();
    $intent = PaymentIntent::query()->create([
        'public_id' => 'int-grandfathered-renewal',
        'user_id' => $user->getKey(),
        'plan_id' => $subscription->plan_id,
        'provider_id' => $provider->getKey(),
        'subscription_id' => $subscription->getKey(),
        'amount_minor' => 2_900_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => [
            'renewal_subscription_id' => $subscription->getKey(),
            'amount_before_minor' => 2_900_000,
            'amount_after_minor' => 2_900_000,
            'discount_amount_minor' => 0,
            'proration_credit_minor' => 0,
        ],
    ]);
    Payment::query()->create([
        'public_id' => 'pay-grandfathered-renewal',
        'user_id' => $user->getKey(),
        'plan_id' => $subscription->plan_id,
        'payment_intent_id' => $intent->getKey(),
        'subscription_id' => $subscription->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 2_900_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now(),
    ]);

    expect((int) $campaign->fresh()->amount_minor)->toBe(1_900_000)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['paid_payments_outside_published_prices'])->toBe(0);
});

it('counts no unpublished amount for a purchase taken before the price rose', function (): void {
    $user = User::factory()->create();
    $provider = PaymentProvider::query()->where('code', 'click')->firstOrFail();
    $planId = (int) Plan::query()->where('code', 'plus')->value('id');

    $intent = PaymentIntent::query()->create([
        'public_id' => 'int-pre-raise',
        'user_id' => $user->getKey(),
        'plan_id' => $planId,
        'provider_id' => $provider->getKey(),
        'amount_minor' => 2_900_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => [
            'amount_before_minor' => 2_900_000,
            'amount_after_minor' => 2_900_000,
            'discount_amount_minor' => 0,
            'proration_credit_minor' => 0,
        ],
    ]);
    $payment = Payment::query()->create([
        'public_id' => 'pay-pre-raise',
        'user_id' => $user->getKey(),
        'plan_id' => $planId,
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 2_900_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now()->subDays(2),
    ]);
    $payment->forceFill(['created_at' => now()->subDays(2)])->save();

    // The amount is genuinely outside what the catalog publishes now; the window is what keeps
    // the counter silent, because the purchase predates the raise that withdrew it.
    expect((int) Plan::query()->where('code', 'plus')->value('price_minor'))->toBe(4_800_000)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['paid_payments_outside_published_prices'])->toBe(0);
});

it('counts a campaign subscription frozen below the amount it opened at', function (): void {
    $campaign = campaignFor();
    $user = User::factory()->create();
    campaignHoldFor($user, $campaign);

    app(CheckoutService::class)->chargeWithToken(
        $user,
        'plus',
        campaignCardMethod($user),
        null,
        true,
        '213.230.64.1',
        'checkout_card_auto_renew',
        2_900_000,
    );

    Subscription::query()->where('user_id', $user->getKey())->update(['renewal_amount_minor' => 1_000_000]);

    expect(app(BillingInvariantMonitor::class)->snapshot()['campaign_renewals_below_their_opening_amount'])->toBe(1);
});
