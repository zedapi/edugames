<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserConsent;
use App\Models\WebhookEvent;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Auth\IpLocationService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentEventRecorder;
use App\Services\Billing\PaymentFailedMailService;
use App\Services\Billing\PaynetTariffService;
use App\Services\Billing\PlanPriceCampaignService;
use App\Services\Billing\Providers\ClickCardTokenGateway;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    // The local rails carry the row every real database holds; an absent one is not an
    // activation, so a test that reaches a local checkout has to hold it.
    activeLocalPaymentProviders();
});

/**
 * @return array<int, array<string, mixed>>
 */
function lemonSqueezyOutboundBodies(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair): array => (array) json_decode((string) $pair[0]->body(), true))
        ->all();
}

/**
 * `@js()` hex-escapes the quotes it writes into the x-data attribute, so a needle for the
 * serialized page is built the same way the page builds it.
 *
 * @param  array<string, mixed>  $fragment
 */
function jsEscapedJson(array $fragment): string
{
    return Str::between((string) Js::from($fragment)->toHtml(), '{', '}');
}

function lemonSqueezyUpgradingUser(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonths(2),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonths(2),
    ]);

    // O-63: the proration credit is owed to the payment behind the period, not to `source`.
    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'subscription_id' => $subscription->getKey(),
        'amount_minor' => (int) $premium->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'is_synthetic' => false,
    ]);

    return $user;
}

/**
 * ARCH-65: `custom_price` is charged on every renewal, so a one-time promo discount or an
 * upgrade proration credit applied only to the first charge would silently reduce every
 * future renewal below the disclosed amount. On this rail the first charge and every
 * renewal are the same honest number — `plans.price_minor` plus the provider markup — and
 * neither a promo nor a proration credit may move it. The three plan totals are asserted
 * with an active promo and an active upgrade credit in force.
 */
it('charges the full markup price as custom_price on the renewing rail, ignoring an active promo and an upgrade credit', function (): void {
    $this->freezeTime();
    $user = lemonSqueezyUpgradingUser();

    PromoCode::query()->create([
        'code' => 'SAVE25',
        'type' => 'percent',
        'value_minor' => 2500,
        'currency' => 'UZS',
        'max_uses' => 10,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);

    $checkout = app(CheckoutService::class);

    foreach (['plus' => 6700000, 'premium' => 12300000, 'vip' => 35600000] as $planCode => $fullMinor) {
        $plan = Plan::query()->where('code', $planCode)->firstOrFail();
        $quote = $checkout->quote($plan, $user, 'SAVE25', LemonSqueezyTestSupport::PROVIDER_CODE);

        expect($quote['amount_after_minor'])->toBe($fullMinor)
            ->and($quote['amount_after_minor'])->toBe((int) $plan->price_minor + (int) $quote['provider_markup_amount_minor'])
            ->and($quote['discount_amount_minor'])->toBe(0)
            ->and($quote['proration_credit_minor'])->toBe(0)
            ->and($quote['promo'])->toBeNull();
    }
});

/**
 * The money trace end to end: the full price is the integer that reaches the provider as
 * `custom_price` and the one written to `payment_intents.amount_minor`, for a buyer with a
 * promo active — proving the rail never charges the reduced first-charge total. An upgrading
 * buyer never reaches the provider on this rail (CR-02), so the promo is the only reduction
 * this trace can carry.
 */
it('sends the full price as custom_price on the renewing rail even with a promo active', function (): void {
    $this->freezeTime();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();

    PromoCode::query()->create([
        'code' => 'SAVE25',
        'type' => 'percent',
        'value_minor' => 2500,
        'currency' => 'UZS',
        'max_uses' => 10,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);

    LemonSqueezyTestSupport::fakeCheckoutApi();
    $checkout = app(CheckoutService::class);

    $quote = $checkout->quote($vip, $user, 'SAVE25', LemonSqueezyTestSupport::PROVIDER_CODE);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'vip', 'SAVE25');

    $bodies = lemonSqueezyOutboundBodies();
    $custom = (int) data_get($bodies[0], 'data.attributes.custom_price');

    expect($custom)->toBe(35600000)
        ->and($custom)->toBe((int) $vip->price_minor + (int) $quote['provider_markup_amount_minor'])
        ->and($custom)->toBe((int) $intent->amount_minor)
        ->and($quote['discount_amount_minor'])->toBe(0)
        ->and($quote['proration_credit_minor'])->toBe(0);

    expect(data_get($bodies[0], 'data.attributes.product_options.enabled_variants'))
        ->toBe([(int) LemonSqueezyTestSupport::PLAN_PRICES['vip']['variant']])
        ->and(data_get($bodies[0], 'data.attributes.checkout_data.custom.intent'))
        ->toBe((string) $intent->public_id);
});

/**
 * The suppression is lemon_squeezy-only: the local rails keep the promo discount and the
 * upgrade proration credit exactly as before, so the same promo and the same upgrading
 * buyer move the charged total below `plans.price_minor` on `click_card`.
 */
it('still applies promo and proration on a local rail', function (): void {
    $this->freezeTime();
    $user = lemonSqueezyUpgradingUser();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();

    PromoCode::query()->create([
        'code' => 'SAVE25',
        'type' => 'percent',
        'value_minor' => 2500,
        'currency' => 'UZS',
        'max_uses' => 10,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);

    config([
        'edugames.payments.click.service_id' => 'click-service',
        'edugames.payments.click.merchant_id' => 'click-merchant',
        'edugames.payments.click.card_widget_url' => 'https://my.click.uz/services/pay/card',
    ]);

    $quote = app(CheckoutService::class)->quote($vip, $user, 'SAVE25', 'click_card');

    expect($quote['provider_code'])->toBe('click_card')
        ->and($quote['provider_markup_amount_minor'])->toBe(0)
        ->and($quote['discount_amount_minor'])->toBeGreaterThan(0)
        ->and($quote['proration_credit_minor'])->toBeGreaterThan(0)
        ->and($quote['promo']?->code)->toBe('SAVE25')
        ->and($quote['amount_after_minor'])->toBeLessThan((int) $vip->price_minor);
});

/**
 * CR-01's other half: a code entered on the hosted page lowers the charged total below the
 * intent this platform records as paid, so the field is not offered.
 */
it('creates the hosted checkout with the discount field disabled', function (): void {
    LemonSqueezyTestSupport::fakeCheckoutApi();
    $user = User::factory()->create(['email_verified_at' => now()]);

    LemonSqueezyTestSupport::startCheckout($user, 'premium');

    expect(data_get(lemonSqueezyOutboundBodies()[0], 'data.attributes.checkout_options.discount'))->toBeFalse();
});

/**
 * SEC-12: the hosted address is handed straight to `redirect()->away()`, so an address that
 * is not on the provider's own domain — or is not https — is refused at the source rather
 * than turned into this application's open redirect.
 */
it('refuses a hosted checkout address that does not belong to the provider', function (string $url): void {
    LemonSqueezyTestSupport::fakeCheckoutApi($url);
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)
        ->postJson('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'lemon_squeezy',
            'accept_renewal_terms' => '1',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('payment_method');

    expect(PaymentIntent::query()->latest('id')->firstOrFail()->status)->toBe('failed')
        ->and(Subscription::query()->count())->toBe(0);
})->with([
    'lookalike host' => 'https://lemonsqueezy.com.attacker.example/checkout/hosted-1',
    'plain http' => 'http://store.lemonsqueezy.com/checkout/hosted-1',
    'our own domain' => 'https://edugames.uz/checkout/hosted-1',
    // G-24 residual: a single-label match on the vendor domain accepted any merchant's
    // store, so a payment meant for this one could be taken by another seller entirely.
    'another merchant store on the vendor domain' => 'https://someone-else.lemonsqueezy.com/checkout/hosted-1',
    'vendor apex' => 'https://lemonsqueezy.com/checkout/hosted-1',
]);

it('publishes the renewing rail as auto-renewing on the checkout page', function (): void {
    config([
        'edugames.payments.providers_order' => ['paynet', 'lemon_squeezy'],
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.merchant_code' => 'paynet-merchant',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);

    $response = $this->actingAs($user)->get('/uz/checkout/panel')->assertOk();
    $providers = $response->viewData('providers');

    expect($providers)->toHaveKey('lemon_squeezy')
        ->and($providers['lemon_squeezy']['renews'])->toBeTrue()
        ->and($providers['paynet']['renews'])->toBeFalse();

    // The flag has to survive the serialization into the page, or the disclosure branch
    // that swaps "no automatic charges" for the renewal wording never sees it. `@js()`
    // hex-escapes the quotes.
    expect($response->getContent())->toContain(jsEscapedJson(['renews' => true]));

    // The recurring sentence itself has to ship with its two placeholders intact, or the
    // rail's disclosure renders the raw key instead of the charge it discloses.
    expect($response->getContent())
        ->toContain((string) Js::from(trans('billing.recurring_notice', [], 'uz'))->toHtml());
});

it('discloses the international rail markup as its own line on the checkout page', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $content = (string) $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->getContent();

    expect($content)
        ->toContain(e(__('billing.provider_service_fee', [], 'uz')))
        ->toContain(jsEscapedJson(['lemon_squeezy' => LemonSqueezyTestSupport::PLAN_PRICES['plus']['markup']]));
});

/**
 * The page may never deny an automatic charge it cannot rule out, so a provider payload
 * with no `renews` key must still read as renewing.
 */
it('treats a provider payload without a renews key as renewing', function (): void {
    config(['edugames.payments.providers_order' => ['lemon_squeezy']]);

    $this->app->instance(CheckoutService::class, new class(app(DailyAnalyticsService::class), app(IpLocationService::class), app(ClickCardTokenGateway::class), app(PaymentFailedMailService::class), app(PaymentEventRecorder::class), app(PlanPriceCampaignService::class), app(PaynetTariffService::class)) extends CheckoutService
    {
        public function providerOptions(): array
        {
            $options = parent::providerOptions();

            foreach (array_keys($options) as $code) {
                unset($options[$code]['renews']);
            }

            return $options;
        }
    });

    $user = User::factory()->create(['email_verified_at' => now()]);

    $content = (string) $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->getContent();

    expect($content)
        ->toContain(jsEscapedJson(['renews' => true]))
        ->not->toContain(jsEscapedJson(['renews' => false]));
});

it('refuses a checkout on the renewing rail without an explicit acceptance', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    LemonSqueezyTestSupport::fakeCheckoutApi();

    $this->actingAs($user)
        ->postJson('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'lemon_squeezy',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('accept_renewal_terms');

    expect(PaymentIntent::query()->count())->toBe(0)
        ->and(UserConsent::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('records the accepted offer version when the renewal terms are ticked', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    LemonSqueezyTestSupport::fakeCheckoutApi();

    $this->actingAs($user)
        ->post('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'lemon_squeezy',
            'accept_renewal_terms' => '1',
        ])
        ->assertRedirect(LemonSqueezyTestSupport::HOSTED_CHECKOUT_URL);

    $consent = UserConsent::query()->where('user_id', $user->getKey())->get();
    $intent = PaymentIntent::query()->latest('id')->firstOrFail();

    expect(PaymentIntent::query()->count())->toBe(1)
        ->and($consent)->toHaveCount(1)
        ->and($consent->first()->document)->toBe('offer')
        ->and($consent->first()->version)->toBe((string) config('legal.versions.offer'))
        ->and($consent->first()->accepted_via)->toBe('checkout_renewal')
        ->and($consent->first()->accepted_at)->not->toBeNull()
        // The evidence is also on the purchase it belongs to, which is what makes it
        // recordable for an account that already holds the shared row.
        ->and($intent->metadata['renewal_terms_acceptance']['accepted_via'] ?? null)->toBe('checkout_renewal');
});

/**
 * SEC-07: the shared consent row records only the first acceptance of a version, so an
 * account that accepted the offer at registration left the tick no evidence at all. The
 * evidence now rides on the purchase, and it is written after the intent exists so a
 * refused checkout records no acceptance.
 */
it('records the renewal acceptance on the purchase even when the account already accepted that offer version', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    LemonSqueezyTestSupport::fakeCheckoutApi();

    $version = (string) config('legal.versions.offer');
    UserConsent::query()->create([
        'user_id' => $user->getKey(),
        'document' => 'offer',
        'version' => $version,
        'accepted_at' => now()->subYear(),
        'accepted_via' => 'registration',
        'locale' => 'uz',
    ]);

    $this->actingAs($user)
        ->post('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'lemon_squeezy',
            'accept_renewal_terms' => '1',
        ])
        ->assertRedirect(LemonSqueezyTestSupport::HOSTED_CHECKOUT_URL);

    $consents = UserConsent::query()->where('user_id', $user->getKey())->get();
    $evidence = PaymentIntent::query()->latest('id')->firstOrFail()->metadata['renewal_terms_acceptance'] ?? null;

    expect($consents)->toHaveCount(1)
        // The registration act is not rewritten; the acceptance at checkout is its own record.
        ->and($consents->first()->accepted_via)->toBe('registration')
        ->and($evidence)->toBeArray()
        ->and($evidence['documents']['offer'] ?? null)->toBe($version)
        ->and($evidence['accepted_via'] ?? null)->toBe('checkout_renewal')
        ->and($evidence['locale'] ?? null)->toBe('uz')
        ->and($evidence['accepted_at'] ?? null)->not->toBeNull();
});

/**
 * SEC-02 / DB-01: an absent or inactive `payment_providers` row is not an activation. The
 * rail may not be offered, entered or charged until an operator flips `is_active`.
 */
it('offers nothing on this rail while the provider row is inactive', function (): void {
    config(['edugames.payments.providers_order' => ['lemon_squeezy']]);
    LemonSqueezyTestSupport::fakeCheckoutApi();

    $user = User::factory()->create(['email_verified_at' => now()]);

    foreach ([false, null] as $rowState) {
        $rowState === null
            ? PaymentProvider::query()->where('code', 'lemon_squeezy')->delete()
            : PaymentProvider::query()->where('code', 'lemon_squeezy')->update(['is_active' => false]);

        expect(app(CheckoutService::class)->providerOptions())->not->toHaveKey('lemon_squeezy');

        $this->actingAs($user)
            ->postJson('/uz/checkout', [
                'plan_code' => 'premium',
                'payment_method' => 'lemon_squeezy',
                'accept_renewal_terms' => '1',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_method');
    }

    expect(PaymentIntent::query()->count())->toBe(0)
        ->and(UserConsent::query()->count())->toBe(0);
    Http::assertNothingSent();
});

/**
 * SEC-02, the writer that made the read necessary: a signature-valid delivery for an unseeded
 * rail recreates the `payment_providers` row so the audit event has somewhere to hang. That
 * row is evidence, never an activation — an active one would list the rail on the checkout
 * page and let `Rule::in` admit `payment_method=lemon_squeezy`.
 */
it('recreates the provider row inactive when a webhook audits an unseeded rail', function (): void {
    config([
        'edugames.payments.providers_order' => ['paynet', 'lemon_squeezy'],
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.merchant_code' => 'paynet-merchant',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
    ]);
    LemonSqueezyTestSupport::fakeCheckoutApi();

    PaymentProvider::query()->where('code', 'lemon_squeezy')->delete();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        'sub-unseeded-1',
        ['status' => 'active'],
    ))->assertOk()->assertJsonPath('result', 'subscription_unmatched');

    $recreated = PaymentProvider::query()->where('code', 'lemon_squeezy')->sole();
    $storedFlag = DB::table('payment_providers')->where('code', 'lemon_squeezy')->value('is_active');

    expect((int) $storedFlag)->toBe(0)
        ->and((int) WebhookEvent::query()->latest('id')->firstOrFail()->provider_id)->toBe((int) $recreated->getKey());

    $user = User::factory()->create(['email_verified_at' => now()]);
    $providers = $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->viewData('providers');

    expect($providers)->toHaveKey('paynet')
        ->and($providers)->not->toHaveKey('lemon_squeezy')
        ->and(app(CheckoutService::class)->providerOptions())->not->toHaveKey('lemon_squeezy');

    $this->actingAs($user)
        ->postJson('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'lemon_squeezy',
            'accept_renewal_terms' => '1',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('payment_method');

    expect(PaymentIntent::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('asks no renewal acceptance on a local rail', function (): void {
    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.merchant_code' => 'paynet-merchant',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)
        ->post('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'paynet',
        ])
        ->assertRedirectContains('app.paynet.uz');

    expect(PaymentIntent::query()->count())->toBe(1)
        ->and(UserConsent::query()->count())->toBe(0);
});
