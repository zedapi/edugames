<?php

use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    activeLocalPaymentProviders();
    config()->set('organizations.enabled', true);
});

/**
 * @return array{owner: User, organization: Organization, licence: OrganizationSubscription, intent: PaymentIntent}
 */
function deferredCardRenewal(): array
{
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 3, [
        'current_period_starts_at' => now()->subMonths(11),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));
    $licence->forceFill(['seats_used' => 5])->save();

    $plan = OrganizationTestSupport::teamPlan();
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'paynet'], ['name' => 'Paynet', 'is_active' => true]);
    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'organization_subscription_id' => $licence->getKey(),
        'seats' => 3,
        'provider_id' => $provider->getKey(),
        'amount_minor' => 3 * 19_900_000,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['unit_price_minor' => 19_900_000, 'licence_action' => CheckoutService::LICENCE_ACTION_PURCHASE],
    ]);
    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'organization_subscription_id' => $licence->getKey(),
        'seats' => 3,
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 3 * 19_900_000,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-deferred-157', []);

    expect((string) data_get($intent->refresh()->metadata, 'licence_activation_error'))->toBe('seats_below_used');

    return ['owner' => $owner, 'organization' => $organization, 'licence' => $licence->refresh(), 'intent' => $intent];
}

it('tells the school manager on the console when a paid card renewal was deferred', function (string $page): void {
    ['owner' => $owner] = deferredCardRenewal();

    $this->actingAs($owner)
        ->get('/uz'.$page)
        ->assertOk()
        ->assertSee(__('organization.console.renewal_awaiting_review', [], 'uz'));
})->with([
    'overview' => ['/dashboard/organization'],
    'billing' => ['/dashboard/organization/billing'],
]);

it('keeps the deferred renewal notice through a later grant until our staff decide', function (): void {
    ['owner' => $owner, 'licence' => $licence] = deferredCardRenewal();

    $this->travel(1)->minutes();
    $licence->forceFill(['seats_used' => 1])->save();
    $this->seed(RolesAndPermissionsSeeder::class);
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    app(OrganizationLicenceService::class)->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), 3, 12, $staff->fresh());

    $this->actingAs($owner)
        ->get('/uz/dashboard/organization')
        ->assertOk()
        ->assertSee(__('organization.console.renewal_awaiting_review', [], 'uz'));

    $held = $licence->entries()->awaitingDecision()->sole();
    $held->payment->forceFill(['status' => 'refunded'])->save();
    app(OrganizationLicenceService::class)->decide($held, $staff->fresh(), false);

    $this->actingAs($owner)
        ->get('/uz/dashboard/organization')
        ->assertOk()
        ->assertDontSee(__('organization.console.renewal_awaiting_review', [], 'uz'));
});

it('shows no deferred renewal notice to a teacher or for a renewal that activated', function (): void {
    ['organization' => $organization, 'licence' => $deferred] = deferredCardRenewal();
    $deferred->forceFill(['seats_used' => 1])->save();
    $teacher = OrganizationTestSupport::member($organization, attributes: ['role' => OrganizationRole::Teacher->value]);
    app(SeatService::class)->activate($teacher);

    $this->actingAs($teacher->refresh()->user)
        ->get('/uz/dashboard/organization')
        ->assertOk()
        ->assertDontSee(__('organization.console.renewal_awaiting_review', [], 'uz'));

    $owner = User::factory()->create();
    $healthy = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($healthy, 3, ['current_period_starts_at' => now()->subMonth()]);
    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $owner->getKey(),
        'plan_id' => OrganizationTestSupport::teamPlan()->getKey(),
        'organization_subscription_id' => $licence->getKey(),
        'seats' => 3,
        'provider_id' => PaymentProvider::query()->where('code', 'paynet')->value('id'),
        'amount_minor' => 3 * 19_900_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'confirmed_at' => now(),
        'metadata' => ['licence_action' => CheckoutService::LICENCE_ACTION_PURCHASE],
    ]);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $owner->getKey(),
        'plan_id' => $intent->plan_id,
        'organization_subscription_id' => $licence->getKey(),
        'seats' => 3,
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $intent->provider_id,
        'amount_minor' => 3 * 19_900_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    expect(data_get($intent->metadata, 'licence_activation_error'))->toBeNull();

    $this->actingAs($owner)
        ->get('/uz/dashboard/organization')
        ->assertOk()
        ->assertDontSee(__('organization.console.renewal_awaiting_review', [], 'uz'));
});

it('keeps the deferred renewal notice and withholds the Buy prompt once the unrenewed licence has expired', function (string $page): void {
    ['owner' => $owner, 'licence' => $licence] = deferredCardRenewal();
    $licence->forceFill(['status' => OrganizationSubscriptionStatus::Expired->value, 'current_period_ends_at' => now()->subDay()])->save();

    expect($licence->organization->currentLicence())->toBeNull();

    $this->actingAs($owner)
        ->get('/uz'.$page)
        ->assertOk()
        ->assertSee(__('organization.console.renewal_awaiting_review', [], 'uz'))
        ->assertDontSee(__('organization.pricing.buy', [], 'uz'))
        ->assertDontSee(__('organization.console.overview.no_licence_description', [], 'uz'));
})->with([
    'overview' => ['/dashboard/organization'],
    'billing' => ['/dashboard/organization/billing'],
]);

it('still offers the Buy prompt on an expired licence with no held renewal', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 3, [
        'status' => OrganizationSubscriptionStatus::Expired->value,
        'current_period_starts_at' => now()->subYear(),
        'current_period_ends_at' => now()->subDay(),
    ]);

    $this->actingAs($owner)
        ->get('/uz/dashboard/organization')
        ->assertOk()
        ->assertSee(__('organization.pricing.buy', [], 'uz'))
        ->assertDontSee(__('organization.console.renewal_awaiting_review', [], 'uz'));
});
