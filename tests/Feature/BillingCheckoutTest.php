<?php

use App\Models\Notification;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
});

it('lists paid game sets in the checkout with the same monthly and unlimited copy as the pricing page', function () {
    $user = User::factory()->create();

    $content = $this->actingAs($user)->get('/en/checkout/panel')->assertOk()->getContent();

    expect($content)->toContain(__('pricing.features_unlimited.game_set', [], 'en'))
        ->and(str_replace('\\', '', $content))->toContain(__('pricing.features_monthly.game_set', ['count' => 25], 'en'))
        ->and(str_replace('\\', '', $content))->toContain(__('pricing.features_monthly.game_set', ['count' => 100], 'en'))
        ->and($content)->toContain(__('pricing.feature_details.game_set_questions', ['count' => 60], 'en'));

    foreach ([15, 40] as $count) {
        expect($content)->not->toContain(__('pricing.features.game_set', ['count' => $count], 'en'));
    }
});

it('renders checkout with quarterly plan and paynet selected by default', function () {
    $user = User::factory()->create();

    $content = $this->actingAs($user)
        ->get('/uz/checkout/panel')
        ->assertOk()
        ->assertSee(__('billing.checkout_heading'))
        ->assertSee(__('billing.checkout_tagline'))
        ->assertSee('PREMIUM')
        ->assertSee('Paynet')
        ->getContent();

    // Every mark on checkout belongs to an open rail's own card (O-119): with only the
    // local rails open the page may not advertise a card no rail accepts.
    expect(str_replace('\\', '', $content))
        ->toContain('images/payments/paynet.svg')
        ->toContain('images/payments/uzcard-humo.webp')
        ->not->toContain('images/payments/lemon-squeezy.png')
        ->not->toContain('images/payments/master-card.png')
        ->not->toContain('images/payments/visa.svg');
});

it('names the international card rail on checkout only while that rail is open', function () {
    config([
        'edugames.payments.lemon_squeezy.api_url' => 'https://api.lemonsqueezy.test/v1',
        'edugames.payments.lemon_squeezy.api_key' => 'test-lemon-key',
        'edugames.payments.lemon_squeezy.signing_secret' => 'test-lemon-secret',
        'edugames.payments.lemon_squeezy.store_id' => '426900',
    ]);
    \App\Models\PaymentProvider::query()->updateOrCreate(
        ['code' => 'lemon_squeezy'],
        ['name' => 'Lemon Squeezy', 'is_active' => true],
    );

    $content = $this->actingAs(User::factory()->create())
        ->get('/uz/checkout/panel')
        ->assertOk()
        ->getContent();

    expect(str_replace('\\', '', $content))
        ->toContain('images/payments/lemon-squeezy.png')
        ->toContain(__('billing.providers.lemon_squeezy.checkout_title'))
        ->toContain('Mastercard');
});

it('shows the uzcard humo logo for the click card provider option payload', function () {
    $options = app(CheckoutService::class)->providerOptions();

    expect($options['click_card']['logo'] ?? null)->toBe('images/payments/uzcard-humo.webp');
});

it('confirms only the selected plan in the dialog without repeating the plan selector', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->withSession(['billing.selected_plan_code' => 'premium'])
        ->get('/uz/checkout/panel')
        ->assertOk()
        ->assertSee(__('billing.checkout_heading'))
        ->assertSee(__('billing.have_promo'));

    // The pricing comparison lives on the page behind the dialog; the dialog must not
    // re-render a selectable plan grid or per-plan radios.
    expect($response->getContent())
        ->not->toContain('name="plan_code" value="plus"')
        ->not->toContain('name="plan_code" value="vip"');
});

it('renders promo helper text with sample placeholder', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/checkout/panel')
        ->assertOk()
        // Promo is now a disclosure ("Have a promo code?") rather than an always-visible hint.
        ->assertSee(__('billing.have_promo'))
        ->assertSee('placeholder="'.__('billing.promo_placeholder').'"', false);
});

it('keeps the checkout summary column shrinkable so the promo panel cannot clip on mobile', function () {
    $styles = file_get_contents(resource_path('css/materials.css'));

    expect($styles)
        // Grid items default to min-width:auto; without this the summary column keeps the
        // promo input's intrinsic width and is clipped by the app shell below ~414px.
        ->toMatch('/\.checkout-shell > \*\s*\{\s*min-width:\s*0;/')
        ->toMatch('/\.checkout-promo__input\s*\{[^}]*min-width:\s*0;/')
        ->toMatch('/\.checkout-promo__apply\s*\{[^}]*flex:\s*0 0 auto;/');
});

it('restores the provider chosen on a previous checkout attempt', function () {
    config([
        'edugames.payments.click.service_id' => 'click-service',
        'edugames.payments.click.merchant_id' => 'click-merchant',
        'edugames.payments.click.checkout_url' => 'https://click.example/pay',
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['billing.selected_provider_code' => 'click'])
        ->get('/uz/checkout/panel')
        ->assertOk()
        ->assertSee("initialProvider: 'click'", false);
});

it('drops the cached paid plan catalog when a plan price changes', function () {
    $checkout = app(CheckoutService::class);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    expect((int) $checkout->paidPlans()->firstWhere('code', 'premium')->price_minor)
        ->toBe((int) $plan->price_minor);

    $plan->forceFill(['price_minor' => (int) $plan->price_minor + 500_000])->save();

    // A stale catalog would quote and charge a price the pricing page no longer shows.
    expect((int) $checkout->paidPlans()->firstWhere('code', 'premium')->price_minor)
        ->toBe((int) $plan->price_minor);
});

it('keeps the payment history copy handler valid JavaScript', function () {
    $historyView = file_get_contents(resource_path('views/pages/billing/history.blade.php'));

    expect($historyView)
        ->toContain("message: @js(__('support.copy_action')) + ': ' + value")
        ->not->toContain("@js(__('support.copy_action')).': '");
});

it('keeps the payment history receipt action a labelled download link', function () {
    $historyView = file_get_contents(resource_path('views/pages/billing/history.blade.php'));

    expect($historyView)
        ->toContain('<x-menu.icon name="download" class="h-4 w-4" aria-hidden="true" />')
        ->toMatch("/<x-menu\\.icon name=\"download\"[^>]*\\/>\\s*\\{\\{ __\\('billing\\.receipt\\.download'\\) \\}\\}\\s*<\\/a>/");
});

it('stores selected plan through backend without checkout query string', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/pricing')
        ->assertOk()
        ->assertSee('/uz/checkout/select', false)
        ->assertDontSee('/uz/checkout?plan=', false);

    $this->actingAs($user)
        ->post('/uz/checkout/select', ['plan_code' => 'vip'])
        ->assertRedirect('/uz/pricing?plan=vip&checkout=open')
        ->assertSessionHas('billing.selected_plan_code', 'vip');
});

it('does not expose retired global pay checkout options or promo quotes', function () {
    $user = User::factory()->create();

    $checkout = app(CheckoutService::class);
    $options = $checkout->providerOptions();

    expect($options)->not->toHaveKey('global_pay');

    $this->actingAs($user)
        ->get('/uz/checkout/panel')
        ->assertOk()
        ->assertDontSee('Global Pay')
        ->assertDontSee('Visa / Mastercard');

    $this->actingAs($user)
        ->postJson('/uz/checkout/promo', [
            'plan_code' => 'premium',
            'payment_method' => 'global_pay',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('payment_method');
});

it('rejects promo codes shorter than five characters', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/uz/checkout/promo', [
            'plan_code' => 'premium',
            'payment_method' => 'paynet',
            'promo_code' => 'AB12',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('promo_code');
});

it('activates subscription through a fully discounted promo without provider secrets', function () {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $promo = PromoCode::query()->create([
        'code' => 'FREE10',
        'type' => 'percent',
        'value_minor' => 10000,
        'currency' => 'UZS',
        'max_uses' => 10,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);
    $promo->plans()->attach($plan);

    $this->actingAs($user)
        ->post('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'paynet',
            'promo_code' => 'FREE10',
        ])
        ->assertRedirect('/uz/payments');

    expect(Payment::query()->where('user_id', $user->id)->where('status', 'paid')->count())->toBe(1);
    expect(Subscription::query()->where('user_id', $user->id)->where('status', 'active')->count())->toBe(1);
    expect(PromoCodeRedemption::query()->where('user_id', $user->id)->where('code', 'FREE10')->count())->toBe(1);

    // A first paid period is "started", and it names the date it runs to: the buyer is never
    // told "activated or extended" when the activation branch already knows which one ran.
    $notice = Notification::query()->where('message_key', 'notifications.billing.payment_success_started_message')->sole();
    $subscription = Subscription::query()->where('user_id', $user->id)->sole();

    expect($notice->params['plan'])->toBe('PREMIUM')
        ->and($notice->params['expire_date'])->toBe($subscription->current_period_ends_at->format('d.m.Y'))
        ->and($notice->params['previous_expire_date'])->toBe('')
        ->and($notice->message)->toBe(__('notifications.billing.payment_success_started_message', $notice->params, $user->preferredLocale()));
});

/**
 * Regression: a second paid period on a running subscription moves the end date, and the
 * buyer is told which date it moved from. The one message that covered both branches said
 * "activated or added to your existing period" and named neither.
 */
it('tells an extending buyer the period it moved from and to', function () {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    PromoCode::query()->create([
        'code' => 'FREE10',
        'type' => 'percent',
        'value_minor' => 10000,
        'currency' => 'UZS',
        'max_uses' => 10,
        'per_user_limit' => 2,
        'is_active' => true,
    ]);

    $buy = fn () => $this->actingAs($user)
        ->post('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'paynet',
            'promo_code' => 'FREE10',
        ])
        ->assertRedirect('/uz/payments');

    $buy();
    $firstEnd = Subscription::query()->where('user_id', $user->id)->sole()->current_period_ends_at;

    $buy();
    $secondEnd = Subscription::query()->where('user_id', $user->id)->sole()->current_period_ends_at;

    $notice = Notification::query()
        ->where('message_key', 'notifications.billing.payment_success_extended_message')
        ->sole();

    expect($secondEnd->greaterThan($firstEnd))->toBeTrue()
        ->and($notice->params['previous_expire_date'])->toBe($firstEnd->format('d.m.Y'))
        ->and($notice->params['expire_date'])->toBe($secondEnd->format('d.m.Y'))
        ->and($notice->params['previous_expire_date'])->not->toBe($notice->params['expire_date']);
});
/**
 * Regression: the success page told the buyer only the plan and the rail. It now names the
 * date the access runs to and the payment's own reference, and a fully discounted purchase
 * still shows its total — Money::fromMinor(0) is the string "0", which @if treats as false.
 */
it('names the period, the reference and a zero total on the payment result page', function () {
    $user = User::factory()->create();
    $checkout = app(CheckoutService::class);

    PromoCode::query()->create([
        'code' => 'FREE10',
        'type' => 'percent',
        'value_minor' => 10000,
        'currency' => 'UZS',
        'max_uses' => 10,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->post('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'paynet',
            'promo_code' => 'FREE10',
        ])
        ->assertRedirect('/uz/payments');

    $intent = \App\Models\PaymentIntent::query()->where('user_id', $user->id)->sole();
    $subscription = Subscription::query()->where('user_id', $user->id)->sole();

    $content = $this->actingAs($user)
        ->get('/uz/payments/return/paynet?intent='.$intent->public_id)
        ->assertOk()
        ->getContent();

    // assertSee() alone proves nothing here: the notification bell in the header renders the
    // same wording and the sidebar badge renders the same date, so a deleted summary row
    // still reads as present. Each row is pinned to its own <dt>/<dd> pair instead.
    // e() because Blade escapes the apostrophe in labels such as "To'lov ID".
    $row = fn (string $label, string $value): string => '/'.preg_quote(e($label), '/')
        .'<\/dt>.{0,400}?>\s*'.preg_quote(e($value), '/').'\s*<\/dd>/s';

    expect($content)
        ->toMatch($row(__('billing.result.valid_until'), $subscription->current_period_ends_at->format('d.m.Y')))
        ->toMatch($row(__('billing.result.payment_id'), $intent->payment->displayReference()))
        // The zero total is the row that used to vanish: "0" is falsy to @if.
        ->toMatch('/'.preg_quote(e(__('billing.total')), '/').'<\/dt>.{0,400}?>\s*0\x{A0}/su')
        ->toContain(__('billing.result.unlocked_title'));
});
it('uses username-based bindings for outbound click, click_card, and paynet checkout payloads', function () {
    $user = User::factory()->create([
        'username' => 'checkout_binding_user',
    ]);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.merchant_id' => 'merchant-1',
        'edugames.payments.click.card_widget_script_url' => 'https://my.click.uz/pay/checkout.js',
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.merchant_code' => 'paynet-merchant',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
    ]);

    $checkout = app(CheckoutService::class);

    $click = $checkout->createIntent($user, 'premium', 'click', null);
    parse_str((string) parse_url((string) $click['checkout']['url'], PHP_URL_QUERY), $clickQuery);

    expect($clickQuery['merchant_trans_id'] ?? null)->toBe($user->username)
        ->and($clickQuery['transaction_param'] ?? null)->toBe($user->username)
        ->and($clickQuery['order_id'] ?? null)->toBe($user->username)
        ->and($clickQuery['account'] ?? null)->toBe($user->username)
        ->and($clickQuery['username'] ?? null)->toBe($user->username)
        ->and(data_get($click['intent']->fresh()->metadata, 'provider_binding.merchant_trans_id'))->toBe($user->username)
        ->and(data_get($click['intent']->fresh()->metadata, 'provider_binding.transaction_param'))->toBe($user->username)
        ->and(data_get($click['intent']->fresh()->metadata, 'provider_binding.order_id'))->toBe($user->username);

    $clickCard = $checkout->createIntent($user, 'premium', 'click_card', null);

    expect($clickCard['checkout']['type'] ?? null)->toBe('widget')
        ->and(data_get($clickCard['checkout'], 'payload.merchant_trans_id'))->toBe($user->username)
        ->and(data_get($clickCard['checkout'], 'payload.transaction_param'))->toBe($user->username)
        ->and(data_get($clickCard['checkout'], 'payload.order_id'))->toBe($user->username)
        ->and(data_get($clickCard['checkout'], 'payload.account'))->toBe($user->username)
        ->and(data_get($clickCard['checkout'], 'payload.username'))->toBe($user->username)
        ->and(data_get($clickCard['intent']->fresh()->metadata, 'provider_binding.merchant_trans_id'))->toBe($user->username);

    $paynet = $checkout->createIntent($user, 'premium', 'paynet', null);
    parse_str((string) parse_url((string) $paynet['checkout']['url'], PHP_URL_QUERY), $paynetQuery);

    expect($paynetQuery['order_id'] ?? null)->toBe($user->username)
        ->and($paynetQuery['account'] ?? null)->toBe($user->username)
        ->and($paynetQuery['username'] ?? null)->toBe($user->username)
        ->and(data_get($paynet['intent']->fresh()->metadata, 'provider_binding.order_id'))->toBe($user->username)
        ->and(data_get($paynet['intent']->fresh()->metadata, 'provider_binding.account'))->toBe($user->username)
        ->and(data_get($paynet['intent']->fresh()->metadata, 'provider_binding.username'))->toBe($user->username);
});

it('stores seeded master prices and promo values as minor-unit integers', function () {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $promo = PromoCode::query()->create([
        'code' => 'FIXED19999',
        'type' => 'fixed',
        'value_minor' => 1999900,
        'currency' => 'UZS',
        'per_user_limit' => 1,
        'is_active' => true,
    ]);

    expect($plan->price_minor)->toBe(4800000)
        ->and(Money::fromMinor($plan->price_minor))->toBe('48 000')
        ->and($promo->value_minor)->toBe(1999900)
        ->and(Money::fromMinor($promo->value_minor))->toBe('19 999')
        ->and(Money::toMinor('19999'))->toBe(1999900);
});

/**
 * Regression: createIntent() wrote the `checkout` metadata from a model instance
 * captured before providerCheckout() ran, so the array merge replayed the stale
 * metadata and silently discarded the username binding that the checkout step
 * had just persisted. Webhook matching reads `provider_binding`, so the stored
 * binding must stay identical to what was actually sent to the provider.
 */
it('persists the same provider binding it sent to the provider', function (string $provider, array $bindingKeys): void {
    $user = User::factory()->create(['username' => 'binding_survivor']);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.merchant_id' => 'merchant-1',
        'edugames.payments.click.card_widget_script_url' => 'https://my.click.uz/pay/checkout.js',
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.merchant_code' => 'paynet-merchant',
    ]);

    $result = app(CheckoutService::class)->createIntent($user, 'premium', $provider, null);
    $stored = data_get($result['intent']->fresh()->metadata, 'provider_binding');

    $sent = [];
    if (($result['checkout']['type'] ?? '') === 'widget') {
        $sent = (array) data_get($result['checkout'], 'payload');
    } else {
        parse_str((string) parse_url((string) $result['checkout']['url'], PHP_URL_QUERY), $sent);
    }

    foreach ($bindingKeys as $key) {
        expect($stored[$key] ?? null)
            ->toBe($user->username, "stored provider_binding.{$key} must be the username")
            ->and($sent[$key] ?? null)
            ->toBe($user->username, "outbound {$key} must be the username");
    }

    // The checkout metadata written afterwards must be additive, not a replay.
    expect(data_get($result['intent']->fresh()->metadata, 'checkout.provider'))->toBe($provider);
})->with([
    ['click', ['merchant_trans_id', 'transaction_param', 'order_id', 'account', 'username']],
    ['click_card', ['merchant_trans_id', 'transaction_param', 'order_id', 'account', 'username']],
    ['paynet', ['order_id', 'account', 'username']],
]);

it('sends checkout amount in the unit each provider webhook validates', function (string $provider, string $expectedAmount, int $expectedMinor): void {
    $user = User::factory()->create(['username' => 'amount_unit_user']);
    Plan::query()->where('code', 'plus')->firstOrFail()->forceFill(['price_minor' => 12345])->save();

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.merchant_id' => 'merchant-1',
        'edugames.payments.click.card_widget_script_url' => 'https://my.click.uz/pay/checkout.js',
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.merchant_code' => 'paynet-merchant',
    ]);

    $result = app(CheckoutService::class)->createIntent($user, 'plus', $provider, null);

    if (($result['checkout']['type'] ?? '') === 'widget') {
        $sent = (array) data_get($result['checkout'], 'payload');
    } else {
        parse_str((string) parse_url((string) $result['checkout']['url'], PHP_URL_QUERY), $sent);
    }

    expect((string) ($sent['amount'] ?? ''))->toBe($expectedAmount)
        ->and((int) $result['intent']->fresh()->amount_minor)->toBe($expectedMinor);
})->with([
    // A Click rail answers `Prepare` in whole soum and the binding check compares the exact
    // minor figure, so the quote floors the tiyin away rather than charging an amount the
    // callback can never match; Paynet carries its amount in tiyin and keeps them.
    ['click', '123', 12300],
    ['click_card', '123', 12300],
    ['paynet', '12345', 12345],
]);

it('keeps the record-facing provider name out of the checkout panel copy', function () {
    $service = app(CheckoutService::class);

    expect($service->providerOptions()['click_card']['title'] ?? null)
        ->toBe(__('billing.providers.click_card.title'))
        ->and($service->providerOptions()['click_card']['description'] ?? null)
        ->toBe(__('billing.providers.click_card.description'))
        ->and($service->checkoutProviderOptions()['click_card']['title'] ?? null)
        ->toBe(__('billing.providers.click_card.checkout_title'))
        ->and($service->checkoutProviderOptions()['click_card']['caption'] ?? null)
        ->toBe(__('billing.providers.click_card.checkout_caption'));
});

it('leaves the one-time team rails on the record-facing provider names', function () {
    $options = app(CheckoutService::class)->oneTimeProviderOptions();

    expect($options['click_card']['title'] ?? null)->toBe(__('billing.providers.click_card.title'))
        ->and($options['paynet']['title'] ?? null)->toBe(__('billing.providers.paynet.title'));
});
