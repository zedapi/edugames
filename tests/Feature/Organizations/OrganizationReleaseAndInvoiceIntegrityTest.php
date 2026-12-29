<?php

use App\Enums\OrganizationInvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\User;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::openInvoices();
});

it('revokes an admins authority when their seat is released by removal', function (string $reason): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, seats: 3);
    $admin = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $admin, [
        'role' => OrganizationRole::Admin->value,
    ]);

    app(SeatService::class)->activate($member);
    expect(Gate::forUser($admin->fresh())->allows('manage', $organization))->toBeTrue();

    app(SeatService::class)->release($member->fresh(), $reason);

    expect($member->fresh()->role)->toBe(OrganizationRole::Teacher)
        ->and(Gate::forUser($admin->fresh())->allows('manage', $organization))->toBeFalse();
})->with([
    OrganizationMember::RELEASE_ADMIN_REMOVED,
    OrganizationMember::RELEASE_MEMBER_LEFT,
]);

it('keeps an admins role when the licence merely expires', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, seats: 3);
    $admin = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $admin, [
        'role' => OrganizationRole::Admin->value,
    ]);

    app(SeatService::class)->activate($member);
    app(SeatService::class)->release($member->fresh(), OrganizationMember::RELEASE_LICENCE_EXPIRED);

    expect($member->fresh()->role)->toBe(OrganizationRole::Admin)
        ->and(Gate::forUser($admin->fresh())->allows('manage', $organization))->toBeTrue();
});

it('revokes the role even when the seat was already released', function (): void {
    $organization = OrganizationTestSupport::organization();
    $admin = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $admin, [
        'role' => OrganizationRole::Admin->value,
        'seat_status' => SeatStatus::Removed->value,
    ]);

    app(SeatService::class)->release($member, OrganizationMember::RELEASE_ADMIN_REMOVED);

    expect($member->fresh()->role)->toBe(OrganizationRole::Teacher);
});

it('never demotes the owner', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $member = OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('user_id', $owner->getKey())
        ->firstOrFail();

    app(SeatService::class)->release($member, OrganizationMember::RELEASE_ADMIN_REMOVED);

    expect($member->fresh()->role)->toBe(OrganizationRole::Owner);
});

it('keeps a received bank transfer recorded when the licence cannot absorb the seats', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, seats: 6);
    $licence->forceFill(['seats_used' => 6])->save();

    // A renewal for fewer seats than the school currently occupies: `renew()` raises
    // SeatConflictException, which used to escape and roll the confirmation back.
    $quote = app(OrganizationQuoteService::class)->quote(
        OrganizationTestSupport::teamPlan(),
        3,
        OrganizationQuoteService::CHANNEL_INVOICE,
    );

    $invoice = app(OrganizationInvoiceService::class)->issue(
        $organization,
        $licence,
        $quote,
        OrganizationInvoice::KIND_RENEWAL,
    );

    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));

    $paid = app(OrganizationInvoiceService::class)->markPaid($invoice, $staff->fresh(), 'MT-940-77');

    expect(OrganizationInvoiceStatus::normalize($paid->status))->toBe(OrganizationInvoiceStatus::Paid)
        ->and($paid->paid_at)->not->toBeNull()
        ->and(Payment::query()->where('organization_subscription_id', $licence->getKey())->count())->toBe(1)
        ->and((int) $licence->fresh()->seats_paid)->toBe(6);
});

it('refuses a second pending licence row for the same organization', function (): void {
    // Two concurrent first-time checkouts both insert a *pending* licence, so
    // `active_organization_id` is null on both and its unique index cannot see them.
    // Only a unique on `organization_id` closes the race before the money moves.
    $organization = OrganizationTestSupport::organization();
    $pending = ['active_organization_id' => null, 'status' => OrganizationSubscriptionStatus::Pending->value];

    OrganizationTestSupport::licence($organization, attributes: $pending);

    expect(fn () => OrganizationTestSupport::licence($organization, seats: 9, attributes: $pending))
        ->toThrow(Illuminate\Database\QueryException::class);
});

it('returns the same pending licence to a repeated first-time checkout', function (): void {
    $organization = OrganizationTestSupport::organization();
    $plan = OrganizationTestSupport::teamPlan();
    $quote = ['seats' => 4, 'unit_price_minor' => 19_900_000, 'total_gross_minor' => 79_600_000, 'currency' => 'UZS'];

    $first = app(OrganizationLicenceService::class)->createPending($organization, $plan, $quote, 'card');
    $second = app(OrganizationLicenceService::class)->createPending($organization, $plan, $quote, 'card');

    expect($second->getKey())->toBe($first->getKey())
        ->and(OrganizationSubscription::query()->where('organization_id', $organization->getKey())->count())->toBe(1);
});
