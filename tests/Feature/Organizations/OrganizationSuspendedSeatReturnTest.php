<?php

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organizations\RelationManagers\MembersRelationManager;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\User;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

function approveOpenRequest(Organization $organization): TestResponse
{
    $request = $organization->joinRequests()->where('status', OrganizationJoinRequest::STATUS_PENDING)->sole();

    return test()->actingAs($organization->owner)->post(
        '/uz/dashboard/organization/join-requests/'.$request->getKey().'/decide',
        ['decision' => 'approve', 'version' => $request->updated_at->getTimestamp()],
    );
}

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

/**
 * @return array{0: Organization, 1: OrganizationMember}
 */
function organizationRenewedAfterSuspendedSeatExpired(string $role = 'teacher', array $attributes = [], int $lapsedDays = 7): array
{
    [$organization, $member] = organizationWithSuspendedSeat($role, $attributes);
    lapseAndRenewLicence($organization, $lapsedDays);

    return [$organization, $member->refresh()];
}

function lapseAndRenewLicence(Organization $organization, int $lapsedDays = 7): void
{
    $licences = app(OrganizationLicenceService::class);
    $licence = OrganizationSubscription::query()->where('organization_id', $organization->getKey())->sole();
    $licence->forceFill(['current_period_ends_at' => now()->subMinute(), 'ends_at' => now()->subMinute()])->save();
    $licences->expire($licence);
    test()->travel($lapsedDays)->days();
    $licences->renew($licence->refresh(), ['seats' => 5]);
}

function ownerSeat(Organization $organization): OrganizationMember
{
    return OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('user_id', $organization->owner_user_id)
        ->sole();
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

function removeMemberOnWeb(User $actor, OrganizationMember $member): TestResponse
{
    return test()->actingAs($actor)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->delete('/uz/dashboard/organization/members/'.$member->getKey());
}

function removeMemberOnApi(User $actor, Organization $organization, OrganizationMember $member): TestResponse
{
    return test()->actingAs($actor)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->deleteJson(
            '/api/v1/organizations/'.$organization->uuid.'/members/'.$member->getKey(),
            [],
            trustedBrowserApiHeaders(),
        );
}

function expectOrdinaryRemoval(OrganizationMember $member): void
{
    $member->refresh();
    $seats = app(SeatService::class);

    expect($member->seat_released_reason)->toBe('admin_removed')
        ->and($member->seat_status)->toBe(SeatStatus::Removed)
        ->and($member->awaitsResume())->toBeFalse()
        ->and($member->role)->toBe(OrganizationRole::Teacher)
        ->and($seats->cooldownUntil($member)?->toDateString())->toBe(now()->addDays(30)->toDateString())
        ->and(fn () => $seats->activate($member))->toThrow(SeatConflictException::class, 'rejoin_cooldown');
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
    [$organization, $member] = organizationWithSuspendedSeat('teacher', ['join_code' => 'ABCD2345']);

    $this->actingAs($member->user)
        ->from('/uz/dashboard/organization')
        ->post('/uz/organizations/join', ['join_code' => $organization->join_code])
        ->assertRedirect('/uz/dashboard/organization');
    approveOpenRequest($organization)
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

it('seats a new member through an approved request by code and through an invite', function (): void {
    $organization = OrganizationTestSupport::organization(null, ['join_code' => 'ABCD2345']);
    OrganizationTestSupport::licence($organization, 5);

    $byCode = User::factory()->create();
    $byInvite = User::factory()->create();
    $issued = app(InviteService::class)->issue($organization, [$byInvite->email], OrganizationRole::Teacher, $organization->owner)[0];

    $this->actingAs($byCode)->post('/uz/organizations/join', ['join_code' => $organization->join_code])->assertSessionHasNoErrors();
    approveOpenRequest($organization)->assertSessionHasNoErrors();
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

it('explains a suspended seat to the member and to the organization in every locale', function (string $locale, string $text): void {
    expect(trans()->hasForLocale('organization.errors.seat_suspended', $locale))->toBeTrue()
        ->and(__('organization.errors.seat_suspended', [], $locale))->toBe($text);
})->with([
    'en' => ['en', 'This place is suspended. The organization\'s administrator can resume it.'],
    'uz' => ['uz', "Bu o'rin to'xtatilgan. Uni tashkilot administratori qayta yoqishi mumkin."],
    'ru' => ['ru', 'Это место приостановлено. Возобновить его может администратор организации.'],
    'de' => ['de', 'Dieser Platz ist pausiert. Der Administrator der Organisation kann ihn fortsetzen.'],
    'es' => ['es', 'Esta plaza está suspendida. El administrador de la organización puede reanudarla.'],
]);

it('remembers at expiry which seats were suspended', function (): void {
    [$organization, $suspended] = organizationWithSuspendedSeat();
    $active = OrganizationTestSupport::member($organization);
    app(SeatService::class)->activate($active);
    $licence = OrganizationSubscription::query()->where('organization_id', $organization->getKey())->sole();

    app(OrganizationLicenceService::class)->expire(OrganizationTestSupport::runOut($licence));

    expect($suspended->refresh()->seat_status)->toBe(SeatStatus::Removed)
        ->and($suspended->seat_released_reason)->toBe('expired_while_suspended')
        ->and(strlen($suspended->seat_released_reason))->toBeLessThanOrEqual(24)
        ->and($suspended->held_seat_user_id)->toBeNull()
        ->and($active->refresh()->seat_released_reason)->toBe('licence_expired')
        ->and($licence->refresh()->seats_used)->toBe(0);
});

it('brings back at renewal only the seats that were active', function (): void {
    [$organization, $suspended] = organizationWithSuspendedSeat();
    $active = OrganizationTestSupport::member($organization);
    app(SeatService::class)->activate($active);

    lapseAndRenewLicence($organization);

    expect($active->refresh()->seat_status)->toBe(SeatStatus::Active)
        ->and($suspended->refresh()->seat_status)->toBe(SeatStatus::Removed)
        ->and($suspended->seat_released_reason)->toBe('expired_while_suspended')
        ->and(ownerSeat($organization)->seat_status)->toBe(SeatStatus::Active);

    lapseAndRenewLicence($organization);

    expect($suspended->refresh()->seat_released_reason)->toBe('expired_while_suspended')
        ->and($suspended->seat_status)->toBe(SeatStatus::Removed);
});

it('skips a seat suspended before expiry without trying to activate it', function (): void {
    [$organization] = organizationWithSuspendedSeat();
    Log::spy();

    lapseAndRenewLicence($organization);

    Log::shouldNotHaveReceived('warning', ['organization.seat.restore_failed', Mockery::any()]);
});

it('does not let a member resume their own seat after a renewal', function (string $role, int $lapsedDays): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired($role, lapsedDays: $lapsedDays);

    seatActionOnWeb($member->user, $member)->assertForbidden();
    seatActionOnApi($member->user, $organization, $member)->assertForbidden();

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Removed);
})->with(['admin', 'teacher'])->with(['early renewal' => 7, 'late renewal' => 45]);

it('does not let another admin resume an admin after a renewal', function (): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired('admin');
    $peer = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);

    seatActionOnWeb($peer->user, $member)->assertForbidden();
    seatActionOnApi($peer->user, $organization, $member)->assertForbidden();

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Removed);
});

it('lets the owner resume a seat after a renewal', function (string $role, string $surface): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired($role);
    $licence = OrganizationSubscription::query()->where('organization_id', $organization->getKey())->sole();

    expect($licence->seats_used)->toBe(1);

    $surface === 'web'
        ? seatActionOnWeb($organization->owner, $member)->assertRedirect()->assertSessionHasNoErrors()
        : seatActionOnApi($organization->owner, $organization, $member)->assertOk();

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Active)
        ->and($member->role->value)->toBe($role)
        ->and($member->seat_released_reason)->toBeNull()
        ->and($member->subscription->status->value)->toBe('active')
        ->and($licence->refresh()->seats_used)->toBe(2);
})->with(['admin', 'teacher'])->with(['web', 'api']);

it('lets an organization admin resume a teacher after a renewal', function (string $surface): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired();
    $admin = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);

    $surface === 'web'
        ? seatActionOnWeb($admin->user, $member)->assertRedirect()->assertSessionHasNoErrors()
        : seatActionOnApi($admin->user, $organization, $member)->assertOk();

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Active);
})->with(['web', 'api']);

it('keeps the seat closed to the join code after a renewal', function (int $lapsedDays): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired(
        'teacher',
        ['join_code' => 'ABCD2345'],
        $lapsedDays,
    );

    $this->actingAs($member->user)
        ->post('/uz/organizations/join', ['join_code' => $organization->join_code])
        ->assertSessionHasNoErrors();
    approveOpenRequest($organization)
        ->assertSessionHasErrors(['seats' => __('organization.errors.seat_suspended', [], 'uz')]);

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Removed)
        ->and($member->seat_released_reason)->toBe('expired_while_suspended');
})->with(['early renewal' => 7, 'late renewal' => 45]);

it('keeps the seat closed to an invite after a renewal', function (string $role): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired($role);
    $issued = app(InviteService::class)->issue(
        $organization,
        [$member->user->email],
        OrganizationRole::Teacher,
        $role === 'admin' ? $member->user : $organization->owner,
    )[0];

    $this->actingAs($member->user)
        ->post('/uz/organizations/join/'.$issued['token'])
        ->assertSessionHasErrors(['seats' => __('organization.errors.seat_suspended', [], 'uz')]);

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Removed)
        ->and($issued['invite']->refresh()->status)->toBe(OrganizationInvite::STATUS_PENDING);
})->with(['admin', 'teacher']);

it('keeps the seat closed to a join request after a renewal, approved or rejected', function (string $decision): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired();
    $joinRequest = OrganizationJoinRequest::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $member->user_id,
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);

    $response = $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/join-requests/'.$joinRequest->getKey().'/decide', ['decision' => $decision]);

    $decision === 'approve'
        ? $response->assertSessionHasErrors(['seats' => __('organization.errors.seat_suspended', [], 'uz')])
        : $response->assertSessionHasNoErrors();

    $row = OrganizationMember::query()->find($member->getKey());

    expect($row)->not->toBeNull()
        ->and($row->seat_status)->toBe(SeatStatus::Removed)
        ->and($row->seat_released_reason)->toBe('expired_while_suspended')
        ->and($joinRequest->refresh()->status)->toBe($decision === 'approve' ? 'pending' : 'rejected');
})->with(['approve', 'reject']);

it('leaves the owner in charge and able to resume their own seat after a renewal', function (string $surface): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);
    $owner = ownerSeat($organization);
    app(SeatService::class)->activate($owner);
    app(SeatService::class)->suspend($owner->refresh());

    lapseAndRenewLicence($organization);

    expect($owner->refresh()->seat_status)->toBe(SeatStatus::Removed)
        ->and($owner->role)->toBe(OrganizationRole::Owner)
        ->and(Gate::forUser($organization->owner)->allows('manage', $organization))->toBeTrue();

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/members')
        ->assertOk()
        ->assertSee('name="seat_action" value="resume"', false);

    $surface === 'web'
        ? seatActionOnWeb($organization->owner, $owner)->assertRedirect()->assertSessionHasNoErrors()
        : seatActionOnApi($organization->owner, $organization, $owner)->assertOk();

    expect($owner->refresh()->seat_status)->toBe(SeatStatus::Active);
})->with(['web', 'api']);

it('does not offer an admin the resume action for the seat of the owner', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);
    $owner = ownerSeat($organization);
    app(SeatService::class)->activate($owner);
    app(SeatService::class)->suspend($owner->refresh());
    $admin = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($admin->user)
        ->get('/uz/dashboard/organization/members')
        ->assertOk()
        ->assertDontSee('name="seat_action" value="resume"', false);
});

it('lets billing staff resume a seat after a renewal from the admin panel', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired('admin');
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(MembersRelationManager::class, [
        'ownerRecord' => $organization->refresh(),
        'pageClass' => ViewOrganization::class,
    ])
        ->assertTableColumnFormattedStateSet('seat_status', __('organization.seat_statuses.suspended'), $member)
        ->callAction(TestAction::make('resumeSeat')->table($member));

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Active);
});

it('shows a seat suspended before expiry as suspended and offers only what the viewer may do', function (): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired('admin');
    $peer = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);
    app(SeatService::class)->activate($peer);
    $released = OrganizationTestSupport::member($organization);
    $resume = 'name="seat_action" value="resume"';
    $readd = "prefillInvite('".$member->user->email."')";

    foreach ([$member->user, $peer->user] as $viewer) {
        $this->actingAs($viewer)->get('/uz/dashboard/organization/members')->assertOk()
            ->assertSee(__('organization.seat_statuses.suspended', [], 'uz'))
            ->assertDontSee($resume, false)
            ->assertSee("prefillInvite('".$released->user->email."')", false)
            ->assertDontSee($readd, false);
    }

    $this->actingAs($organization->owner)->get('/uz/dashboard/organization/members')->assertOk()
        ->assertSee($resume, false)
        ->assertDontSee($readd, false);
});

it('sets no rejoin cooldown and keeps the role of a seat suspended before expiry', function (): void {
    [, $member] = organizationRenewedAfterSuspendedSeatExpired('admin');

    expect(app(SeatService::class)->cooldownUntil($member))->toBeNull()
        ->and($member->role)->toBe(OrganizationRole::Admin);
});

it('keeps the ordinary reason when a suspended seat ends by removal or departure', function (string $reason): void {
    [, $member] = organizationWithSuspendedSeat();

    app(SeatService::class)->release($member, $reason);
    $member->refresh();

    expect($member->seat_released_reason)->toBe($reason)
        ->and($member->awaitsResume())->toBeFalse()
        ->and(app(SeatService::class)->cooldownUntil($member)?->isFuture())->toBeTrue();
})->with([
    'removed' => [OrganizationMember::RELEASE_ADMIN_REMOVED],
    'left' => [OrganizationMember::RELEASE_MEMBER_LEFT],
]);

it('ends a seat suspended before expiry as an ordinary removal by the owner', function (string $role, string $surface): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired($role);
    $licence = OrganizationSubscription::query()->where('organization_id', $organization->getKey())->sole();
    $used = $licence->seats_used;

    $this->actingAs($organization->owner)->get('/uz/dashboard/organization/members')->assertOk()
        ->assertSee('members\\/'.$member->getKey(), false);

    $surface === 'web'
        ? removeMemberOnWeb($organization->owner, $member)->assertRedirect()->assertSessionHasNoErrors()
        : removeMemberOnApi($organization->owner, $organization, $member)->assertOk();

    expectOrdinaryRemoval($member);
    expect($licence->refresh()->seats_used)->toBe($used)
        ->and($organization->auditLogs()->where('action', 'seat.released')->where('context->reason', 'admin_removed')->count())->toBe(1);

    $this->actingAs($organization->owner)->get('/uz/dashboard/organization/members')->assertOk()
        ->assertDontSee(__('organization.seat_statuses.suspended', [], 'uz'))
        ->assertDontSee('name="seat_action" value="resume"', false)
        ->assertSee("prefillInvite('".$member->user->email."')", false);
})->with(['admin', 'teacher'])->with(['web', 'api']);

it('lets an organization admin remove a teacher suspended before expiry', function (string $surface): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired();
    $admin = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($admin->user)->get('/uz/dashboard/organization/members')->assertOk()
        ->assertSee('members\\/'.$member->getKey(), false);

    $surface === 'web'
        ? removeMemberOnWeb($admin->user, $member)->assertRedirect()->assertSessionHasNoErrors()
        : removeMemberOnApi($admin->user, $organization, $member)->assertOk();

    expectOrdinaryRemoval($member);
})->with(['web', 'api']);

it('lets billing staff remove a seat suspended before expiry from the admin panel', function (string $role): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired($role);
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(MembersRelationManager::class, [
        'ownerRecord' => $organization->refresh(),
        'pageClass' => ViewOrganization::class,
    ])
        ->callAction(TestAction::make('releaseSeat')->table($member))
        ->assertTableColumnFormattedStateSet('seat_status', __('organization.seat_statuses.removed'), $member->refresh())
        ->assertActionHidden(TestAction::make('releaseSeat')->table($member))
        ->assertActionHidden(TestAction::make('resumeSeat')->table($member));

    expectOrdinaryRemoval($member);
})->with(['admin', 'teacher']);

it('does not let an admin end the suspension of an admin by removal', function (string $state, string $actor): void {
    [$organization, $member] = $state === 'live'
        ? organizationWithSuspendedSeat('admin')
        : organizationRenewedAfterSuspendedSeatExpired('admin');
    $user = $actor === 'own seat'
        ? $member->user
        : OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value])->user;
    $before = $member->only(['seat_status', 'seat_released_reason', 'role']);

    removeMemberOnWeb($user, $member)->assertForbidden();
    removeMemberOnApi($user, $organization, $member)->assertForbidden();
    $this->actingAs($user)->get('/uz/dashboard/organization/members')->assertOk()
        ->assertDontSee('members\\/'.$member->getKey(), false);

    expect($member->refresh()->only(['seat_status', 'seat_released_reason', 'role']))->toBe($before);
})->with(['live', 'expired'])->with(['own seat', 'peer']);

it('keeps a seat suspended before expiry suspended when the member leaves', function (string $role): void {
    [$organization, $member] = organizationRenewedAfterSuspendedSeatExpired($role, [
        'join_code' => 'ABCD2345',
    ]);

    $this->actingAs($member->user)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->post('/uz/organizations/leave', ['member' => $member->getKey()])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($member->refresh()->seat_released_reason)->toBe('expired_while_suspended')
        ->and($member->awaitsResume())->toBeTrue()
        ->and($member->role)->toBe(OrganizationRole::Teacher);

    $this->actingAs($member->user)
        ->post('/uz/organizations/join', ['join_code' => $organization->join_code])
        ->assertSessionHasNoErrors();
    approveOpenRequest($organization)
        ->assertSessionHasErrors(['seats' => __('organization.errors.seat_suspended', [], 'uz')]);
})->with(['admin', 'teacher']);

it('keeps the release reason and time of a seat that already ended when it is removed again', function (string $reason): void {
    [$organization, $member] = organizationWithSuspendedSeat();
    app(SeatService::class)->resume($member);
    app(SeatService::class)->release($member->refresh(), $reason);
    $releasedAt = $member->refresh()->seat_released_at->toDateTimeString();
    $this->travel(5)->days();

    removeMemberOnWeb($organization->owner, $member)->assertRedirect()->assertSessionHasNoErrors();

    expect($member->refresh()->seat_released_reason)->toBe($reason)
        ->and($member->seat_released_at->toDateTimeString())->toBe($releasedAt);
})->with([
    'removed' => ['admin_removed'],
    'left' => ['member_left'],
]);
