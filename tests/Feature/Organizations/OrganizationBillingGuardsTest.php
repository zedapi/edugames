<?php

use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    activeLocalPaymentProviders();
});

function seatedTeacher(): array
{
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);

    return [$organization, $licence->refresh(), $teacher, $member->refresh()];
}

function paidTeamIntent(User $owner, int $licenceId, int $seats, int $amountMinor): PaymentIntent
{
    $plan = OrganizationTestSupport::teamPlan();
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'paynet'], ['name' => 'Paynet', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'organization_subscription_id' => $licenceId,
        'seats' => $seats,
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['unit_price_minor' => intdiv($amountMinor, $seats)],
    ]);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'organization_subscription_id' => $licenceId,
        'seats' => $seats,
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    return $intent;
}

// 5. G1 — a personal purchase must not rewrite the seat row.
it('leaves the seat row untouched when a seated teacher pays for a personal plan', function (): void {
    [, $licence, $teacher, $member] = seatedTeacher();

    $seat = Subscription::query()->findOrFail($member->subscription_id);
    $before = [
        'plan_id' => $seat->plan_id,
        'organization_subscription_id' => $seat->organization_subscription_id,
        'ends_at' => $seat->current_period_ends_at?->toIso8601String(),
    ];

    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'paynet'], ['name' => 'Paynet', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $teacher->getKey(),
        'plan_id' => $plus->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => (int) $plus->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => [],
    ]);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-1', []);

    $seat->refresh();

    expect($seat->plan_id)->toBe($before['plan_id'])
        ->and($seat->organization_subscription_id)->toBe($before['organization_subscription_id'])
        ->and($seat->current_period_ends_at?->toIso8601String())->toBe($before['ends_at'])
        ->and($licence->refresh()->seats_used)->toBe(1);
});

// G5 — the personal checkout is blocked outright for a seated teacher.
it('blocks a personal checkout while the account holds an organization seat', function (): void {
    [, , $teacher] = seatedTeacher();

    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $quote = app(CheckoutService::class)->quote($plus, $teacher, null, 'paynet');

    expect($quote['change_type'])->toBe('blocked');

    app(CheckoutService::class)->createIntent($teacher, 'plus', 'paynet', null);
})->throws(Illuminate\Validation\ValidationException::class);

// 6. G3 — the renewal scheduler never returns a seat row.
it('excludes organization seat subscriptions from the renewal scheduler', function (): void {
    [, , , $member] = seatedTeacher();

    Subscription::query()->whereKey($member->subscription_id)->update([
        'auto_renew' => true,
        'payment_method_id' => 1,
        'current_period_ends_at' => now()->addHours(2),
    ]);

    $due = app(CheckoutService::class)->subscriptionsDueForRenewal();

    expect($due->pluck('id')->all())->not->toContain($member->subscription_id);
});

// 7. G4 — the team plan must not collide with vip on the legacy amount resolver.
it('still resolves a legacy provider payment to vip once the team plan is public at the same price', function (): void {
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $team = OrganizationTestSupport::teamPlan();
    // The collision is set here rather than read from the catalog: the two list prices
    // parted when the personal plans were raised, and a test that asserted they still
    // matched would stop exercising the filter the moment they differ again.
    $team->forceFill(['is_public' => true, 'price_minor' => (int) $vip->price_minor])->save();

    expect((int) $team->price_minor)->toBe((int) $vip->price_minor);

    $resolved = app(CheckoutService::class)->resolveActivePublicPlanByExactAmountMinor((int) $vip->price_minor);

    expect($resolved?->code)->toBe('vip');
});

// 4. confirmPaid on a team intent.
it('activates the licence and the owner seat without creating a personal subscription', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $plan = OrganizationTestSupport::teamPlan();
    $quote = app(OrganizationQuoteService::class)->quote($plan, 3);

    $licence = app(App\Services\Organizations\OrganizationLicenceService::class)
        ->createPending($organization, $plan, $quote, 'card');

    $intent = paidTeamIntent($owner, (int) $licence->getKey(), 3, (int) $quote['total_gross_minor']);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-team-1', []);

    $licence->refresh();
    $ownerSeat = Subscription::query()->where('user_id', $owner->getKey())->firstOrFail();

    expect($licence->status->value)->toBe('active')
        ->and($licence->active_organization_id)->toBe((int) $organization->getKey())
        ->and($licence->seats_used)->toBe(1)
        ->and($ownerSeat->organization_subscription_id)->toBe((int) $licence->getKey())
        ->and($ownerSeat->source)->toBe('organization')
        ->and(Subscription::query()->where('user_id', $owner->getKey())->whereNull('organization_subscription_id')->count())->toBe(0)
        ->and($intent->refresh()->subscription_id)->toBeNull();
});

// 2. Tampering — a client amount never reaches the intent.
it('writes only the server computed gross total to the payment intent', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $plan = OrganizationTestSupport::teamPlan();
    $plan->forceFill(['is_public' => true])->save();

    config()->set('organizations.enabled', true);

    $this->actingAs($owner)
        ->post('/uz/checkout/team/select', ['seats' => 10, 'channel' => 'card'])
        ->assertRedirect();

    $response = $this->actingAs($owner)->post('/uz/checkout/team', [
        'seats' => 10,
        'amount_minor' => 1,
        'unit_price_minor' => 1,
        'discount_bp' => 9000,
        'name' => 'Tampered School',
        'type' => 'school',
        'contact_phone' => '+998901234567',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'payment_method' => 'paynet',
    ]);

    $response->assertRedirect();

    $intent = PaymentIntent::query()->whereNotNull('organization_subscription_id')->latest('id')->firstOrFail();

    expect($intent->amount_minor)->toBe(179_100 * 100 * 10)
        ->and($intent->seats)->toBe(10);
});

// G6 — an admin cannot edit a seat row through the admin subscription service.
it('refuses an admin edit on a subscription owned by an organization licence', function (): void {
    [, , , $member] = seatedTeacher();

    $seat = Subscription::query()->findOrFail($member->subscription_id);
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($admin, 'admin');

    app(App\Services\Billing\AdminSubscriptionManagementService::class)->update($seat, [
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
    ]);
})->throws(Illuminate\Validation\ValidationException::class);
