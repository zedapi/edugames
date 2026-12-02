<?php

use App\Models\PaymentEvent;
use App\Models\Plan;
use App\Models\PlanProviderPrice;
use App\Models\User;
use App\Services\Billing\Providers\LemonSqueezyStoreCurrencyLedger;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

function ledger(): LemonSqueezyStoreCurrencyLedger
{
    return app(LemonSqueezyStoreCurrencyLedger::class);
}

/**
 * The currency of a Lemon Squeezy store is one store-wide setting an operator changes at the
 * provider, while `custom_price` is read in whatever this platform has configured. The
 * adapter's own check compares the intent against the configured value, so it passes while
 * the two have parted company: a soum intent would send 6 900 000 to a dollar store.
 */
it('refuses a checkout at a store whose observed currency contradicts the configured one', function (): void {
    ledger()->observe('default', 'USD');

    $user = User::factory()->create(['email_verified_at' => now()]);

    expect(fn () => LemonSqueezyTestSupport::startCheckout($user))->toThrow(ValidationException::class);

    $event = PaymentEvent::query()->where('event', PaymentEvent::STORE_CURRENCY_MISMATCH)->firstOrFail();

    expect((string) data_get($event->context, 'configured_currency'))->toBe('UZS')
        ->and((string) data_get($event->context, 'observed_currency'))->toBe('USD')
        ->and((string) data_get($event->context, 'reason'))->toBe('checkout_refused');

    Http::assertNothingSent();
});

it('lets a checkout through when the observation agrees with the configuration', function (): void {
    ledger()->observe('default', 'UZS');

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user);

    expect($intent->currency)->toBe('UZS')
        ->and(PaymentEvent::query()->where('event', PaymentEvent::STORE_CURRENCY_MISMATCH)->count())->toBe(0);
});

/**
 * An absent observation is not evidence of a disagreement. Refusing on one would mean a
 * provider outage, a fresh database or a never-run probe closes a live rail.
 */
it('lets a checkout through while nothing has been observed', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    expect(LemonSqueezyTestSupport::startCheckout($user)->currency)->toBe('UZS')
        ->and(ledger()->observed('default'))->toBeNull()
        ->and(ledger()->contradiction('default'))->toBeNull();
});

it('refuses the dollar store too when the provider says it sells soum', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);
    ledger()->observe(LemonSqueezyTestSupport::USD_STORE_KEY, 'UZS');

    $user = User::factory()->create(['email_verified_at' => now()]);

    expect(fn () => LemonSqueezyTestSupport::startCheckout($user))->toThrow(ValidationException::class);
});

it('records the provider answer for every store the check reads', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();
    Http::fake([
        'api.lemonsqueezy.com/v1/stores/'.LemonSqueezyTestSupport::USD_STORE_ID => Http::response([
            'data' => ['attributes' => ['currency' => 'USD']],
        ], 200),
        'api.lemonsqueezy.com/v1/stores/*' => Http::response([
            'data' => ['attributes' => ['currency' => 'UZS']],
        ], 200),
    ]);

    $this->artisan('billing:open-rail', ['--check' => true])->assertExitCode(0);

    expect(ledger()->observed('default'))->toBe('UZS')
        ->and(ledger()->observed(LemonSqueezyTestSupport::USD_STORE_KEY))->toBe('USD');
});

/**
 * The invariant monitor records its violations as payment events because a log line reaches
 * a file nobody opens; this probe is the only detector of a currency flip, so it does the
 * same rather than exiting non-zero into an unwatched cron.
 */
it('records a payment event when the check finds a contradiction', function (): void {
    Http::fake([
        'api.lemonsqueezy.com/v1/stores/*' => Http::response([
            'data' => ['attributes' => ['currency' => 'USD']],
        ], 200),
    ]);

    $this->artisan('billing:open-rail', ['--check' => true])->assertExitCode(1);

    $event = PaymentEvent::query()->where('event', PaymentEvent::STORE_CURRENCY_MISMATCH)->firstOrFail();

    expect((string) data_get($event->context, 'reason'))->toBe('probe')
        ->and((string) data_get($event->context, 'store_key'))->toBe('default')
        ->and(ledger()->observed('default'))->toBe('USD');
});

it('refuses to write a price in a currency the named store does not sell', function (array $options): void {
    LemonSqueezyTestSupport::configureUsdStore();

    $this->artisan('billing:set-provider-price', array_merge([
        'plan' => 'premium',
        'provider' => LemonSqueezyTestSupport::PROVIDER_CODE,
        '--confirm' => true,
    ], $options))->assertExitCode(1);

    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $row = PlanProviderPrice::forPlan((int) $plan->getKey(), LemonSqueezyTestSupport::PROVIDER_CODE);

    expect($row?->price_minor)->toBeNull()
        ->and($row?->currency)->toBeNull();
})->with([
    'dollars on the store that sells soum' => [['--price-minor' => 1199, '--currency' => 'USD', '--store-key' => 'default']],
    'soum on the store that sells dollars' => [['--price-minor' => 6_900_000, '--currency' => 'UZS', '--store-key' => LemonSqueezyTestSupport::USD_STORE_KEY]],
    // SEC-15: a row with no absolute price quotes the plan's soum, so moving only the store
    // writes the same incoherence without naming a currency the guard could read.
    'the store alone, on a row that carries no absolute price' => [['--store-key' => LemonSqueezyTestSupport::USD_STORE_KEY]],
]);

/**
 * SEC-15, the other half: clearing the pair on a row already at the dollar store leaves the
 * same relative row there, and the clearing write is the one that can still be refused.
 */
it('refuses clearing the absolute price of a row that sits on the dollar store', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);

    $this->artisan('billing:set-provider-price', [
        'plan' => 'premium',
        'provider' => LemonSqueezyTestSupport::PROVIDER_CODE,
        '--price-minor' => 'null',
        '--currency' => 'null',
        '--confirm' => true,
    ])->assertExitCode(1);

    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    expect(PlanProviderPrice::forPlan((int) $plan->getKey(), LemonSqueezyTestSupport::PROVIDER_CODE)?->price_minor)->toBe(1199);
});

/**
 * SEC-17. The column is `json` in production, so only a hand-written row reaches this, but the
 * ledger promises that an unreadable observation refuses nothing — and a `JsonException` out of
 * the model's cast would have refused every international checkout with no event naming why.
 */
it('reads an unreadable observation as no observation at all', function (): void {
    DB::table('app_settings')->insert([
        'group' => 'billing',
        'key' => 'lemon_squeezy_store_currency',
        'type' => 'json',
        'value' => '{"default": "US',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);

    expect(ledger()->observed('default'))->toBeNull()
        ->and(ledger()->contradiction('default'))->toBeNull()
        ->and(LemonSqueezyTestSupport::startCheckout($user)->currency)->toBe('UZS');
});

/**
 * SEC-18. The write takes the row's lock, and a writer that still loses the race records a
 * warning instead of aborting the check before it has reported any other rail.
 */
it('keeps an observation of every store it is given, one after another', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    ledger()->observe('default', 'UZS');
    ledger()->observe(LemonSqueezyTestSupport::USD_STORE_KEY, 'USD');
    ledger()->observe('default', 'UZS');

    expect(ledger()->observed('default'))->toBe('UZS')
        ->and(ledger()->observed(LemonSqueezyTestSupport::USD_STORE_KEY))->toBe('USD')
        ->and(DB::table('app_settings')->where('group', 'billing')->count())->toBe(1);
});
