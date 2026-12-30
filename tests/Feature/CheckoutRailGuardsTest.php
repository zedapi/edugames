<?php

use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Http::preventStrayRequests();
    config([
        'edugames.payments.defaults.provider' => 'paynet',
        'edugames.payments.providers_order' => ['paynet', 'click', 'click_card', 'lemon_squeezy'],
        'edugames.payments.paynet.basic_auth_username' => 'test-user',
        'edugames.payments.paynet.basic_auth_password' => 'test-pass',
        'edugames.payments.paynet.merchant_code' => 'test-merchant',
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.checkout_url' => 'https://my.click.uz/services/pay',
    ]);
    activeLocalPaymentProviders();
    LemonSqueezyTestSupport::configure();
});

function railGuardLocalSubscription(User $user, string $planCode, string $source = 'payment'): Subscription
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => $source,
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonths(2),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonths(2),
    ]);
}

/**
 * @return array{0: User, 1: \App\Models\OrganizationSubscription, 2: Plan, 3: array<string, mixed>}
 */
function railGuardTeamLicence(): array
{
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 3);
    $plan = OrganizationTestSupport::teamPlan();
    $quote = app(OrganizationQuoteService::class)->quote($plan, 3);

    return [$owner, $licence, $plan, $quote];
}

/**
 * @return array<string, mixed>
 */
function railGuardTeamPayload(string $paymentMethod): array
{
    return [
        'seats' => 10,
        'name' => 'Guarded School',
        'type' => 'school',
        'contact_phone' => '+998901234567',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'payment_method' => $paymentMethod,
    ];
}

/**
 * CR-02: the renewing rail credits nothing and starts a fresh provider-owned period, so a
 * local paid period with value left would be forfeited without disclosure. Both the
 * same-plan and the upgrade purchase forfeit it, so both are refused before any intent.
 */
it('refuses the renewing rail while a local paid period still has value', function (string $planCode): void {
    $this->freezeTime();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    $user = User::factory()->create(['email_verified_at' => now()]);
    railGuardLocalSubscription($user, 'premium');

    $thrown = null;

    try {
        app(CheckoutService::class)->createIntent($user, $planCode, 'lemon_squeezy', null);
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors()['payment_method'][0] ?? null)->toBe(__('billing.errors.local_period_unused'))
        ->and(PaymentIntent::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with(['premium', 'vip']);

/**
 * CR-03: a named rail is never swapped for whichever one happens to be available. An
 * unknown code and an inactive real one are refused on both service entries.
 */
it('refuses an unknown or inactive payment method instead of substituting an available rail', function (string $providerCode): void {
    PaymentProvider::query()->where('code', 'lemon_squeezy')->update(['is_active' => false]);
    $user = User::factory()->create(['email_verified_at' => now()]);
    [$owner, $licence, $plan, $quote] = railGuardTeamLicence();
    $checkout = app(CheckoutService::class);
    $personal = $organization = null;

    try {
        $checkout->createIntent($user, 'premium', $providerCode, null);
    } catch (ValidationException $exception) {
        $personal = $exception;
    }

    try {
        $checkout->createOrganizationIntent($owner, $licence, $plan, $quote, $providerCode);
    } catch (ValidationException $exception) {
        $organization = $exception;
    }

    expect($personal)->toBeInstanceOf(ValidationException::class)
        ->and($personal?->errors() ?? [])->toHaveKey('payment_method')
        ->and($organization)->toBeInstanceOf(ValidationException::class)
        ->and($organization?->errors() ?? [])->toHaveKey('payment_method')
        ->and(PaymentIntent::query()->count())->toBe(0);
})->with(['bogus', 'lemon_squeezy']);

it('rejects a team purchase on a rail the team page does not offer and creates nothing', function (string $paymentMethod): void {
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/checkout/team/select', ['seats' => 10, 'channel' => 'card'])
        ->assertRedirect();

    $this->actingAs($owner)
        ->postJson('/uz/checkout/team', railGuardTeamPayload($paymentMethod))
        ->assertStatus(422)
        ->assertJsonValidationErrors('payment_method');

    expect(PaymentIntent::query()->count())->toBe(0)
        ->and(Organization::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with(['bogus', 'lemon_squeezy']);

/**
 * SEC-06: a school buys seats once; a rail that charges the card again by itself carries
 * no renewal acceptance on the team form, so it is neither offered nor accepted.
 */
it('offers only one-time rails on the team checkout page', function (): void {
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    $owner = User::factory()->create();

    expect(app(CheckoutService::class)->providerOptions())->toHaveKey('lemon_squeezy');

    $this->actingAs($owner)
        ->get('/uz/checkout/team')
        ->assertOk()
        ->assertViewHas('providerOptions', fn (array $options): bool => ! array_key_exists('lemon_squeezy', $options)
            && ! array_key_exists('paynet', $options)
            && array_key_exists('click', $options));
});

it('refuses a team purchase on the renewing rail even while it is active', function (): void {
    LemonSqueezyTestSupport::fakeCheckoutApi();
    [$owner, $licence, $plan, $quote] = railGuardTeamLicence();

    expect(fn () => app(CheckoutService::class)->createOrganizationIntent($owner, $licence, $plan, $quote, 'lemon_squeezy'))
        ->toThrow(ValidationException::class);
    expect(PaymentIntent::query()->count())->toBe(0);
    Http::assertNothingSent();
});

/**
 * CR-04: the personal path voids its intent when the provider hand-off throws; the team
 * path left both rows pending forever.
 */
it('marks a team intent and its payment failed when the provider hand-off throws', function (): void {
    Mail::fake();
    [$owner, $licence, $plan, $quote] = railGuardTeamLicence();
    $checkout = app(CheckoutService::class);

    expect($checkout->isProviderAvailable('click'))->toBeTrue();
    config(['edugames.payments.click.checkout_url' => '']);

    $thrown = null;

    try {
        $checkout->createOrganizationIntent($owner, $licence, $plan, $quote, 'click');
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)
        ->and(PaymentIntent::query()->count())->toBe(1)
        ->and(PaymentIntent::query()->where('status', 'failed')->count())->toBe(1)
        ->and(Payment::query()->where('status', 'failed')->count())->toBe(1);
});

/**
 * CR-05: a quote names the rail it was asked for. Resolving through the default rail
 * stored another rail's markup on every provider-origin intent of an inactive rail.
 */
it('quotes the requested rail markup even while that provider row is inactive', function (): void {
    PaymentProvider::query()->where('code', 'lemon_squeezy')->update(['is_active' => false]);
    $user = User::factory()->create();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $markup = LemonSqueezyTestSupport::PLAN_PRICES['premium']['markup'];

    $quote = app(CheckoutService::class)->quote($premium, $user, null, 'lemon_squeezy');

    expect($quote['provider_code'])->toBe('lemon_squeezy')
        ->and($quote['provider_markup_amount_minor'])->toBe($markup)
        ->and($quote['amount_after_minor'])->toBe((int) $premium->price_minor + $markup);
});

/**
 * SEC-05 / SEC-11: only money the buyer paid converts into a discount. A zero-amount admin
 * grant is a synthetic payment, and its unused list value was still credited at checkout.
 * SEC-11 adds the second half: a credit of zero may not be announced as an `upgrade`, which
 * is the flag that restarts the period and forfeits the granted days.
 */
it('credits nothing for an admin-granted period on an upgrade', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => $now]);
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();

    $this->actingAs($admin);
    $granted = app(AdminSubscriptionManagementService::class)->createForUser($user, [
        'plan_id' => $premium->getKey(),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => $now->copy()->subDays(15)->toDateTimeString(),
        'ends_at' => $now->copy()->addDays(15)->toDateTimeString(),
    ]);
    $grantPayment = Payment::query()->where('subscription_id', $granted->getKey())->firstOrFail();

    expect($grantPayment->is_synthetic)->toBeTrue()
        ->and($grantPayment->amount_minor)->toBe(0);

    $quote = app(CheckoutService::class)->quote($vip, $user, null, 'paynet');

    expect($quote['change_type'])->toBe('upgrade_uncredited')
        ->and($quote['proration_credit_minor'])->toBe(0)
        ->and($quote['amount_after_minor'])->toBe((int) $vip->price_minor);
});

/**
 * SEC-13 / REG-01: the seat form named no rail, so an empty `payment_method` fell through to
 * whichever rail the platform defaults to — and a renewing default would take the money and
 * then die inside the top-up. The seat request now offers and demands the one-time rails.
 */
it('refuses a seat top-up that names no rail or a renewing one', function (?string $paymentMethod): void {
    config()->set('organizations.enabled', true);
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/seats', array_merge(
            ['added_seats' => 2],
            $paymentMethod === null ? [] : ['payment_method' => $paymentMethod],
        ))
        ->assertSessionHasErrors('payment_method');

    expect(PaymentIntent::query()->count())->toBe(0);
})->with([
    'absent field' => [null],
    'empty string' => [''],
    'renewing rail' => ['lemon_squeezy'],
    'unknown rail' => ['bogus'],
]);

it('names the one-time rails on the seat form', function (): void {
    config()->set('organizations.enabled', true);
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/billing')
        ->assertOk()
        ->assertViewHas('providerOptions', fn (array $options): bool => ! array_key_exists('lemon_squeezy', $options)
            && ! array_key_exists('paynet', $options)
            && array_key_exists('click', $options))
        ->assertSee('name="payment_method"', false);
});

/**
 * SEC-14: the school and its pending licence were committed before the rail was resolved, so a
 * rail refused at submit left both rows behind with no payment and no reversal.
 */
it('creates no school and no licence when the licence rail is refused at submit', function (): void {
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    $owner = User::factory()->create();

    $this->partialMock(CheckoutService::class, function ($mock): void {
        $mock->shouldReceive('resolveLicenceProvider')
            ->andThrow(ValidationException::withMessages([
                'payment_method' => __('billing.errors.provider_not_configured'),
            ]));
    });

    $this->actingAs($owner)
        ->post('/uz/checkout/team/select', ['seats' => 10, 'channel' => 'card'])
        ->assertRedirect();

    $this->actingAs($owner)
        ->postJson('/uz/checkout/team', railGuardTeamPayload('click'))
        ->assertStatus(422)
        ->assertJsonValidationErrors('payment_method');

    expect(Organization::query()->count())->toBe(0)
        ->and(OrganizationSubscription::query()->count())->toBe(0)
        ->and(PaymentIntent::query()->count())->toBe(0);
});

/**
 * SEC-07: the admin grant provider is a ledger label, never a checkout rail, so its row
 * is written inactive like every other row this code base creates.
 */
it('creates the admin grant provider row inactive', function (): void {
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($admin);
    app(AdminSubscriptionManagementService::class)->createForUser($user, [
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'admin',
    ]);

    expect(PaymentProvider::query()->where('code', 'admin_grant')->firstOrFail()->is_active)->toBeFalse();
});
