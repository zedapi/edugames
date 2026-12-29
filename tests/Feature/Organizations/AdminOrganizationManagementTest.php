<?php

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Organizations\Pages\CreateOrganization;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organizations\RelationManagers\MembersRelationManager;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Organizations\OrganizationLicenceService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
});

function organizationAdmin(): User
{
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    return $admin->fresh();
}

it('lets an admin create an organization with a join code and an owner membership', function (): void {
    $admin = organizationAdmin();
    $owner = User::factory()->create();

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(CreateOrganization::class)
        ->fillForm([
            'name' => 'Admin Created School',
            'type' => 'school',
            'owner_user_id' => $owner->getKey(),
            'contact_phone' => '+998901234567',
            'region_label' => 'Toshkent',
            'district_label' => 'Chilonzor',
            'status' => 'active',
            'join_requires_approval' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $organization = Organization::query()->where('name', 'Admin Created School')->firstOrFail();

    expect($organization->uuid)->not->toBeEmpty()
        ->and($organization->slug)->toBe('admin-created-school')
        ->and($organization->join_code)->not->toBeEmpty()
        ->and(OrganizationMember::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $owner->getKey())
            ->value('role'))->toBe(OrganizationRole::Owner);
});

it('grants a licence from the admin panel, priced from the ladder and attributed to the actor', function (): void {
    $admin = organizationAdmin();
    $organization = OrganizationTestSupport::organization();

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListOrganizations::class)
        ->callAction(
            TestAction::make('grantLicence')->table($organization),
            data: [
                'plan_id' => OrganizationTestSupport::teamPlan()->getKey(),
                'seats' => 10,
                'duration_months' => 12,
            ],
        )
        ->assertHasNoFormErrors();

    $licence = $organization->refresh()->currentLicence();

    expect($licence)->not->toBeNull()
        ->and($licence->status->value)->toBe('active')
        ->and($licence->seats_paid)->toBe(10)
        // The 10-24 band, not the list price: an admin grant is priced exactly like
        // the invoice it replaces.
        ->and($licence->unit_price_minor)->toBe(179_100 * 100)
        ->and($licence->total_price_minor)->toBe(179_100 * 100 * 10)
        ->and($licence->purchase_channel)->toBe('admin')
        ->and($licence->granted_by_admin_id)->toBe((int) $admin->getKey())
        // The owner seat activates with the licence, exactly as on a paid purchase.
        ->and($licence->seats_used)->toBe(1)
        ->and(Subscription::query()->where('organization_subscription_id', $licence->getKey())->count())->toBe(1);
});

it('suspends and reactivates an organization from the admin panel', function (): void {
    $admin = organizationAdmin();
    $organization = OrganizationTestSupport::organization();

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListOrganizations::class)
        ->callAction(TestAction::make('toggleSuspension')->table($organization));

    expect($organization->refresh()->status)->toBe('suspended');

    Livewire::test(ListOrganizations::class)
        ->callAction(TestAction::make('toggleSuspension')->table($organization));

    expect($organization->refresh()->status)->toBe('active');
});

it('releases a seat from the admin members table', function (): void {
    $admin = organizationAdmin();
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(App\Services\Organizations\SeatService::class)->activate($member);

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(MembersRelationManager::class, [
        'ownerRecord' => $organization->refresh(),
        'pageClass' => ViewOrganization::class,
    ])->callAction(TestAction::make('releaseSeat')->table($member->refresh()));

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Removed)
        ->and($licence->refresh()->seats_used)->toBe(0);
});

it('notifies a refused seat resume in the admin members table instead of failing the request', function (): void {
    $admin = organizationAdmin();
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $member = OrganizationTestSupport::member($organization);

    app(App\Services\Organizations\SeatService::class)->activate($member);
    app(App\Services\Organizations\SeatService::class)->suspend($member->refresh());

    $personal = Subscription::query()->create([
        'user_id' => $member->user_id,
        'plan_id' => Plan::query()->where('code', 'vip')->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'current_period_starts_at' => now()->subDays(3),
        'current_period_ends_at' => now()->addDays(27),
        'starts_at' => now()->subDays(3),
        'ends_at' => now()->addDays(27),
    ]);
    $personal->forceFill(['provider_subscription_id' => 'ls-sub-resume-2', 'auto_renew' => true])->save();

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(MembersRelationManager::class, [
        'ownerRecord' => $organization->refresh(),
        'pageClass' => ViewOrganization::class,
    ])
        ->callAction(TestAction::make('resumeSeat')->table($member->refresh()))
        ->assertNotified(__('organization.errors.provider_renewing_member'));

    expect(SeatStatus::normalize($member->refresh()->seat_status))->toBe(SeatStatus::Suspended)
        ->and($personal->refresh()->status)->toBe(SubscriptionStatus::Active);
});

it('refuses an admin licence grant to staff without billing permissions', function (): void {
    $organization = OrganizationTestSupport::organization();

    $operator = User::factory()->create();
    $operator->givePermissionTo(config('admin.permissions.admin_access'));

    expect($operator->fresh()->can('manageLicence', $organization))->toBeFalse();

    $manager = User::factory()->create();
    $manager->givePermissionTo(config('admin.permissions.payments_manage'));

    expect($manager->fresh()->can('manageLicence', $organization))->toBeTrue();
});

it('adds a further grant to the one licence row as its next period', function (): void {
    $admin = organizationAdmin();
    $organization = OrganizationTestSupport::organization();
    $plan = OrganizationTestSupport::teamPlan();

    $service = app(OrganizationLicenceService::class);
    $first = $service->grantByAdmin($organization, $plan, 5, 12, $admin);
    $second = $service->grantByAdmin($organization->refresh(), $plan, 8, 12, $admin);

    expect((int) $second->getKey())->toBe((int) $first->getKey())
        ->and(App\Models\OrganizationSubscription::query()->where('organization_id', $organization->getKey())->count())->toBe(1)
        ->and($second->seats_paid)->toBe(5)
        ->and($second->current_period_ends_at->equalTo($first->current_period_ends_at->copy()->addMonthsNoOverflow(12)))->toBeTrue()
        ->and($second->entries()->orderBy('starts_at')->pluck('seats')->all())->toBe([5, 8]);
});
