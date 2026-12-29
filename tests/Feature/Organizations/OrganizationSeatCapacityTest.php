<?php

use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationAuditLog;
use App\Models\OrganizationInvite;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\User;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\SeatCapacityService;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 12, 29)->setTime(10, 0));
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    Queue::fake();
});

function seatApiHeaders(): array
{
    return ['User-Agent' => 'Pest Test Browser', 'X-Requested-With' => 'XMLHttpRequest', 'Origin' => config('app.url'), 'Referer' => config('app.url').'/uz/dashboard'];
}

/**
 * @return array{0: User, 1: Organization, 2: OrganizationSubscription}
 */
function schoolWithSeats(int $paid, int $seated = 0): array
{
    $owner = User::factory()->create();
    $school = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($school, $paid);

    for ($i = 0; $i < $seated; $i++) {
        app(SeatService::class)->activate(OrganizationTestSupport::member($school));
    }

    return [$owner, $school, $licence->refresh()];
}

/**
 * @return array<int, OrganizationInvite>
 */
function openInvitations(Organization $school, User $actor, array $emails, OrganizationRole $role = OrganizationRole::Teacher): array
{
    return array_map(
        static fn (array $entry): OrganizationInvite => $entry['invite'],
        app(InviteService::class)->issue($school, $emails, $role, $actor),
    );
}

function pendingRequest(Organization $school, User $teacher): OrganizationJoinRequest
{
    return OrganizationJoinRequest::query()->create([
        'organization_id' => $school->getKey(),
        'user_id' => $teacher->getKey(),
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);
}

function confirmedSession(): array
{
    return [RecentAuthentication::SESSION_KEY => now()->timestamp];
}

it('gives one count on every surface when six are paid, three are taken and three are promised', function (): void {
    [$owner, $school, $licence] = schoolWithSeats(6, 3);
    openInvitations($school, $owner, ['a@school.test', 'b@school.test', 'c@school.test']);

    expect(app(SeatCapacityService::class)->numbers($licence))
        ->toBe(['paid' => 6, 'used' => 3, 'reserved' => 3, 'free' => 0, 'excess' => 0])
        ->and(app(InviteService::class)->fitsAvailableSeats($school, $licence, ['d@school.test']))->toBeFalse()
        ->and($licence->seatsAvailable())->toBe(0);

    foreach (['members', 'billing'] as $page) {
        $summary = $this->actingAs($owner)->get('/uz/dashboard/organization/'.$page)->assertOk()->viewData('seatSummary');
        expect($summary['available'])->toBe(0)->and($summary['reserved'])->toBe(3);
    }

    expect($this->actingAs($owner)->get('/uz/dashboard/organization')->assertOk()->viewData('seatSummary')['available'])->toBe(0);

    $this->actingAs($owner)->from('/uz/dashboard/organization/members')
        ->post('/uz/dashboard/organization/invites', ['emails' => ['d@school.test']])
        ->assertSessionHasErrors(['emails' => __('organization.errors.no_free_seat', [], 'uz')]);
    $this->actingAs($owner)
        ->postJson('/api/v1/organizations/'.$school->uuid.'/invites', ['emails' => ['d@school.test']], seatApiHeaders())
        ->assertStatus(409)
        ->assertJsonPath('code', 'no_free_seat');

    $join = pendingRequest($school, User::factory()->create());
    $this->actingAs($owner)->from('/uz/dashboard/organization/members')
        ->post('/uz/dashboard/organization/join-requests/'.$join->id.'/decide', ['decision' => 'approve'])
        ->assertSessionHasErrors(['seats' => __('organization.errors.no_free_seat', [], 'uz')]);

    expect($join->refresh()->status)->toBe(OrganizationJoinRequest::STATUS_PENDING)
        ->and($licence->refresh()->seats_used)->toBe(3);
});

it('offers the two ways out where the head reads that no seat is free', function (): void {
    [$owner, $school] = schoolWithSeats(2, 1);
    openInvitations($school, $owner, ['open@school.test']);
    $join = pendingRequest($school, User::factory()->create());

    $this->actingAs($owner)->from('/uz/dashboard/organization/members')
        ->followingRedirects()
        ->post('/uz/dashboard/organization/join-requests/'.$join->id.'/decide', ['decision' => 'approve'])
        ->assertOk()
        ->assertSee(__('organization.errors.no_free_seat', [], 'uz'))
        ->assertSee('data-seat-ways-out', false)
        ->assertSee('/uz/dashboard/organization/billing', false)
        ->assertSee('#pending-invites', false);
});

it('gives zero for all when the licence is absent, over or stopped', function (?array $attributes): void {
    $school = OrganizationTestSupport::organization();
    $licence = $attributes === null ? null : OrganizationTestSupport::licence($school, 6, ['seats_used' => 2, ...$attributes]);

    expect(app(SeatCapacityService::class)->numbers($licence))
        ->toBe(['paid' => 0, 'used' => 0, 'reserved' => 0, 'free' => 0, 'excess' => 0]);
})->with([
    'absent' => [null],
    'over' => [['current_period_ends_at' => '2026-12-28 10:00:00']],
    'without an end' => [['current_period_ends_at' => null]],
    'stopped' => [['status' => OrganizationSubscriptionStatus::Cancelled->value]],
]);

it('counts an address once and leaves out the ones that ran out or already hold a seat', function (): void {
    [$owner, $school, $licence] = schoolWithSeats(6);
    $seated = User::factory()->create(['email' => 'Seated@School.test']);
    app(SeatService::class)->activate(OrganizationTestSupport::member($school, $seated));
    openInvitations($school, $owner, ['a@school.test', 'gone@school.test', 'seated@school.test']);
    OrganizationInvite::query()->where('email', 'gone@school.test')->update(['expires_at' => now()->subMinute()]);
    OrganizationInvite::query()->create([
        'organization_id' => $school->getKey(), 'email' => 'A@school.test', 'token_hash' => hash('sha256', 'twin'),
        'role' => 'teacher', 'status' => 'pending', 'expires_at' => now()->addDay(),
    ]);

    expect(app(SeatCapacityService::class)->numbers($licence->refresh()))
        ->toBe(['paid' => 6, 'used' => 1, 'reserved' => 1, 'free' => 4, 'excess' => 0]);
});

it('promotes a seated teacher and writes anew to a promised address without a free seat', function (): void {
    [$owner, $school, $licence] = schoolWithSeats(2, 1);
    $teacher = $school->members()->where('seat_status', SeatStatus::Active->value)->sole()->user;
    openInvitations($school, $owner, ['a@school.test']);

    foreach ([[$teacher->email, 'admin'], ['a@school.test', 'teacher']] as [$email, $role]) {
        $this->actingAs($owner)->post('/uz/dashboard/organization/invites', ['emails' => [$email], 'role' => $role])
            ->assertSessionHasNoErrors();
    }

    expect($school->invites()->where('status', 'pending')->count())->toBe(2)
        ->and(app(SeatCapacityService::class)->numbers($licence->refresh()))
        ->toBe(['paid' => 2, 'used' => 1, 'reserved' => 1, 'free' => 0, 'excess' => 0]);
});

it('does not hand a promised seat to a removed teacher or to one whose licence ended while suspended', function (string $reason, string $surface): void {
    [$owner, $school] = schoolWithSeats(1);
    openInvitations($school, $owner, ['a@school.test']);
    $member = OrganizationTestSupport::member($school, null, [
        'seat_released_reason' => $reason,
        'seat_released_at' => now()->subDays(40),
    ]);

    if ($surface === 'page') {
        $this->withSession(confirmedSession())->actingAs($owner)->from('/uz/dashboard/organization/members')
            ->patch('/uz/dashboard/organization/members/'.$member->id, ['seat_action' => 'resume'])
            ->assertSessionHasErrors(['seats' => __('organization.errors.no_free_seat', [], 'uz')]);
    } else {
        $this->withSession(confirmedSession())->actingAs($owner)
            ->patchJson('/api/v1/organizations/'.$school->uuid.'/members/'.$member->id, ['seat_action' => 'resume'], seatApiHeaders())
            ->assertStatus(409)
            ->assertJsonPath('code', 'no_free_seat');
    }

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Removed);
})->with([
    'removed' => [OrganizationMember::RELEASE_ADMIN_REMOVED],
    'ended while suspended' => [OrganizationMember::RELEASE_EXPIRED_WHILE_SUSPENDED],
])->with(['page', 'api']);

it('does not count the own invitation of the person against them and closes only a teacher one on approval', function (OrganizationRole $role, string $left): void {
    [$owner, $school, $licence] = schoolWithSeats(1);
    $teacher = User::factory()->create();
    [$invite] = openInvitations($school, $owner, [$teacher->email], $role);
    $join = pendingRequest($school, $teacher);

    $this->actingAs($owner)->post('/uz/dashboard/organization/join-requests/'.$join->id.'/decide', ['decision' => 'approve'])
        ->assertSessionHasNoErrors();

    $member = $school->members()->where('user_id', $teacher->id)->sole();
    expect($member->hasLiveSeat())->toBeTrue()
        ->and($member->role)->toBe(OrganizationRole::Teacher)
        ->and($invite->refresh()->status)->toBe($left)
        ->and(app(SeatCapacityService::class)->numbers($licence->refresh())['reserved'])->toBe(0);
})->with([
    'teacher' => [OrganizationRole::Teacher, OrganizationInvite::STATUS_REVOKED],
    'administrator' => [OrganizationRole::Admin, OrganizationInvite::STATUS_PENDING],
]);

it('checks an acceptance only against paid and used, and the system steps not against promises', function (): void {
    [$owner, $school, $licence] = schoolWithSeats(1);
    $teacher = User::factory()->create();
    $issued = app(InviteService::class)->issue($school, [$teacher->email, 'other@school.test'], OrganizationRole::Teacher, $owner);

    $this->actingAs($teacher)->post('/uz/organizations/join/'.$issued[0]['token'])->assertSessionHasNoErrors();
    expect($licence->refresh()->seats_used)->toBe(1);

    [, $second, $secondLicence] = schoolWithSeats(1);
    openInvitations($second, $second->owner, ['x@school.test']);
    app(SeatService::class)->activate($second->members()->sole(), ignoreCooldown: true);
    expect($secondLicence->refresh()->seats_used)->toBe(1);
});

it('withdraws the newest promises until the smaller number fits, records it and tells the head after the commit', function (): void {
    [$owner, $school, $licence] = schoolWithSeats(6, 3);
    $admin = openInvitations($school, $owner, [$school->members()->where('seat_status', 'active')->first()->user->email], OrganizationRole::Admin)[0];
    [$oldest] = openInvitations($school, $owner, ['oldest@school.test']);
    $this->travel(1)->minutes();
    openInvitations($school, $owner, ['middle@school.test', 'newest@school.test']);

    $licence->forceFill(['seats_next' => 4])->save();
    expect($school->invites()->where('status', 'pending')->count())->toBe(4);

    $told = fn (): int => Notification::query()->where('message_key', 'organization.notifications.invites_withdrawn')->count();
    $withdrawn = DB::transaction(function () use ($licence, $told): array {
        $locked = OrganizationSubscription::query()->whereKey($licence->getKey())->lockForUpdate()->firstOrFail();
        $locked->forceFill(['seats_paid' => 4])->save();
        $withdrawn = app(SeatCapacityService::class)->withdrawBeyondCapacity($locked);
        expect($told())->toBe(0);

        return $withdrawn;
    });

    expect(array_map(static fn (OrganizationInvite $invite): string => (string) $invite->email, $withdrawn))
        ->toBe(['newest@school.test', 'middle@school.test'])
        ->and($oldest->refresh()->status)->toBe('pending')
        ->and($admin->refresh()->status)->toBe('pending')
        ->and($licence->refresh()->seats_used)->toBe(3)
        ->and(app(SeatCapacityService::class)->numbers($licence))->toBe(['paid' => 4, 'used' => 3, 'reserved' => 1, 'free' => 0, 'excess' => 0])
        ->and(OrganizationAuditLog::query()->where('action', 'invite.revoked')->where('context->reason', 'over_capacity')->count())->toBe(2)
        ->and($told())->toBe(1)
        ->and(Notification::query()->latest('id')->first()->message)->toContain('n*****@school.test')->toContain('m*****@school.test');

    expect(app(SeatCapacityService::class)->withdrawBeyondCapacity($licence))->toBe([])
        ->and($told())->toBe(1);
});

it('tells nobody about a withdrawal that was rolled back', function (): void {
    [$owner, $school, $licence] = schoolWithSeats(1);
    openInvitations($school, $owner, ['a@school.test']);

    try {
        DB::transaction(function () use ($licence): void {
            $licence->forceFill(['seats_paid' => 0])->save();
            app(SeatCapacityService::class)->withdrawBeyondCapacity($licence);
            throw new RuntimeException('stop');
        });
    } catch (RuntimeException) {
    }

    expect($school->invites()->sole()->status)->toBe('pending')
        ->and(Notification::query()->where('message_key', 'organization.notifications.invites_withdrawn')->exists())->toBeFalse();
});
