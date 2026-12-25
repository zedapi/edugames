<?php

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organizations\RelationManagers\MembersRelationManager;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    Queue::fake();
});

/**
 * @return array{0: Organization, 1: OrganizationMember}
 */
function organizationWithSuspendedSeat(string $role = 'teacher', array $attributes = []): array
{
    $organization = OrganizationTestSupport::organization(null, $attributes);
    OrganizationTestSupport::licence($organization, 5);
    $member = OrganizationTestSupport::member($organization, null, ['role' => $role]);

    app(SeatService::class)->activate($member);
    app(SeatService::class)->suspend($member->refresh());

    return [$organization, $member->refresh()];
}

function seatActionOnWeb(User $actor, OrganizationMember $member, string $action = 'resume'): TestResponse
{
    return test()->actingAs($actor)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->patch('/uz/dashboard/organization/members/'.$member->getKey(), ['seat_action' => $action]);
}

function seatActionOnApi(User $actor, Organization $organization, OrganizationMember $member, string $action = 'resume'): TestResponse
{
    return test()->actingAs($actor)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->patchJson(
            '/api/v1/organizations/'.$organization->uuid.'/members/'.$member->getKey(),
            ['seat_action' => $action],
            trustedBrowserApiHeaders(),
        );
}

it('does not let a suspended member resume their own seat', function (string $role): void {
    [$organization, $member] = organizationWithSuspendedSeat($role);

    seatActionOnWeb($member->user, $member)->assertForbidden();
    expect($member->refresh()->seat_status)->toBe(SeatStatus::Suspended);

    seatActionOnApi($member->user, $organization, $member)->assertForbidden();
    expect($member->refresh()->seat_status)->toBe(SeatStatus::Suspended);
})->with(['admin', 'teacher']);

it('lets the owner resume a suspended seat', function (string $role): void {
    [$organization, $member] = organizationWithSuspendedSeat($role);

    seatActionOnWeb($organization->owner, $member)->assertRedirect()->assertSessionHasNoErrors();
    expect($member->refresh()->seat_status)->toBe(SeatStatus::Active);

    app(SeatService::class)->suspend($member);

    seatActionOnApi($organization->owner, $organization, $member->refresh())->assertOk();
    expect($member->refresh()->seat_status)->toBe(SeatStatus::Active);
})->with(['admin', 'teacher']);

it('lets an organization admin resume a suspended teacher', function (): void {
    [$organization, $member] = organizationWithSuspendedSeat();
    $admin = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);

    seatActionOnWeb($admin->user, $member)->assertRedirect()->assertSessionHasNoErrors();

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Active);
});

it('lets only the owner suspend or resume an admin', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);
    $admin = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);
    $peer = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);
    app(SeatService::class)->activate($peer);

    seatActionOnWeb($admin->user, $peer, 'suspend')->assertForbidden();
    seatActionOnApi($admin->user, $organization, $peer, 'suspend')->assertForbidden();
    expect($peer->refresh()->seat_status)->toBe(SeatStatus::Active);

    seatActionOnWeb($organization->owner, $peer, 'suspend')->assertRedirect()->assertSessionHasNoErrors();
    expect($peer->refresh()->seat_status)->toBe(SeatStatus::Suspended);

    seatActionOnWeb($admin->user, $peer)->assertForbidden();
    seatActionOnApi($admin->user, $organization, $peer)->assertForbidden();
    expect($peer->refresh()->seat_status)->toBe(SeatStatus::Suspended);

    app(SeatService::class)->resume($peer);

    seatActionOnApi($organization->owner, $organization, $peer->refresh(), 'suspend')->assertOk();
    expect($peer->refresh()->seat_status)->toBe(SeatStatus::Suspended);
});

it('lets an organization admin suspend a teacher', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);
    $admin = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);
    $teacher = OrganizationTestSupport::member($organization);
    app(SeatService::class)->activate($teacher);

    seatActionOnWeb($admin->user, $teacher, 'suspend')->assertRedirect()->assertSessionHasNoErrors();
    expect($teacher->refresh()->seat_status)->toBe(SeatStatus::Suspended);

    app(SeatService::class)->resume($teacher);

    seatActionOnApi($admin->user, $organization, $teacher->refresh(), 'suspend')->assertOk();
    expect($teacher->refresh()->seat_status)->toBe(SeatStatus::Suspended);
});

it('lets billing staff suspend and resume an admin from the admin panel', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    [$organization, $member] = organizationWithSuspendedSeat('admin');

    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');

    $table = Livewire::test(MembersRelationManager::class, [
        'ownerRecord' => $organization->refresh(),
        'pageClass' => ViewOrganization::class,
    ]);

    $table->callAction(TestAction::make('resumeSeat')->table($member));
    expect($member->refresh()->seat_status)->toBe(SeatStatus::Active);

    $table->callAction(TestAction::make('suspendSeat')->table($member));
    expect($member->refresh()->seat_status)->toBe(SeatStatus::Suspended);
});

it('allows billing staff to resume any seat and an owner to resume their own', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    [$organization, $member] = organizationWithSuspendedSeat('admin');

    $staff = User::factory()->create();
    $staff->givePermissionTo(config('admin.permissions.subscriptions_manage'));

    $ownerRow = OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('user_id', $organization->owner_user_id)
        ->firstOrFail();

    expect(Gate::forUser($staff->fresh())->allows('suspendOrResume', $member))->toBeTrue()
        ->and(Gate::forUser($organization->owner)->allows('suspendOrResume', $ownerRow))->toBeTrue()
        ->and(Gate::forUser($member->user)->allows('suspendOrResume', $member))->toBeFalse();
});

it('still lets an admin whose seat was released take a seat again', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $admin = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);

    seatActionOnWeb($admin->user, $admin)->assertRedirect()->assertSessionHasNoErrors();

    expect($admin->refresh()->seat_status)->toBe(SeatStatus::Active);
});

it('does not return a suspended seat through the join code', function (): void {
    [$organization, $member] = organizationWithSuspendedSeat('teacher', ['join_requires_approval' => false, 'join_code' => 'ABCD2345']);

    $this->actingAs($member->user)
        ->from('/uz/dashboard/organization')
        ->post('/uz/organizations/join', ['join_code' => $organization->join_code])
        ->assertRedirect('/uz/dashboard/organization')
        ->assertSessionHasErrors(['seats' => __('organization.errors.seat_suspended', [], 'uz')]);

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Suspended);
});

it('does not return a suspended seat through an approved join request', function (): void {
    [$organization, $member] = organizationWithSuspendedSeat();

    $joinRequest = OrganizationJoinRequest::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $member->user_id,
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/join-requests/'.$joinRequest->getKey().'/decide', ['decision' => 'approve'])
        ->assertSessionHasErrors('seats');

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Suspended)
        ->and($joinRequest->refresh()->status)->toBe(OrganizationJoinRequest::STATUS_PENDING);
});

it('does not return a suspended seat through an invite', function (string $role): void {
    [$organization, $member] = organizationWithSuspendedSeat($role);
    $issued = app(InviteService::class)->issue(
        $organization,
        [$member->user->email],
        OrganizationRole::Teacher,
        $role === 'admin' ? $member->user : $organization->owner,
    )[0];

    $this->actingAs($member->user)
        ->post('/uz/organizations/join/'.$issued['token'])
        ->assertSessionHasErrors(['seats' => __('organization.errors.seat_suspended', [], 'uz')]);

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Suspended)
        ->and($issued['invite']->refresh()->status)->toBe(OrganizationInvite::STATUS_PENDING);
})->with(['admin', 'teacher']);

it('seats a new member through the join code and through an invite', function (): void {
    $organization = OrganizationTestSupport::organization(null, ['join_requires_approval' => false, 'join_code' => 'ABCD2345']);
    OrganizationTestSupport::licence($organization, 5);

    $byCode = User::factory()->create();
    $byInvite = User::factory()->create();
    $issued = app(InviteService::class)->issue($organization, [$byInvite->email], OrganizationRole::Teacher, $organization->owner)[0];

    $this->actingAs($byCode)->post('/uz/organizations/join', ['join_code' => $organization->join_code])->assertSessionHasNoErrors();
    $this->actingAs($byInvite)->post('/uz/organizations/join/'.$issued['token'])->assertSessionHasNoErrors();

    foreach ([$byCode, $byInvite] as $user) {
        expect(OrganizationMember::query()->where('user_id', $user->getKey())->firstOrFail()->seat_status)->toBe(SeatStatus::Active);
    }
});

it('shows a seat action only to someone who may take it', function (string $state): void {
    [$organization, $suspended] = organizationWithSuspendedSeat('admin');

    if ($state === 'suspend') {
        app(SeatService::class)->resume($suspended);
    }

    $peer = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);
    $field = 'name="seat_action" value="'.$state.'"';

    foreach ([$suspended->user, $peer->user] as $admin) {
        $this->actingAs($admin)
            ->get('/uz/dashboard/organization/members')
            ->assertOk()
            ->assertDontSee($field, false);
    }

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/members')
        ->assertOk()
        ->assertSee($field, false);
})->with(['suspend', 'resume']);

it('shows an organization admin the resume action for a suspended teacher', function (): void {
    [$organization] = organizationWithSuspendedSeat();
    $admin = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($admin->user)
        ->get('/uz/dashboard/organization/members')
        ->assertOk()
        ->assertSee('name="seat_action" value="resume"', false);
});

it('explains a suspended seat in every locale', function (string $locale): void {
    expect(trans()->hasForLocale('organization.errors.seat_suspended', $locale))->toBeTrue();
})->with(['en', 'uz', 'ru', 'de', 'es']);
