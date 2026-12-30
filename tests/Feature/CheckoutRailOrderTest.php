<?php

use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\IpLocationService;
use App\Services\Billing\CheckoutService;
use App\Support\RequestCountry;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Http::preventStrayRequests();
    activeLocalPaymentProviders();
    LemonSqueezyTestSupport::configure();
});

/**
 * @param  array<string, array<string, mixed>>  $byIp
 */
function railOrderLookupReturns(array $byIp): void
{
    app()->instance(IpLocationService::class, new class($byIp) extends IpLocationService
    {
        /**
         * @param  array<string, array<string, mixed>>  $byIp
         */
        public function __construct(private readonly array $byIp) {}

        public function details(string $ipAddress): array
        {
            return $this->byIp[$ipAddress] ?? [];
        }
    });

    app()->forgetInstance(RequestCountry::class);
}

/**
 * @return array<int, string>
 */
function railOrderOffered(object $test, ?string $ip = null): array
{
    $response = $test->actingAs(User::factory()->create())
        ->withServerVariables($ip === null ? [] : ['REMOTE_ADDR' => $ip])
        ->get('/uz/checkout/panel')
        ->assertOk();

    return array_keys($response->viewData('providers'));
}

/**
 * @param  array<string, string>  $session
 */
function railOrderSelected(object $test, ?string $ip = null, array $session = []): string
{
    $response = $test->actingAs(User::factory()->create())
        ->withSession($session)
        ->withServerVariables($ip === null ? [] : ['REMOTE_ADDR' => $ip])
        ->get('/uz/checkout/panel')
        ->assertOk();

    return (string) $response->viewData('selectedProvider');
}

it('offers the checkout rails in the shipped order, with paynet last', function (): void {
    $response = $this->actingAs(User::factory()->create())
        ->get('/uz/checkout/panel')
        ->assertOk();

    expect(array_keys($response->viewData('providers')))
        ->toBe(['click', 'click_card', 'lemon_squeezy', 'paynet']);
});

it('leads with the international rail for a visitor resolved outside uzbekistan', function (): void {
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);

    expect(railOrderOffered($this, '203.0.113.7'))
        ->toBe(['lemon_squeezy', 'click', 'click_card', 'paynet']);
});

it('keeps every local rail offered and selectable to a visitor resolved outside uzbekistan', function (): void {
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);

    $user = User::factory()->create();
    $plan = App\Models\Plan::query()->where('code', 'plus')->firstOrFail();

    expect(railOrderOffered($this, '203.0.113.7'))
        ->toContain('click')
        ->toContain('click_card')
        ->toContain('paynet');

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post('/uz/checkout', ['plan_code' => $plan->code, 'payment_method' => 'click'])
        ->assertRedirect();
});

it('leaves a visitor resolved inside uzbekistan on the shipped order', function (): void {
    railOrderLookupReturns(['213.230.106.5' => ['country_code' => 'uz']]);

    expect(railOrderOffered($this, '213.230.106.5'))
        ->toBe(['click', 'click_card', 'lemon_squeezy', 'paynet']);
});

it('treats an unresolved country as uzbekistan', function (): void {
    railOrderLookupReturns(['198.51.100.9' => []]);

    expect(railOrderOffered($this, '198.51.100.9'))
        ->toBe(['click', 'click_card', 'lemon_squeezy', 'paynet']);
});

it('treats an absent address as uzbekistan', function (): void {
    railOrderLookupReturns([]);

    expect(railOrderOffered($this))
        ->toBe(['click', 'click_card', 'lemon_squeezy', 'paynet']);
});

it('keeps the shipped order for every country while the flag is off', function (): void {
    config(['edugames.payments.rail_order_by_country_enabled' => false]);
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);

    expect(railOrderOffered($this, '203.0.113.7'))
        ->toBe(['click', 'click_card', 'lemon_squeezy', 'paynet']);
});

it('pre-selects the international rail for a visitor resolved outside uzbekistan', function (): void {
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);

    expect(railOrderSelected($this, '203.0.113.7'))->toBe('lemon_squeezy');
});

it('pre-selects the configured rail for a visitor resolved inside uzbekistan', function (): void {
    railOrderLookupReturns(['213.230.106.5' => ['country_code' => 'uz']]);

    expect(railOrderSelected($this, '213.230.106.5'))->toBe('paynet');
});

it('pre-selects the configured rail for an unresolved country', function (): void {
    railOrderLookupReturns(['198.51.100.9' => []]);

    expect(railOrderSelected($this, '198.51.100.9'))->toBe('paynet');
});

it('pre-selects the configured rail for an absent address', function (): void {
    railOrderLookupReturns([]);

    expect(railOrderSelected($this))->toBe('paynet');
});

it('pre-selects the configured rail for every country while the flag is off', function (): void {
    config(['edugames.payments.rail_order_by_country_enabled' => false]);
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);

    expect(railOrderSelected($this, '203.0.113.7'))->toBe('paynet');
});

/**
 * The host overrides `payments.defaults.provider` to `click` in production, so the rail a
 * non-UZ visitor arrived on was click - 1 paid of 47 - not the file's paynet.
 */
it('replaces the production default rail for a non-uz visitor and keeps it for a uz one', function (): void {
    config(['edugames.payments.defaults.provider' => 'click']);
    railOrderLookupReturns([
        '203.0.113.7' => ['country_code' => 'de'],
        '213.230.106.5' => ['country_code' => 'uz'],
    ]);

    expect(railOrderSelected($this, '213.230.106.5'))->toBe('click')
        ->and(railOrderSelected($this, '203.0.113.7'))->toBe('lemon_squeezy');
});

it('keeps a named rail ahead of the country default', function (): void {
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);

    expect(railOrderSelected($this, '203.0.113.7', ['billing.selected_provider_code' => 'click']))
        ->toBe('click')
        ->and(app(CheckoutService::class)->checkoutDefaultProvider(null, 'click_card'))->toBe('click_card');
});

/**
 * A seat purchase is offered only the one-time rails, so the country preference may not
 * pre-select the self-renewing one there: the form would arrive on a rail it never lists.
 */
it('leaves the team seat form on a rail it actually offers for a non-uz visitor', function (): void {
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);

    $response = $this->actingAs(User::factory()->create())
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->get('/uz/checkout/team')
        ->assertOk();

    expect($response->viewData('defaultProvider'))->toBe('click')
        ->and(array_keys($response->viewData('providerOptions')))->toContain('click')->not->toContain('lemon_squeezy');
});

function railOrderDeactivateDefaultRail(): void
{
    PaymentProvider::query()
        ->where('code', (string) config('edugames.payments.defaults.provider'))
        ->update(['is_active' => false]);
}

/**
 * SEC-01: the country order reached `defaultProvider()`'s fallback through its only input, and
 * `quote()` takes that branch for an unnamed rail, so `checkout/promo` - where `payment_method`
 * is nullable - answered the international markup to a non-UZ caller: 9 600 000 against 6 900 000.
 */
it('quotes an unnamed rail at the local amount for a non-uz caller while the default rail is off', function (): void {
    railOrderDeactivateDefaultRail();
    railOrderLookupReturns([
        '203.0.113.7' => ['country_code' => 'de'],
        '213.230.106.5' => ['country_code' => 'uz'],
    ]);

    foreach (['203.0.113.7', '213.230.106.5'] as $ip) {
        $this->actingAs(User::factory()->create())
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/uz/checkout/promo', ['plan_code' => 'premium'])
            ->assertOk()
            ->assertJsonPath('amount_before_minor', 9600000)
            ->assertJsonPath('provider_markup_amount_minor', 0);
    }
});

/**
 * SEC-05: the fallback branch SEC-01 travelled through had no case of its own.
 */
it('resolves an absent rail from the configured order when the configured default is inactive', function (): void {
    railOrderDeactivateDefaultRail();

    expect(app(CheckoutService::class)->defaultProvider(null))->toBe('click');
});

/**
 * SEC-03: the seat form never lists the self-renewing rail, so it may not arrive on one.
 */
it('leaves the team seat form on a rail it offers while the default rail is off', function (): void {
    config()->set('organizations.enabled', true);
    railOrderDeactivateDefaultRail();
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);

    $response = $this->actingAs(User::factory()->create())
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->get('/uz/checkout/team')
        ->assertOk();

    expect($response->viewData('defaultProvider'))->toBe('click')
        ->and(array_keys($response->viewData('providerOptions')))
        ->toContain($response->viewData('defaultProvider'));
});

/**
 * SEC-02: the submit refuses the renewing rail to a buyer whose local paid period still holds
 * value, so the page may not arrive on it. The rail stays offered - only the default moves.
 */
it('keeps the pre-selection off the renewing rail while a local paid period holds value', function (): void {
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonths(2),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonths(2),
    ]);

    $response = $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->get('/uz/checkout/panel')
        ->assertOk();

    expect($response->viewData('selectedProvider'))->toBe('click')
        ->and(array_keys($response->viewData('providers')))->toContain('lemon_squeezy');

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post('/uz/checkout', ['plan_code' => 'premium', 'payment_method' => 'lemon_squeezy', 'accept_renewal_terms' => '1'])
        ->assertSessionHasErrors('payment_method');
});

/**
 * The other side of SEC-02's guard, with the fixture property that makes it observable: a free
 * period holds no value to forfeit, so the renewing rail is not refused and stays the
 * pre-selection. A granting period can never be worth nothing - `grantingAt()` requires
 * `current_period_ends_at` in the future - so the zero is the price, not the remainder.
 */
it('pre-selects the renewing rail for a free-tier visitor abroad', function (): void {
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'free')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'free',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonths(2),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonths(2),
    ]);

    $response = $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->get('/uz/checkout/panel')
        ->assertOk();

    expect($response->viewData('selectedProvider'))->toBe('lemon_squeezy');
});

/**
 * SEC-31 (folded onto rail_order): when lemon is closed, checkoutDefaultProvider must not
 * invent an international pre-selection just because the visitor is abroad — the first
 * available country-ordered rail that is not refused wins, falling back through defaultProvider.
 */
it('keeps the operator rail when the international one is closed and the default is not first in the order', function (): void {
    railOrderLookupReturns(['203.0.113.7' => ['country_code' => 'de']]);
    config([
        'edugames.payments.rail_order_by_country_enabled' => true,
        'edugames.payments.defaults.provider' => 'click',
        'edugames.payments.lemon_squeezy.signing_secret' => '',
    ]);

    expect(railOrderSelected($this, '203.0.113.7'))->toBe('click');
});
