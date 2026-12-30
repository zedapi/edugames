<?php

use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationMember;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);

    // The seat form names its rail (SEC-13), so a one-time rail has to be configured
    // before the licence guard below it can be reached at all.
    config([
        'edugames.payments.defaults.provider' => 'paynet',
        'edugames.payments.providers_order' => ['paynet', 'click'],
        'edugames.payments.paynet.checkout_url' => 'https://checkout.paynet.uz/pay',
        'edugames.payments.paynet.basic_auth_username' => 'test-user',
        'edugames.payments.paynet.basic_auth_password' => 'test-pass',
        'edugames.payments.paynet.merchant_code' => 'test-merchant',
    ]);
    activeLocalPaymentProviders(['paynet', 'click']);
});

function remediationApiHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/dashboard/organization/members',
    ];
}

function remediationInvite(Organization $organization, string $email, OrganizationRole $role = OrganizationRole::Teacher): array
{
    $issued = app(InviteService::class)->issue($organization, [$email], $role, $organization->owner);

    return [$issued[0]['invite'], $issued[0]['token']];
}

// SEC-01. The token is a delivery mechanism, not an identity: a forwarded link must
// not seat a stranger, and an admin-role invite would hand them the school with it.
it('refuses an invite redeemed by an account it was not addressed to', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    [$invite, $token] = remediationInvite($organization, 'invited@example.test', OrganizationRole::Admin);

    $stranger = User::factory()->create(['email' => 'stranger@example.test']);

    $this->actingAs($stranger)
        ->post('/uz/organizations/join/'.$token)
        ->assertForbidden();

    expect($invite->fresh()->status)->toBe(OrganizationInvite::STATUS_PENDING)
        ->and(OrganizationMember::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $stranger->getKey())
            ->exists())->toBeFalse();
});

it('still redeems the invite for the account it was addressed to', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $teacher = User::factory()->create(['email' => 'invited@example.test']);
    [$invite, $token] = remediationInvite($organization, 'INVITED@example.test');

    $this->actingAs($teacher)
        ->post('/uz/organizations/join/'.$token)
        ->assertRedirect();

    expect($invite->fresh()->status)->toBe(OrganizationInvite::STATUS_ACCEPTED)
        ->and(OrganizationMember::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $teacher->getKey())
            ->value('seat_status'))->toBe(SeatStatus::Active);
});

// SEC-02. The membership branch of `update` had no platform-side caller, so it only
// ever reached the admin panel — where the form exposes `owner_user_id`.
it('keeps an organization admin with panel access from editing the organization record', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $admin = User::factory()->create();
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $admin, [
        'role' => OrganizationRole::Admin->value,
    ]));

    expect(Gate::forUser($admin->fresh())->allows('update', $organization))->toBeFalse()
        ->and(Gate::forUser($admin->fresh())->allows('transferOwnership', $organization))->toBeFalse();
});

// SEC-03. `addSeats()` refuses a licence that is not usable, but only after the
// provider has captured, and `confirmPaid()` swallows that refusal into a log.
it('refuses a seat top-up on a licence that is no longer usable', function (): void {
    $organization = OrganizationTestSupport::organization();

    // Still access-granting on paper — this is the window between the period ending and
    // the hourly sweep, which is exactly where `currentLicence()` still returns the row
    // while `isUsable()` refuses it.
    $licence = OrganizationTestSupport::licence($organization, 5, [
        'status' => OrganizationSubscriptionStatus::Active->value,
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
    ]);

    expect($licence->grantsAccess())->toBeTrue()
        ->and($licence->isUsable())->toBeFalse();

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/seats', ['added_seats' => 2, 'payment_method' => 'click'])
        ->assertStatus(409);

    expect(PaymentIntent::query()->count())->toBe(0);
});

// SEC-04. The role change committed before the seat action, so a conflict answered
// with the privilege already granted.
it('rolls the role change back when the json seat action is refused', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);
    app(SeatService::class)->activate($member);

    $this->actingAs($organization->owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->withHeaders(remediationApiHeaders())
        ->patchJson("/api/v1/organizations/{$organization->uuid}/members/{$member->getKey()}", [
            'role' => OrganizationRole::Admin->value,
            'seat_action' => 'resume',
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'seat_not_held');

    expect($member->fresh()->role)->toBe(OrganizationRole::Teacher);
});

// CR-04. A seat conflict left a bare membership row that `OrganizationPolicy::view`
// grants on.
it('leaves no membership row behind when a request by code cannot take a seat', function (): void {
    $organization = OrganizationTestSupport::organization(null, ['join_code' => 'ABCD2345']);
    $licence = OrganizationTestSupport::licence($organization, 1);

    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));

    expect($licence->fresh()->seatsAvailable())->toBe(0);

    $teacher = User::factory()->create();

    $this->actingAs($teacher)
        ->post('/uz/organizations/join', ['join_code' => $organization->fresh()->join_code])
        ->assertSessionHasNoErrors();
    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/join-requests/'.$organization->joinRequests()->sole()->getKey().'/decide', ['decision' => 'approve'])
        ->assertSessionHasErrors('seats');

    expect(OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('user_id', $teacher->getKey())
        ->exists())->toBeFalse();
});

// CR-10. An open invitation reserves a seat, so a second batch does not fit the same one.
it('counts outstanding pending invites against the free seats', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 2);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', ['emails' => ['a@example.test', 'b@example.test'], 'role' => 'teacher'])
        ->assertRedirect();

    expect(OrganizationInvite::query()->where('organization_id', $organization->getKey())->count())->toBe(2);

    $this->actingAs($organization->owner)
        ->from('/uz/dashboard/organization/members')
        ->post('/uz/dashboard/organization/invites', ['emails' => ['c@example.test'], 'role' => 'teacher'])
        ->assertSessionHasErrors('emails');

    expect(OrganizationInvite::query()->where('organization_id', $organization->getKey())->count())->toBe(2);
});

// SEC-07. A figure below the seats in use was only refused by `renew()`, which runs
// after the provider has captured.
it('never saves a next-period seat count below the seats in use', function (): void {
    $seatMin = (int) OrganizationTestSupport::teamPlan()->seat_min;

    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, $seatMin + 6);

    // Seated above the plan floor, so the refusal proved here is the `seats_used`
    // clamp and not the plan band that was already there.
    foreach (range(1, $seatMin + 2) as $ignored) {
        app(SeatService::class)->activate(OrganizationTestSupport::member($organization));
    }

    $inUse = (int) $licence->fresh()->seats_used;

    expect($inUse)->toBeGreaterThan($seatMin);

    $updated = app(OrganizationLicenceService::class)->setSeatsNext($licence->fresh(), 1);

    expect((int) $updated->seats_next)->toBe($inUse);
});

// ARCH-03. The act states the service was performed and no claims remain.
it('refuses the act document until the invoice is paid', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);

    $invoice = OrganizationInvoice::query()->create([
        'uuid' => (string) Str::uuid(),
        'organization_id' => $organization->getKey(),
        'organization_subscription_id' => $licence->getKey(),
        'number' => 'INV-TEST-1',
        'status' => 'issued',
        'seats' => 3,
        'unit_price_minor' => 19_900_000,
        'subtotal_minor' => 59_700_000,
        'vat_minor' => 0,
        'total_minor' => 59_700_000,
        'currency' => 'UZS',
        'issued_at' => now(),
        'due_at' => now()->addDays(5),
    ]);

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/invoices/'.$invoice->uuid.'?document=act')
        ->assertNotFound();

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/invoices/'.$invoice->uuid.'?document=invoice')
        ->assertOk();
});

// CR-01. Seeding `seat_min` turned the default submit on a renewal into
// `deferReduction()`, which saves seats_next, takes no payment and never renews.
it('defaults the team checkout to the seats the school already holds', function (): void {
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 9);

    $response = $this->actingAs($organization->owner)->get('/uz/checkout/team')->assertOk();

    expect((int) $response->viewData('quote')['seats'])->toBe(9);
});

it('prefers a saved next-period figure as the checkout default', function (): void {
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 9, ['seats_next' => 6]);

    $response = $this->actingAs($organization->owner)->get('/uz/checkout/team')->assertOk();

    expect((int) $response->viewData('quote')['seats'])->toBe(6);
});

// CR-05. The form renders the school's own details prefilled and editable, and the
// billing profile from the same submit is persisted; dropping the rest is the
// inconsistency.
it('persists the edited school profile on a repeat team checkout', function (): void {
    OrganizationTestSupport::openInvoices();
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $this->actingAs($organization->owner)->post('/uz/checkout/team/invoice', [
        'seats' => 6,
        'name' => 'Renamed School',
        'type' => 'school',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'contact_phone' => '+998901112233',
        'legal_name' => 'Renamed School LLC',
        'tin' => '123456789',
        'vat_registered' => false,
        'bank_name' => 'Ipoteka Bank',
        'bank_mfo' => '00123',
        'bank_account' => '20208000000000000001',
        'legal_address' => 'Toshkent, Chilonzor 1',
        'director_name' => 'Direktor Ismi',
        'billing_phone' => '+998901112233',
        'billing_email' => 'billing@school.test',
    ]);

    expect($organization->fresh()->name)->toBe('Renamed School')
        ->and($organization->fresh()->contact_phone)->toBe('+998901112233');
});

// UI-01. `startAlpineWhenPageFactoriesAreReady` holds `Alpine.start()` until every
// `x-data="name("` factory in the document exists on `window`, so registering the
// stepper only through `Alpine.data` deferred first paint to `window.load`.
it('exposes the team seat stepper factory on window', function (): void {
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertSee('x-data="teamSeatPricing(', false)
        ->assertSee('window.teamSeatPricing = (state) =>', false);
});
