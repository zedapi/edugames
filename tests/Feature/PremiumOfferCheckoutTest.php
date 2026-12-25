<?php

use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\User;
use App\Services\Billing\PremiumOfferCheckoutContext;
use App\Services\Billing\PremiumOfferService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.payments.click.service_id' => 'click-service',
        'edugames.payments.click.merchant_id' => 'click-merchant',
        'edugames.payments.click.checkout_url' => 'https://click.example/pay',
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.merchant_user_id' => 'click-merchant-user',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.card_api_url' => 'https://api.click.example/v2/merchant',
        'edugames.payments.click.recurring_user_ids' => '',
    ]);

    App\Models\PaymentProvider::query()->updateOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);
    App\Models\PaymentProvider::query()->updateOrCreate(['code' => 'click_card'], ['name' => 'Click Card', 'is_active' => true]);

    Plan::query()->where('code', 'vip')->update(['price_minor' => 19_900_000]);

    $this->plan = Plan::query()->where('code', 'vip')->firstOrFail();

    PremiumOfferCampaign::query()->create([
        'key' => 'ladder-2026-12',
        'plan_id' => $this->plan->getKey(),
        'is_active' => true,
        'rollout_percentage' => 100,
        'granted_cap' => 1000,
        'offer_lifetime_hours' => 72,
        'stage_gap_days' => 7,
        'cooldown_days' => 30,
        'min_charge_minor' => 1_000_000,
    ]);

    // Eligible under the owner's activity rule: used the product, came back inside the window.
    $this->buyer = User::factory()->create(['last_login_at' => now()]);

    Illuminate\Support\Facades\DB::table('daily_user_activity_stats')->insert([
        'stat_date' => now()->subDays(2)->toDateString(),
        'actor_key' => 'u:'.$this->buyer->getKey(),
        'user_id' => $this->buyer->getKey(),
        'event_key' => App\Services\Analytics\DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
        'context_key' => '',
        'total_count' => 3,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $this->offer = app(PremiumOfferService::class)->offerFor($this->buyer);
});

function selectWithOffer(User $buyer, PremiumOffer $offer): Illuminate\Testing\TestResponse
{
    return test()->actingAs($buyer)->post(route('checkout.select', ['locale' => 'uz']), [
        'plan_code' => 'vip',
        'offer' => $offer->public_id,
    ]);
}

it('quotes the checkout at the offer price once the offer is selected', function (): void {
    selectWithOffer($this->buyer, $this->offer)->assertRedirect();

    $quote = app(App\Support\Billing\CheckoutPanelData::class)
        ->forUser($this->buyer->fresh())['serverQuote'];

    // 30% off 199 000: the reduction and the charge both come from the one quote.
    expect($quote['amount_before_minor'])->toBe(19_900_000)
        ->and($quote['discount_amount_minor'])->toBe(5_970_000)
        ->and($quote['amount_after_minor'])->toBe(13_930_000);
});

it('never puts the generated code in the quote payload or in the page', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $code = $this->offer->fresh()->promoCode->code;
    $quote = app(App\Support\Billing\CheckoutPanelData::class)
        ->forUser($this->buyer->fresh())['serverQuote'];

    expect($quote['promo_code'])->toBeNull();

    $this->actingAs($this->buyer)
        ->get(route('checkout.panel', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee($code, false);
});

it('moves the offer to clicked when it is selected', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    expect($this->offer->fresh()->status)->toBe(PremiumOffer::STATUS_CLICKED)
        ->and($this->offer->fresh()->events()->where('event', 'clicked')->count())->toBe(1);
});

it('binds no offer from another buyer identifier', function (): void {
    $stranger = User::factory()->create();

    $this->actingAs($stranger)
        ->post(route('checkout.select', ['locale' => 'uz']), [
            'plan_code' => 'vip',
            'offer' => $this->offer->public_id,
        ])
        ->assertRedirect();

    expect(session()->has(PremiumOfferCheckoutContext::SESSION_KEY))->toBeFalse()
        ->and($this->offer->fresh()->status)->toBe(PremiumOffer::STATUS_GRANTED);
});

it('ignores a code typed into the promo endpoint while an offer is active', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    // The endpoint re-quotes rather than refusing, and what it quotes is the offer: a code the
    // buyer types over it changes nothing, and the answer is the same either way.
    $plain = $this->actingAs($this->buyer)
        ->postJson(route('checkout.promo', ['locale' => 'uz']), ['plan_code' => 'vip'])
        ->assertOk()
        ->json();

    $typed = $this->actingAs($this->buyer)
        ->postJson(route('checkout.promo', ['locale' => 'uz']), ['plan_code' => 'vip', 'promo_code' => 'NOTMINE'])
        ->assertOk()
        ->json();

    expect((int) $plain['amount_after_minor'])->toBe(13_930_000)
        ->and((int) $typed['amount_after_minor'])->toBe(13_930_000);
});

/**
 * The panel re-quotes through this endpoint whenever the buyer changes a rail, so refusing it
 * left the order with no total and the pay button dead. It answers the offer's own quote now —
 * without opening a campaign window, which an offer may never share an order with.
 */
it('answers the offer quote instead of refusing a re-quote, on every rail the offer sells on', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    foreach (['click', 'click_card'] as $rail) {
        $body = $this->actingAs($this->buyer)
            ->postJson(route('checkout.hold', ['locale' => 'uz']), ['plan_code' => 'vip', 'payment_method' => $rail])
            ->assertOk()
            ->json();

        expect((int) $body['discount_amount_minor'])->toBeGreaterThan(0)
            ->and((int) $body['amount_after_minor'])->toBeLessThan((int) $body['amount_before_minor'])
            // The code never comes back to the client.
            ->and($body['promo_code'])->toBeNull();
    }

    expect(App\Models\PremiumOfferCampaign::query()->first())->not->toBeNull();
});

it('still refuses a re-quote on a rail the offer cannot be paid on', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $this->actingAs($this->buyer)
        ->postJson(route('checkout.hold', ['locale' => 'uz']), ['plan_code' => 'vip', 'payment_method' => 'paynet'])
        ->assertStatus(422);
});

/**
 * The saved-card rail used to refuse an offer outright. Since 2026-12-05 it takes one, and what
 * it may never do is take the body's word for the plan or the code: both come from the offer.
 */
it('does not refuse the saved-card rail for the offer itself', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $response = $this->actingAs($this->buyer)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => 1,
            'sms_code' => '1234',
            'plan_code' => 'vip',
        ]);

    // Whatever this environment answers for an unknown card, it is no longer the offer's own
    // refusal: that one named `auto_renew` and came before the card was looked at.
    expect((array) $response->json('errors'))->not->toHaveKey('auto_renew');
});

it('refuses a submit on a rail the offer cannot be priced on', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    // Paynet's terminal collects a configured tariff button rather than a quoted amount, so a
    // discounted figure cannot reach it. The three rails that can carry one are admitted
    // (owner, 2026-12-05); this is the refusal that stays.
    $this->actingAs($this->buyer)
        ->postJson(route('checkout.store', ['locale' => 'uz']), [
            'plan_code' => 'vip',
            'payment_method' => 'paynet',
            'expected_amount_minor' => 13_930_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('payment_method');
});

it('offers the saved-card and international rails beside the redirect rail', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $panel = app(App\Support\Billing\CheckoutPanelData::class)->forUser($this->buyer->fresh());

    expect(array_keys($panel['providers']))->toContain('click', 'click_card')
        ->and($panel['providers'])->not->toHaveKey('paynet');
});

it('charges the offer amount and ignores a promo code posted with the submit', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $this->actingAs($this->buyer)
        ->postJson(route('checkout.store', ['locale' => 'uz']), [
            'plan_code' => 'vip',
            'payment_method' => 'click',
            'promo_code' => 'NOTMINE',
            'expected_amount_minor' => 13_930_000,
        ])
        ->assertOk();

    $intent = PaymentIntent::query()->where('user_id', $this->buyer->getKey())->latest('id')->firstOrFail();

    expect((int) $intent->amount_minor)->toBe(13_930_000)
        ->and((string) data_get($intent->metadata, 'promo.code'))->toBe($this->offer->fresh()->promoCode->code)
        ->and((int) $this->offer->fresh()->payment_intent_id)->toBe((int) $intent->getKey());
});

it('falls back to the list price when the session points at a lapsed offer', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $this->travel(73)->hours();

    $quote = app(App\Support\Billing\CheckoutPanelData::class)
        ->forUser($this->buyer->fresh(), 'vip')['serverQuote'];

    expect($quote['amount_after_minor'])->toBe(19_900_000)
        ->and(session()->has(PremiumOfferCheckoutContext::SESSION_KEY))->toBeFalse();
});

it('records the offer as sold when the purchase is confirmed and silences the buyer', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $this->actingAs($this->buyer)
        ->postJson(route('checkout.store', ['locale' => 'uz']), [
            'plan_code' => 'vip',
            'payment_method' => 'click',
            'expected_amount_minor' => 13_930_000,
        ])
        ->assertOk();

    $intent = PaymentIntent::query()->where('user_id', $this->buyer->getKey())->latest('id')->firstOrFail();

    app(App\Services\Billing\CheckoutService::class)->confirmPaid($intent, 'ext-offer-paid', []);

    $offer = $this->offer->fresh();
    $suppression = App\Models\PremiumOfferSuppression::query()->where('user_id', $this->buyer->getKey())->first();

    expect($offer->status)->toBe(PremiumOffer::STATUS_PURCHASED)
        ->and($offer->purchased_at)->not->toBeNull()
        ->and($suppression?->reason)->toBe(App\Models\PremiumOfferSuppression::REASON_PURCHASED)
        ->and($suppression?->silenced_until)->toBeNull();
});

it('keeps the page up after the purchase instead of re-quoting the spent code', function (): void {
    config()->set('profile.country_prompt.enabled', false);

    selectWithOffer($this->buyer, $this->offer);

    $this->actingAs($this->buyer)
        ->postJson(route('checkout.store', ['locale' => 'uz']), [
            'plan_code' => 'vip',
            'payment_method' => 'click',
            'expected_amount_minor' => 13_930_000,
        ])
        ->assertOk();

    $intent = PaymentIntent::query()->where('user_id', $this->buyer->getKey())->latest('id')->firstOrFail();
    app(App\Services\Billing\CheckoutService::class)->confirmPaid($intent, 'ext-offer-paid-page', []);

    $this->actingAs($this->buyer)
        ->get(route('games.index', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee('po-modal__panel', false);
});

it('re-offers the same stage after a revoke rather than ending the ladder', function (): void {
    $offers = app(PremiumOfferService::class);

    $this->offer->forceFill(['status' => PremiumOffer::STATUS_REVOKED])->save();

    $next = $offers->offerFor($this->buyer->fresh());

    expect($next)->not->toBeNull()
        ->and($next->stage)->toBe(1)
        ->and($next->attempt)->toBe(2);
});

it('revokes an offer whose code was already redeemed, whatever order the writes arrived in', function (): void {
    config()->set('profile.country_prompt.enabled', false);

    $this->offer->forceFill(['status' => PremiumOffer::STATUS_CLICKED, 'clicked_at' => now()])->save();

    Illuminate\Support\Facades\DB::table('promo_code_redemptions')->insert([
        'promo_code_id' => $this->offer->promo_code_id,
        'user_id' => $this->buyer->getKey(),
        'plan_id' => $this->plan->getKey(),
        'code' => $this->offer->promoCode->code,
        'amount_before_minor' => 19_900_000,
        'discount_amount_minor' => 5_970_000,
        'amount_after_minor' => 13_930_000,
        'redeemed_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->buyer)
        ->get(route('games.index', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee('po-modal__panel', false);

    expect($this->offer->fresh()->status)->toBe(PremiumOffer::STATUS_REVOKED);
});

it('renders the page without the modal when the generated code is refused', function (): void {
    config()->set('profile.country_prompt.enabled', false);

    $this->offer->promoCode->forceFill(['is_active' => false])->save();

    $this->actingAs($this->buyer)
        ->get(route('games.index', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee('po-modal__panel', false);

    expect($this->offer->fresh()->status)->toBe(PremiumOffer::STATUS_REVOKED);
});

it('moves the binding off an unpaid intent and never off a paid one', function (): void {
    $offers = app(PremiumOfferService::class);

    $first = PaymentIntent::query()->create([
        'public_id' => 'intent-one',
        'user_id' => $this->buyer->getKey(),
        'plan_id' => $this->plan->getKey(),
        'provider_id' => App\Models\PaymentProvider::query()->where('code', 'click')->value('id'),
        'amount_minor' => 13_930_000,
        'currency' => 'UZS',
        'status' => 'pending',
        'expires_at' => now()->addHour(),
    ]);

    $second = PaymentIntent::query()->create([
        'public_id' => 'intent-two',
        'user_id' => $this->buyer->getKey(),
        'plan_id' => $this->plan->getKey(),
        'provider_id' => App\Models\PaymentProvider::query()->where('code', 'click')->value('id'),
        'amount_minor' => 13_930_000,
        'currency' => 'UZS',
        'status' => 'pending',
        'expires_at' => now()->addHour(),
    ]);

    $offers->attachIntent($this->offer, (int) $first->getKey());
    $offers->attachIntent($this->offer->fresh(), (int) $second->getKey());

    expect((int) $this->offer->fresh()->payment_intent_id)->toBe((int) $second->getKey());

    $second->forceFill(['status' => 'paid'])->save();
    $offers->attachIntent($this->offer->fresh(), (int) $first->getKey());

    expect((int) $this->offer->fresh()->payment_intent_id)->toBe((int) $second->getKey());
});

it('refuses the generated code to anyone but its grantee', function (): void {
    $stranger = User::factory()->create(['last_login_at' => now()]);
    $code = $this->offer->promoCode->code;

    expect(fn () => app(App\Services\Billing\CheckoutService::class)->quote($this->plan, $stranger, $code, 'click'))
        ->toThrow(Illuminate\Validation\ValidationException::class);

    $quote = app(App\Services\Billing\CheckoutService::class)->quote($this->plan, $this->buyer, $code, 'click');

    expect((int) $quote['amount_after_minor'])->toBe(13_930_000);
});

it('spends one ceiling slot per buyer, not per grant', function (): void {
    $this->campaign = App\Models\PremiumOfferCampaign::query()->firstOrFail();
    $offers = app(PremiumOfferService::class);

    expect((int) $this->campaign->fresh()->granted_count)->toBe(1);

    $this->offer->forceFill(['status' => PremiumOffer::STATUS_EXPIRED, 'expires_at' => now()->subHour()])->save();
    $again = $offers->offerFor($this->buyer->fresh());

    expect($again)->not->toBeNull()
        ->and($again->attempt)->toBe(2)
        ->and((int) $this->campaign->fresh()->granted_count)->toBe(1);

    $second = User::factory()->create(['last_login_at' => now()]);

    Illuminate\Support\Facades\DB::table('daily_user_activity_stats')->insert([
        'stat_date' => now()->subDays(2)->toDateString(),
        'actor_key' => 'u:'.$second->getKey(),
        'user_id' => $second->getKey(),
        'event_key' => App\Services\Analytics\DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
        'context_key' => '',
        'total_count' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(app(PremiumOfferService::class)->offerFor($second))->not->toBeNull()
        ->and((int) $this->campaign->fresh()->granted_count)->toBe(2);
});

it('settles the offer when the earlier of two intents is the one that pays', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $this->actingAs($this->buyer)
        ->postJson(route('checkout.store', ['locale' => 'uz']), [
            'plan_code' => 'vip',
            'payment_method' => 'click',
            'expected_amount_minor' => 13_930_000,
        ])->assertOk();

    $first = PaymentIntent::query()->where('user_id', $this->buyer->getKey())->latest('id')->firstOrFail();

    $this->actingAs($this->buyer)
        ->postJson(route('checkout.store', ['locale' => 'uz']), [
            'plan_code' => 'vip',
            'payment_method' => 'click',
            'expected_amount_minor' => 13_930_000,
        ])->assertOk();

    $second = PaymentIntent::query()->where('user_id', $this->buyer->getKey())->latest('id')->firstOrFail();

    expect((int) $second->getKey())->not->toBe((int) $first->getKey())
        ->and((int) $this->offer->fresh()->payment_intent_id)->toBe((int) $second->getKey());

    app(App\Services\Billing\CheckoutService::class)->confirmPaid($first, 'ext-earlier-intent', []);

    expect($this->offer->fresh()->status)->toBe(PremiumOffer::STATUS_PURCHASED)
        ->and(App\Models\PremiumOfferSuppression::query()->where('user_id', $this->buyer->getKey())->exists())->toBeTrue();
});

it('releases the ceiling slot when the grant transaction fails', function (): void {
    $campaign = App\Models\PremiumOfferCampaign::query()->firstOrFail();
    $before = (int) $campaign->fresh()->granted_count;

    $buyer = User::factory()->create(['last_login_at' => now()]);

    Illuminate\Support\Facades\DB::table('daily_user_activity_stats')->insert([
        'stat_date' => now()->subDays(2)->toDateString(),
        'actor_key' => 'u:'.$buyer->getKey(),
        'user_id' => $buyer->getKey(),
        'event_key' => App\Services\Analytics\DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
        'context_key' => '',
        'total_count' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    App\Models\PremiumOffer::creating(function (): void {
        throw new RuntimeException('grant interrupted');
    });

    expect(fn () => app(PremiumOfferService::class)->offerFor($buyer))->toThrow(RuntimeException::class);

    App\Models\PremiumOffer::flushEventListeners();

    expect((int) $campaign->fresh()->granted_count)->toBe($before);
});

/**
 * The owner's rule of 2026-12-05: a buyer who holds an offer may still buy anything else, with
 * no refusal and no dead end. The offer follows what the buyer is looking at.
 */
it('quotes another plan at its own price while an offer is held, and keeps every rail', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $html = $this->actingAs($this->buyer)
        ->get(route('checkout.panel', ['locale' => 'uz', 'plan' => 'plus']))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('offerBound: false')
        ->and($html)->toContain("initialPlan: 'plus'")
        ->and(session(PremiumOfferCheckoutContext::SESSION_KEY))->toBeNull();

    // Every open rail is offered again, not just the offer's own.
    expect(substr_count($html, 'click_card'))->toBeGreaterThan(0);
});

/**
 * Owner, 2026-12-05: the discount is what the dialog's own call to action carries. A buyer who
 * walked away from it — to another plan, or by dismissing it — pays the list price until the
 * next offer is shown, however they reach the plan afterwards.
 */
it('does not hand the discount back to a buyer who left the offer for another plan', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $this->actingAs($this->buyer)
        ->get(route('checkout.panel', ['locale' => 'uz', 'plan' => 'plus']))
        ->assertOk();

    $html = $this->actingAs($this->buyer)
        ->get(route('checkout.panel', ['locale' => 'uz', 'plan' => 'vip']))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('offerBound: false')
        ->and(session(PremiumOfferCheckoutContext::SESSION_KEY))->toBeNull()
        // The list price, and every rail open in this environment.
        ->and($html)->toContain('click_card');
});

it('leaves an offer the buyer never opened unbound, so the dialog still gets to show it', function (): void {
    expect($this->offer->status)->not->toBe(PremiumOffer::STATUS_CLICKED);

    $html = $this->actingAs($this->buyer)
        ->get(route('checkout.panel', ['locale' => 'uz', 'plan' => 'vip']))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('offerBound: false')
        ->and(session(PremiumOfferCheckoutContext::SESSION_KEY))->toBeNull();
});

/**
 * Owner, 2026-12-05: the offer's price is what renews. The international rail charges its own
 * `custom_price` on every cycle, so admitting the code there is what makes that true — and an
 * ordinary typed code must still be dropped on that rail, which is the contrast below.
 */
it('prices the international rail with the offer code, and still drops an ordinary one', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $checkout = app(App\Services\Billing\CheckoutService::class);
    $code = $this->offer->fresh()->promoCode->code;

    $withOffer = $checkout->quote($this->plan, $this->buyer->fresh(), $code, 'lemon_squeezy', true, true);
    $asTypedCode = $checkout->quote($this->plan, $this->buyer->fresh(), $code, 'lemon_squeezy', true, false);

    expect((int) $withOffer['discount_amount_minor'])->toBeGreaterThan(0)
        ->and((int) $asTypedCode['discount_amount_minor'])->toBe(0);
});

/**
 * The saved-card rail renews from a figure frozen on the subscription. The offer's reduction is
 * part of that figure; a typed code never is, because only an offer's intent carries the link
 * this reads.
 */
it('freezes the renewal at the offer price on the saved-card rail', function (): void {
    $intent = PaymentIntent::query()->create([
        'public_id' => 'pi-offer-renewal',
        'user_id' => $this->buyer->getKey(),
        'plan_id' => $this->plan->getKey(),
        'provider_id' => App\Models\PaymentProvider::query()->where('code', 'click_card')->value('id'),
        'amount_minor' => 13_930_000,
        'currency' => 'UZS',
        'status' => 'pending',
        'expires_at' => now()->addHour(),
        'metadata' => ['discount_amount_minor' => 5_970_000],
    ]);

    $service = app(App\Services\Billing\CheckoutService::class);
    $frozen = fn (): int => (int) (new ReflectionMethod($service, 'openingRenewalAmountMinor'))
        ->invoke($service, $intent->fresh());

    // Without the offer's own link the intent is an ordinary sale: the list price renews.
    expect($frozen())->toBe(19_900_000);

    $this->offer->forceFill(['payment_intent_id' => $intent->getKey()])->save();

    expect($frozen())->toBe(13_930_000);
});

function pendingOfferCard(User $buyer): App\Models\PaymentMethod
{
    return App\Models\PaymentMethod::query()->create([
        'user_id' => $buyer->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-OFFER',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => App\Models\PaymentMethod::STATUS_PENDING,
    ]);
}

function fakeOfferCardRail(array|Closure $payment, ?Closure $status = null): void
{
    Illuminate\Support\Facades\Http::fake([
        '*card_token/verify' => Illuminate\Support\Facades\Http::response(['card_number' => '860012******1234', 'error_code' => 0]),
        '*card_token/payment' => $payment instanceof Closure ? $payment : Illuminate\Support\Facades\Http::response($payment),
        '*payment/status*' => $status ?? Illuminate\Support\Facades\Http::response(['error_code' => 0]),
        '*' => Illuminate\Support\Facades\Http::response(['error_code' => 0]),
    ]);
}

function payVipWithPendingCard(User $buyer, array $extra = []): Illuminate\Testing\TestResponse
{
    return test()->actingAs($buyer)->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
        'method_id' => pendingOfferCard($buyer)->getKey(),
        'sms_code' => '12345',
        'plan_code' => 'vip',
        ...$extra,
    ]);
}

function deliverClickWebhook(PaymentIntent $intent, int $action, ?int $prepareId = null): Illuminate\Testing\TestResponse
{
    $payload = [
        'click_trans_id' => 40077,
        'service_id' => 'click-service',
        'click_paydoc_id' => 40078,
        'merchant_trans_id' => $intent->public_id,
        'amount' => App\Support\Money::major((int) $intent->amount_minor),
        'action' => $action,
        'error' => 0,
        'sign_time' => (string) now()->timestamp,
        ...($prepareId === null ? [] : ['merchant_prepare_id' => $prepareId]),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret', $action === 1);

    return test()->postJson('/payments/click/webhook', $payload);
}

function paidSubscriptionOf(User $buyer): App\Models\Subscription
{
    return App\Models\Subscription::query()
        ->where('user_id', $buyer->getKey())
        ->where('source', 'payment')
        ->sole();
}

it('renews at the offer price when the card charge is answered at once', function (): void {
    publishLegalArchive();
    fakeOfferCardRail(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 2]);
    selectWithOffer($this->buyer, $this->offer);

    payVipWithPendingCard($this->buyer, ['expected_amount_minor' => 13_930_000])
        ->assertOk()
        ->assertJsonPath('status', 'paid');

    $intent = PaymentIntent::query()->where('user_id', $this->buyer->getKey())->sole();
    $subscription = paidSubscriptionOf($this->buyer);

    expect((int) $intent->amount_minor)->toBe(13_930_000)
        ->and($subscription->auto_renew)->toBeTrue()
        ->and($subscription->renewal_amount_minor)->toBe(13_930_000)
        ->and($subscription->renewal_amount_minor)->not->toBe(19_900_000)
        ->and((int) $this->offer->fresh()->payment_intent_id)->toBe((int) $intent->getKey());
});

it('renews at the offer price when the provider callback settles the charge first', function (): void {
    publishLegalArchive();
    config(['edugames.payments.click.allowed_ips' => []]);
    $settledByCallback = null;

    fakeOfferCardRail(function ($request) use (&$settledByCallback) {
        $intent = PaymentIntent::query()->where('public_id', $request['transaction_parameter'])->sole();
        $prepared = deliverClickWebhook($intent, 0)->assertOk()->assertJsonPath('error', 0);
        deliverClickWebhook($intent, 1, (int) $prepared->json('merchant_prepare_id'))->assertOk()->assertJsonPath('error', 0);

        $settledByCallback = [
            $intent->fresh()->status,
            paidSubscriptionOf($this->buyer)->renewal_amount_minor,
            $this->offer->fresh()->payment_intent_id,
        ];

        return Illuminate\Support\Facades\Http::response(['error_code' => 0, 'payment_id' => 40077, 'payment_status' => 2]);
    });
    selectWithOffer($this->buyer, $this->offer);

    payVipWithPendingCard($this->buyer)->assertOk()->assertJsonPath('status', 'paid');

    expect($settledByCallback)->toBe(['paid', 13_930_000, null])
        ->and(paidSubscriptionOf($this->buyer)->renewal_amount_minor)->toBe(13_930_000);
});

it('renews at the offer price when a held charge is confirmed by reconciliation', function (bool $linked): void {
    publishLegalArchive();
    fakeOfferCardRail(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 1], clickAnswer(5346, 2));
    selectWithOffer($this->buyer, $this->offer);

    payVipWithPendingCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');

    expect($this->offer->fresh()->payment_intent_id)->not->toBeNull();

    if (! $linked) {
        $this->offer->fresh()->forceFill(['payment_intent_id' => null])->save();
    }

    $this->travel(3)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect(paidSubscriptionOf($this->buyer)->renewal_amount_minor)->toBe(13_930_000);
})->with([
    'the order linked to the offer' => [true],
    'the request ended before the link was written' => [false],
]);

function ordinaryVipCode(Plan $plan): App\Models\PromoCode
{
    $promo = App\Models\PromoCode::query()->create([
        'code' => 'TYPED30',
        'type' => 'percent',
        'value_minor' => 3000,
        'currency' => 'UZS',
        'per_user_limit' => 1,
        'is_active' => true,
    ]);
    $promo->plans()->sync([$plan->getKey()]);

    return $promo;
}

it('renews at the list price after a purchase with an ordinary promo code', function (): void {
    publishLegalArchive();
    fakeOfferCardRail(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 2]);
    $promo = ordinaryVipCode($this->plan);

    payVipWithPendingCard($this->buyer, ['promo_code' => 'TYPED30'])->assertOk()->assertJsonPath('status', 'paid');

    $intent = PaymentIntent::query()->where('user_id', $this->buyer->getKey())->sole();

    expect((int) $intent->amount_minor)->toBe(13_930_000)
        ->and((int) data_get($intent->metadata, 'promo.id'))->toBe((int) $promo->getKey())
        ->and(paidSubscriptionOf($this->buyer)->renewal_amount_minor)->toBe(19_900_000);
});

it('counts only the buyer own offer code toward the renewal price', function (Closure $arrange, int $expected): void {
    $promoId = $arrange->call($this);

    $intent = PaymentIntent::query()->create([
        'public_id' => 'pi-offer-code',
        'user_id' => $this->buyer->getKey(),
        'plan_id' => $this->plan->getKey(),
        'provider_id' => App\Models\PaymentProvider::query()->where('code', 'click_card')->value('id'),
        'amount_minor' => 13_930_000,
        'currency' => 'UZS',
        'status' => 'pending',
        'expires_at' => now()->addHour(),
        'metadata' => [
            'discount_amount_minor' => 5_970_000,
            'promo' => $promoId === null ? null : ['id' => $promoId, 'code' => 'ANY'],
        ],
    ]);

    $service = app(App\Services\Billing\CheckoutService::class);

    expect((new ReflectionMethod($service, 'openingRenewalAmountMinor'))->invoke($service, $intent->fresh()))->toBe($expected);
})->with([
    'the buyer own offer' => [fn () => (int) $this->offer->promo_code_id, 13_930_000],
    'an offer of another user' => [function () {
        $promo = ordinaryVipCode($this->plan);
        $this->offer->replicate()->forceFill([
            'public_id' => str_repeat('b', 24),
            'user_id' => User::factory()->create()->getKey(),
            'promo_code_id' => $promo->getKey(),
        ])->save();

        return (int) $promo->getKey();
    }, 19_900_000],
    'an offer without a code and an order without one' => [function () {
        $this->offer->forceFill(['promo_code_id' => null])->save();

        return null;
    }, 19_900_000],
    'an offer without a code and a zero code id' => [function () {
        $this->offer->forceFill(['promo_code_id' => null])->save();

        return 0;
    }, 19_900_000],
]);

it('tells an offer buyer on a renewing rail that the offer price is what renews', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    $html = $this->actingAs($this->buyer)
        ->get(route('checkout.panel', ['locale' => 'uz']))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('offerBound: true')
        ->and($html)->toContain(e(__('billing.offer_price_recurs')))
        // The ordinary note says the opposite, so it may not render for this buyer.
        ->and($html)->toContain('selectedProviderRenews && !offerBound');
});

/**
 * The defect the owner hit on 2026-12-05: having opened the payment dialog once, the offer came
 * back on every page load and the close button could not stop it, because a clicked offer is
 * still an open one and dismissal refused to touch it.
 */
it('lets the buyer dismiss an offer they have already opened', function (): void {
    selectWithOffer($this->buyer, $this->offer);

    expect($this->offer->fresh()->status)->toBe(PremiumOffer::STATUS_CLICKED);

    app(PremiumOfferService::class)->dismiss($this->offer->fresh());

    expect($this->offer->fresh()->status)->toBe(PremiumOffer::STATUS_DISMISSED)
        // And it is gone from the surface that shows it.
        ->and(app(PremiumOfferService::class)->offerFor($this->buyer->fresh()))->toBeNull();
});
