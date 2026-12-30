<?php

use App\Models\Organization;
use App\Models\OrganizationBillingProfile;
use App\Models\OrganizationInvoice;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    // The purchase request admits only an offered rail, so the refusals under test
    // need one to exist before they can be reached.
    activeLocalPaymentProviders();
    OrganizationTestSupport::openInvoices();
});

function teamPurchasePayload(array $overrides = []): array
{
    return array_merge([
        'seats' => 6,
        'name' => 'Test School',
        'type' => 'school',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'contact_phone' => '+998901234567',
        'payment_method' => 'click',
    ], $overrides);
}

function teamInvoicePayload(array $overrides = []): array
{
    return teamPurchasePayload(array_merge([
        'legal_name' => 'Test School LLC',
        'tin' => '123456789',
        'vat_registered' => false,
        'bank_name' => 'Ipoteka Bank',
        'bank_mfo' => '00123',
        'bank_account' => '20208000000000000001',
        'legal_address' => 'Toshkent, Chilonzor 1',
        'director_name' => 'Direktor Ismi',
        'billing_phone' => '+998901234567',
        'billing_email' => 'billing@school.test',
    ], $overrides));
}

function checkoutSeatedTeacher(Organization $organization): User
{
    $teacher = User::factory()->create();
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $teacher));

    return $teacher->fresh();
}

it('refuses a seat-holding teacher the invoice route', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 10);
    $profile = OrganizationBillingProfile::query()->create([
        'organization_id' => $organization->getKey(),
        'legal_name' => 'Original Legal Name',
        'tin' => '999999999',
        'vat_registered' => false,
        'bank_name' => 'Original Bank',
        'bank_mfo' => '00999',
        'bank_account' => '20208000000000009999',
        'legal_address' => 'Original Address',
        'director_name' => 'Original Director',
        'contact_phone' => '+998900000000',
        'contact_email' => 'original@school.test',
    ]);

    $this->actingAs(checkoutSeatedTeacher($organization))
        ->post('/uz/checkout/team/invoice', teamInvoicePayload())
        ->assertForbidden();

    expect($profile->fresh()->legal_name)->toBe('Original Legal Name')
        ->and($profile->fresh()->bank_account)->toBe('20208000000000009999');
});

it('refuses a seat-holding teacher the card route', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 10);

    $this->actingAs(checkoutSeatedTeacher($organization))
        ->post('/uz/checkout/team', teamPurchasePayload())
        ->assertForbidden();
});

it('refuses the checkout page to a member without billing authority instead of offering a form that always 403s', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 10);

    // The submit resolves the same school this page does, so rendering the blank
    // first-purchase form was a dead end: every submit answered 403 with no reason.
    $this->actingAs(checkoutSeatedTeacher($organization))
        ->get('/uz/checkout/team')
        ->assertForbidden()
        ->assertSee(__('organization.errors.billing_not_allowed'));

    $this->actingAs($organization->owner)
        ->get('/uz/checkout/team')
        ->assertOk()
        ->assertViewHas('organization', fn (?Organization $shown): bool => $shown?->getKey() === $organization->getKey());
});

it('sells a smaller next period on the json path without touching the seats of today', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 10, ['seats_next' => 6]);

    $this->actingAs($organization->owner)
        ->postJson('/uz/checkout/team', teamPurchasePayload(['seats' => 4]))
        ->assertOk();

    $intent = PaymentIntent::query()->where('organization_subscription_id', $licence->getKey())->sole();

    expect((int) $intent->seats)->toBe(4)
        ->and((int) $intent->amount_minor)->toBe(4 * 19_900_000)
        ->and((int) $licence->fresh()->seats_paid)->toBe(10)
        ->and($organization->fresh()->licences()->count())->toBe(1);
});

it('invoices the number of seats that was sent, whatever number was planned', function (int $seats): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 10, ['seats_next' => 5]);

    $this->actingAs($organization->owner)
        ->post('/uz/checkout/team/invoice', teamInvoicePayload(['seats' => $seats]))
        ->assertRedirect('/uz/dashboard/organization/billing?organization='.$organization->uuid);

    expect((int) OrganizationInvoice::query()->where('organization_id', $organization->getKey())->sole()->seats)->toBe($seats)
        ->and((int) $licence->fresh()->seats_paid)->toBe(10)
        ->and((int) $licence->fresh()->seats_next)->toBe(5);
})->with(['the planned number' => 5, 'another number' => 4]);

it('never reaches a school the console refuses to render', function (): void {
    // Owner of record with no membership row: the console is closed, and the removed
    // fallback used to hand this school straight to checkout.
    $user = User::factory()->create();
    $organization = OrganizationTestSupport::organization($user);
    OrganizationTestSupport::licence($organization, 10);
    $organization->members()->where('user_id', $user->getKey())->delete();

    $this->actingAs($user)
        ->get('/uz/checkout/team')
        ->assertOk()
        ->assertViewHas('organization', null);
});
