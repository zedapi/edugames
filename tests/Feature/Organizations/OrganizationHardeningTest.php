<?php

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Filament\Resources\OrganizationInvoices\OrganizationInvoiceResource;
use App\Filament\Resources\OrganizationLeads\OrganizationLeadResource;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Mail\Organizations\OrganizationInviteMail;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationLead;
use App\Models\OrganizationMember;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Organizations\OrganizationLeadService;
use App\Services\Organizations\OrganizationService;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
});

it('does not create a membership row while a join request is only pending', function (): void {
    $organization = OrganizationTestSupport::organization(attributes: ['join_requires_approval' => true]);
    OrganizationTestSupport::licence($organization);
    app(OrganizationService::class)->rotateJoinCode($organization, audit: false);
    $teacher = User::factory()->create();

    $this->actingAs($teacher)
        ->post('/uz/organizations/join', ['join_code' => $organization->fresh()->join_code])
        ->assertRedirect();

    expect(OrganizationMember::query()->where('user_id', $teacher->getKey())->exists())->toBeFalse()
        ->and(Gate::forUser($teacher)->allows('view', $organization))->toBeFalse()
        ->and(OrganizationJoinRequest::query()->where('user_id', $teacher->getKey())->count())->toBe(1);
});

it('leaves nothing behind when a join request is rejected', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner, ['join_requires_approval' => true]);
    OrganizationTestSupport::licence($organization);
    $teacher = User::factory()->create();

    OrganizationMember::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $teacher->getKey(),
        'role' => OrganizationRole::Teacher->value,
        'seat_status' => SeatStatus::Removed->value,
        'joined_via' => 'join_code',
    ]);

    $joinRequest = OrganizationJoinRequest::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $teacher->getKey(),
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);

    $this->actingAs($owner)
        ->post("/uz/dashboard/organization/join-requests/{$joinRequest->getKey()}/decide", ['decision' => 'reject'])
        ->assertRedirect();

    expect(OrganizationMember::query()->where('user_id', $teacher->getKey())->exists())->toBeFalse()
        ->and(Gate::forUser($teacher)->allows('view', $organization))->toBeFalse();
});

it('keeps a released row carrying seat_released_at and its mirror through a rejection only when the release has a cooldown', function (string $reason, bool $kept): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner, ['join_requires_approval' => true]);
    OrganizationTestSupport::licence($organization);
    app(OrganizationService::class)->rotateJoinCode($organization, audit: false);
    $teacher = User::factory()->create();

    $member = OrganizationTestSupport::member($organization, $teacher);
    app(SeatService::class)->activate($member);
    app(SeatService::class)->release($member->fresh(), $reason);

    $released = $member->fresh();
    expect($released->subscription_id)->not->toBeNull()
        ->and($released->seat_released_at)->not->toBeNull();

    $requestToJoin = fn () => $this->actingAs($teacher)
        ->post('/uz/organizations/join', ['join_code' => $organization->fresh()->join_code])
        ->assertRedirect();
    $decide = fn (string $decision) => $this->actingAs($owner)->post(
        '/uz/dashboard/organization/join-requests/'.OrganizationJoinRequest::query()->where('user_id', $teacher->getKey())->value('id').'/decide',
        ['decision' => $decision, 'version' => OrganizationJoinRequest::query()->where('user_id', $teacher->getKey())->sole()->updated_at->getTimestamp()],
    );

    $requestToJoin();
    $decide('reject')->assertRedirect();

    $row = OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('user_id', $teacher->getKey())
        ->first();

    if (! $kept) {
        expect($row)->toBeNull()
            ->and(Gate::forUser($teacher->fresh())->allows('view', $organization->fresh()))->toBeFalse();

        return;
    }

    expect($row)->not->toBeNull()
        ->and((int) $row->subscription_id)->toBe((int) $released->subscription_id)
        ->and($row->seat_released_at?->toIso8601String())->toBe($released->seat_released_at?->toIso8601String());

    $this->travel(25)->hours();
    $requestToJoin();
    $decide('approve')->assertSessionHasErrors('seats');

    expect($row->fresh()->seat_status)->toBe(SeatStatus::Removed)
        ->and(Subscription::query()->where('user_id', $teacher->getKey())->whereNotNull('organization_subscription_id')->count())->toBe(1)
        ->and(OrganizationJoinRequest::query()->where('user_id', $teacher->getKey())->value('status'))->toBe(OrganizationJoinRequest::STATUS_PENDING);
})->with([
    'admin removed' => [OrganizationMember::RELEASE_ADMIN_REMOVED, true],
    'member left' => [OrganizationMember::RELEASE_MEMBER_LEFT, true],
    'licence expired' => [OrganizationMember::RELEASE_LICENCE_EXPIRED, false],
]);

/**
 * The rejection cleanup deletes the seatless row the applicant left behind. An owner row
 * is seatless by construction and an admin row survives its seat, so an unfiltered delete
 * lets one manager strip another of the only row every organization policy reads, with no
 * path that rebuilds it.
 */
it('never deletes a manager membership row while rejecting that manager join request', function (string $role): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner, ['join_requires_approval' => true]);
    OrganizationTestSupport::licence($organization);

    $admin = User::factory()->create();
    OrganizationTestSupport::member($organization, $admin, ['role' => OrganizationRole::Admin->value]);

    // One manager decides the other's request, so the delete is never scoped by the actor.
    $isOwner = $role === OrganizationRole::Owner->value;
    $target = $isOwner ? $owner : $admin;
    $decider = $isOwner ? $admin : $owner;

    $joinRequest = OrganizationJoinRequest::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $target->getKey(),
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);

    $this->actingAs($decider)
        ->post("/uz/dashboard/organization/join-requests/{$joinRequest->getKey()}/decide", ['decision' => 'reject'])
        ->assertRedirect();

    $membership = OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('user_id', $target->getKey())
        ->first();

    expect($membership)->not->toBeNull()
        ->and($membership->role)->toBe(OrganizationRole::from($role))
        ->and($membership->consumesSeat())->toBeFalse()
        ->and(Gate::forUser($target->fresh())->allows('view', $organization->fresh()))->toBeTrue()
        ->and($joinRequest->fresh()->status)->toBe(OrganizationJoinRequest::STATUS_REJECTED);
})->with([OrganizationRole::Owner->value, OrganizationRole::Admin->value]);

it('freezes a suspended school for its own managers and takes no new seat', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner, ['status' => 'suspended']);
    OrganizationTestSupport::licence($organization);
    $member = OrganizationTestSupport::member($organization);

    expect(Gate::forUser($owner)->allows('manage', $organization))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('manageBilling', $organization))->toBeFalse()
        ->and(fn () => app(SeatService::class)->activate($member))->toThrow(SeatConflictException::class);

    $organization->forceFill(['status' => 'active'])->save();

    expect(Gate::forUser($owner->fresh())->allows('manage', $organization->fresh()))->toBeTrue();
});

// Resuming a suspended seat re-arms the mirror subscription, which is entitlement, so
// the freeze has to reach it on both surfaces: `/api/v1` gates the organization before
// the member policy, and the member policy reads the actor's role alone.
it('refuses to resume a seat inside a suspended school', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $member = OrganizationTestSupport::member($organization);
    $teacher = $member->user;

    app(SeatService::class)->activate($member);
    app(SeatService::class)->suspend($member->refresh());

    $organization->forceFill(['status' => 'suspended'])->save();

    $this->actingAs($organization->owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->patch('/uz/dashboard/organization/members/'.$member->getKey(), ['seat_action' => 'resume'])
        ->assertForbidden();

    $this->actingAs($organization->owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->delete('/uz/dashboard/organization/members/'.$member->getKey())
        ->assertForbidden();

    expect(SeatStatus::normalize($member->refresh()->seat_status))->toBe(SeatStatus::Suspended)
        ->and($teacher->fresh()->activeSubscription?->isOrganizationSeat())->not->toBeTrue()
        ->and(fn () => app(SeatService::class)->resume($member->fresh()))->toThrow(SeatConflictException::class);
});

// QA-02 (`2026-09-26-qa.md`): the ARCH-11 refusal also reaches `resume()`, which the school's own
// admin drives, so the refusal names the teacher's plan rather than the admin's own.
it('tells the school admin a seat cannot resume while the teacher\'s plan still renews with the provider', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $member = OrganizationTestSupport::member($organization);

    app(SeatService::class)->activate($member);
    app(SeatService::class)->suspend($member->refresh());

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
    $personal->forceFill(['provider_subscription_id' => 'ls-sub-resume-1', 'auto_renew' => true])->save();

    $this->actingAs($organization->owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->from('/uz/dashboard/organization/members')
        ->patch('/uz/dashboard/organization/members/'.$member->getKey(), ['seat_action' => 'resume'])
        ->assertRedirect('/uz/dashboard/organization/members')
        ->assertSessionHasErrors(['seats' => __('organization.errors.provider_renewing_member')]);

    expect(SeatStatus::normalize($member->refresh()->seat_status))->toBe(SeatStatus::Suspended)
        ->and($personal->refresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($personal->provider_subscription_id)->toBe('ls-sub-resume-1');
});

it('closes the admin surface when organizations are disabled', function (): void {
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');

    $resources = [OrganizationResource::class, OrganizationInvoiceResource::class, OrganizationLeadResource::class];

    foreach ($resources as $resource) {
        expect($resource::canAccess())->toBeTrue("{$resource} should be reachable while enabled");
    }

    config()->set('organizations.enabled', false);

    foreach ($resources as $resource) {
        expect($resource::canAccess())->toBeFalse("{$resource} must close with the flag off");
    }
});

it('keeps expiry and release running while organizations are disabled', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization);
    $member = OrganizationTestSupport::member($organization);

    app(SeatService::class)->activate($member);
    expect($member->fresh()->consumesSeat())->toBeTrue();

    // The licence lapses only after the seat is live, which is the state a rollback
    // would otherwise strand: no expiry sweep, no release, no way out for the teacher.
    $licence->forceFill([
        'current_period_ends_at' => now()->subDays(60),
        'ends_at' => now()->subDays(60),
    ])->save();

    config()->set('organizations.enabled', false);
    $this->artisan('organizations:maintain')->assertSuccessful();

    expect($member->fresh()->consumesSeat())->toBeFalse()
        ->and($licence->fresh()->grantsAccess())->toBeFalse();
});

it('moves the owner membership row with the owner column', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $successor = User::factory()->create();

    $organization->forceFill(['owner_user_id' => $successor->getKey()])->save();
    app(OrganizationService::class)->syncOwnerMembership($organization, (int) $owner->getKey());

    $previous = OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('user_id', $owner->getKey())
        ->firstOrFail();

    $current = OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('user_id', $successor->getKey())
        ->firstOrFail();

    expect($current->role)->toBe(OrganizationRole::Owner)
        ->and($previous->role)->toBe(OrganizationRole::Admin)
        ->and(Gate::forUser($successor->fresh())->allows('manage', $organization->fresh()))->toBeTrue();
});

it('never queues the invite mailable a second time', function (): void {
    expect(is_subclass_of(OrganizationInviteMail::class, ShouldQueue::class))->toBeFalse();
});

it('drops a stale lead ip, purges the leads that never converted and anonymizes the ones that did', function (): void {
    config()->set('organizations.lead_ip_retention_days', 30);
    config()->set('organizations.lead_retention_months', 12);

    $recent = leadRow(['submitted_ip' => '203.0.113.7', 'created_at' => now()->subDays(2)]);
    $stale = leadRow(['submitted_ip' => '203.0.113.8', 'created_at' => now()->subDays(90)]);
    $lost = leadRow(['status' => OrganizationLead::STATUS_LOST, 'created_at' => now()->subMonths(18)]);
    $won = leadRow(['status' => OrganizationLead::STATUS_WON, 'created_at' => now()->subMonths(18)]);

    expect(app(OrganizationLeadService::class)->scrubStaleIps())->toBe(1)
        ->and($recent->fresh()->submitted_ip)->not->toBeNull()
        ->and($stale->fresh()->submitted_ip)->toBeNull();

    app(OrganizationLeadService::class)->purgeStale();

    // The origin record of a school that actually converted survives; deleting it
    // would drop the link from a live, invoiced organization to the enquiry it came
    // from, and nothing restores it.
    expect(OrganizationLead::query()->whereKey($lost->getKey())->exists())->toBeFalse()
        ->and(OrganizationLead::query()->whereKey($won->getKey())->exists())->toBeTrue()
        ->and(OrganizationLead::query()->whereKey($recent->getKey())->exists())->toBeTrue();

    expect(app(OrganizationLeadService::class)->anonymizeStaleConverted())->toBe(1);

    expect($won->fresh()->contact_email)->toBe('')
        ->and($won->fresh()->contact_name)->toBe('')
        ->and($won->fresh()->contact_phone)->toBe('')
        ->and($recent->fresh()->contact_email)->not->toBe('');

    // The cleared e-mail is the marker, so a second sweep rewrites nothing.
    expect(app(OrganizationLeadService::class)->anonymizeStaleConverted())->toBe(0);
});

it('probes the join code against soft-deleted rows too', function (): void {
    $organization = OrganizationTestSupport::organization();
    app(OrganizationService::class)->rotateJoinCode($organization, audit: false);
    $code = $organization->fresh()->join_code;

    $organization->delete();

    $other = OrganizationTestSupport::organization();
    app(OrganizationService::class)->rotateJoinCode($other, audit: false);

    expect($other->fresh()->join_code)->not->toBe($code);
});

function leadRow(array $attributes = []): OrganizationLead
{
    $createdAt = $attributes['created_at'] ?? null;
    unset($attributes['created_at']);

    $lead = OrganizationLead::query()->create(array_merge([
        'uuid' => (string) Illuminate\Support\Str::uuid(),
        'organization_name' => 'Lead School',
        'organization_type' => 'school',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'contact_name' => 'Contact Person',
        'contact_job_title' => 'Director',
        'contact_email' => 'lead'.Illuminate\Support\Str::lower(Illuminate\Support\Str::random(6)).'@example.test',
        'contact_phone' => '+998901234567',
        'teacher_count' => 10,
        'status' => OrganizationLead::STATUS_NEW,
        'locale' => 'uz',
    ], $attributes));

    if ($createdAt !== null) {
        OrganizationLead::query()->whereKey($lead->getKey())->update(['created_at' => $createdAt]);
    }

    return $lead->refresh();
}
