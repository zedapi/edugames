<?php

use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Models\OrganizationInvite;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('organizations.enabled', true);
    app(PlansSeeder::class)->run();
    activeLocalPaymentProviders();
});

function consoleGuardInvite(\App\Models\Organization $organization, string $email = 'teacher@example.test'): array
{
    $issued = app(InviteService::class)->issue(
        $organization,
        [$email],
        OrganizationRole::Teacher,
        $organization->owner,
    );

    return [$issued[0]['invite'], $issued[0]['token']];
}

// A pending join request creates the membership row before approval, so the bare row
// must not open the console.
it('keeps the console closed to a membership row that holds no seat', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $pending = OrganizationTestSupport::member($organization);

    $this->actingAs($pending->user)
        ->get('/uz/dashboard/organization')
        ->assertNotFound();

    app(SeatService::class)->activate($pending);

    $this->actingAs($pending->refresh()->user)
        ->get('/uz/dashboard/organization')
        ->assertOk();
});

// The organization console lives under /dashboard but owns its own nav entry, so the
// Dashboard prefix match must not claim it as well.
it('marks exactly one sidebar entry active on each dashboard surface', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $activeEntries = function (string $path): array {
        $html = $this->get($path)->assertOk()->getContent();
        preg_match_all('/data-sidebar-active="true"[\s\S]*?menu-item-text[^>]*>\s*([^<]+)/', $html, $matches);

        return array_map('trim', $matches[1]);
    };

    $this->actingAs($organization->owner);

    expect($activeEntries('/uz/dashboard'))->toBe(['Dashboard'])
        ->and($activeEntries('/uz/dashboard/organization'))->toBe(['Tashkilot'])
        ->and($activeEntries('/uz/dashboard/organization/members'))->toBe(['Tashkilot']);
});

// The nav entry itself only appears once the membership is more than a bare row.
it('hides the organization nav entry from a membership that holds no seat', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $pending = OrganizationTestSupport::member($organization);

    $this->actingAs($pending->user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertDontSee('/uz/dashboard/organization');

    app(SeatService::class)->activate($pending);

    $this->actingAs($pending->refresh()->user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee('/uz/dashboard/organization');
});

// A management role outlives its seat: the owner still administers the school after
// every seat has been released.
it('keeps the console open to a manager whose seat was released', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $owner = OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('role', OrganizationRole::Owner->value)
        ->firstOrFail();

    expect(SeatStatus::normalize($owner->seat_status))->toBe(SeatStatus::Removed);

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization')
        ->assertOk();
});

// An absent licence is zero seats, never unlimited ones.
it('refuses to issue invites when the organization holds no usable licence', function (): void {
    $organization = OrganizationTestSupport::organization();

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', ['emails' => ['a@example.test']])
        ->assertRedirect()
        ->assertSessionHasErrors('emails');

    expect(OrganizationInvite::query()->count())->toBe(0);

    $licence = OrganizationTestSupport::licence($organization, 3);
    $licence->forceFill(['current_period_ends_at' => now()->subDay()])->save();

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', ['emails' => ['a@example.test']])
        ->assertSessionHasErrors('emails');

    expect(OrganizationInvite::query()->count())->toBe(0);
});

// Following the emailed link must not be enough to join: the state change is a POST.
it('does not consume the invite when the confirmation page is only viewed', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    [$invite, $token] = consoleGuardInvite($organization);

    $teacher = App\Models\User::factory()->create();

    $this->actingAs($teacher)->get('/uz/organizations/join/'.$token)->assertOk();

    expect($invite->refresh()->status)->toBe(OrganizationInvite::STATUS_PENDING)
        ->and(OrganizationMember::query()->where('user_id', $teacher->getKey())->exists())->toBeFalse();
});

// The token is single-use, so a seat conflict must roll the acceptance back rather
// than burn the link.
it('leaves the invite redeemable when the licence has no free seat', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 1);

    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));
    expect($licence->refresh()->seats_used)->toBe(1);

    [$invite, $token] = consoleGuardInvite($organization);
    $teacher = App\Models\User::factory()->create(['email' => 'teacher@example.test']);

    $this->actingAs($teacher)
        ->post('/uz/organizations/join/'.$token)
        ->assertRedirect();

    expect($invite->refresh()->status)->toBe(OrganizationInvite::STATUS_PENDING)
        ->and($invite->accepted_by_user_id)->toBeNull();
});

// An approval that cannot take a seat leaves the request pending, and a decided
// request cannot be decided twice.
it('keeps a join request pending when the approval cannot take a seat', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 1);

    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));
    expect($licence->refresh()->seats_used)->toBe(1);

    $applicant = App\Models\User::factory()->create();
    $request = OrganizationJoinRequest::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $applicant->getKey(),
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/join-requests/'.$request->getKey().'/decide', ['decision' => 'approve'])
        ->assertRedirect();

    expect($request->refresh()->status)->toBe(OrganizationJoinRequest::STATUS_PENDING);
});

it('refuses a decision on a join request that was already decided', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $applicant = App\Models\User::factory()->create();
    $request = OrganizationJoinRequest::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $applicant->getKey(),
        'status' => OrganizationJoinRequest::STATUS_REJECTED,
        'decided_at' => now(),
    ]);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/join-requests/'.$request->getKey().'/decide', ['decision' => 'approve'])
        ->assertNotFound();
});

// Each seat service call no-ops outside its own state, so a rejected action must not
// answer with the success flash.
it('answers a seat action outside its valid transition with a conflict', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $reserved = OrganizationTestSupport::member($organization, attributes: [
        'seat_status' => SeatStatus::PendingPersonalExpiry->value,
    ]);

    $this->actingAs($organization->owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->patch('/uz/dashboard/organization/members/'.$reserved->getKey(), ['seat_action' => 'resume'])
        ->assertRedirect()
        ->assertSessionHasErrors('seats');

    expect(SeatStatus::normalize($reserved->refresh()->seat_status))->toBe(SeatStatus::PendingPersonalExpiry);

    $this->actingAs($organization->owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->patch('/uz/dashboard/organization/members/'.$reserved->getKey(), ['seat_action' => 'suspend'])
        ->assertSessionHasErrors('seats');
});

it('re-seats a removed member through the resume action', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $member = OrganizationTestSupport::member($organization);

    $this->actingAs($organization->owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->patch('/uz/dashboard/organization/members/'.$member->getKey(), ['seat_action' => 'resume'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(SeatStatus::normalize($member->refresh()->seat_status))->toBe(SeatStatus::Active);
});

it('rejects a member update that carries neither a role nor a seat action', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $member = OrganizationTestSupport::member($organization);

    $this->actingAs($organization->owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->patch('/uz/dashboard/organization/members/'.$member->getKey(), [])
        ->assertSessionHasErrors();
});

// A purchase made while a licence runs is the next period with its own number of seats,
// so the smaller figure is charged and today's seats stay as they were paid for.
it('sells a smaller next period without touching the seats of today', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 10);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();

    $this->actingAs($organization->owner)
        ->post('/uz/checkout/team', [
            'seats' => 4,
            'name' => $organization->name,
            'type' => 'school',
            'region_label' => 'Toshkent',
            'district_label' => 'Chilonzor',
            'contact_phone' => '+998901234567',
            'payment_method' => 'click',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $licence->refresh();

    expect($licence->seats_paid)->toBe(10)
        ->and($licence->seats_next)->toBeNull()
        ->and((int) App\Models\PaymentIntent::query()->sole()->seats)->toBe(4)
        ->and((int) App\Models\PaymentIntent::query()->sole()->amount_minor)->toBe(4 * 19_900_000);
});

// The planned number only fills in the form, so the period that is bought replaces it.
it('ends the planned number of seats once the next period is bought', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 10);

    app(App\Services\Organizations\OrganizationLicenceService::class)->setSeatsNext($licence, 4);

    app(App\Services\Organizations\OrganizationLicenceService::class)
        ->renew($licence->refresh(), ['seats' => 12]);

    expect($licence->refresh()->seats_paid)->toBe(10)
        ->and($licence->seats_next)->toBeNull()
        ->and($licence->entries()->orderByDesc('starts_at')->value('seats'))->toBe(12);
});

// A refused seat action must not leave a role change behind.
it('rolls the role change back when the seat action is refused', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $member = OrganizationTestSupport::member($organization, attributes: [
        'seat_status' => SeatStatus::PendingPersonalExpiry->value,
    ]);

    $this->actingAs($organization->owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->patch('/uz/dashboard/organization/members/'.$member->getKey(), [
            'role' => OrganizationRole::Admin->value,
            'seat_action' => 'resume',
        ])
        ->assertSessionHasErrors('seats');

    expect(OrganizationRole::normalize($member->refresh()->role))->toBe(OrganizationRole::Teacher);
});

// Hiding the console from a seatless membership must not strand the teacher: they have
// to be able to leave it and to join somewhere else.
it('lets a released membership leave and rejoin instead of stranding it', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $member = OrganizationTestSupport::member($organization);
    $teacher = $member->user;

    // The console is closed to this row.
    $this->actingAs($teacher)->get('/uz/dashboard/organization')->assertNotFound();

    // Leaving still works, and the join form is offered again.
    $this->actingAs($teacher)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->post('/uz/organizations/leave')
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->actingAs($teacher)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee(__('organization.teacher.join_title'));
});

// An admin manages the school but does not own it. Matching the checkout on
// `owner_user_id` alone loses it and creates — and charges for — a second one.
it('resolves the same organization for an admin who does not own it', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 10);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();

    $admin = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $admin, [
        'role' => OrganizationRole::Admin->value,
    ]);
    app(SeatService::class)->activate($member);

    $this->actingAs($admin)
        ->post('/uz/checkout/team', [
            'seats' => 4,
            'name' => $organization->name,
            'type' => 'school',
            'region_label' => 'Toshkent',
            'district_label' => 'Chilonzor',
            'contact_phone' => '+998901234567',
            'payment_method' => 'click',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // The purchase landed on the existing licence, and no second school appeared.
    expect(App\Models\Organization::query()->count())->toBe(1)
        ->and(App\Models\PaymentIntent::query()->sole()->organization_subscription_id)->toBe((int) $licence->getKey());
});

// An absent period end is not an endless licence.
it('treats a licence with no period end as unusable', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);

    expect($licence->isUsable())->toBeTrue();

    $licence->forceFill([
        'status' => OrganizationSubscriptionStatus::Active->value,
        'current_period_ends_at' => null,
    ])->save();

    expect($licence->refresh()->isUsable())->toBeFalse();
});

// The invite textarea is split by Alpine; the form must still work without it.
it('accepts the raw invite textarea when the client script never ran', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', ['emails_raw' => "a@example.test\nb@example.test"])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(OrganizationInvite::query()->count())->toBe(2);
});

// SEC-06. A teacher who belongs to two schools posts the membership the form was rendered
// for. Resolving by the controller's own ordering instead applies the 30-day rejoin
// cooldown and the role revocation to the school they did not choose — and takes the seat
// they are still holding there.
it('leaves the membership the form named and not the seat held in another school', function (): void {
    $held = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($held, 3);
    $left = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($left, 3);

    $teacher = User::factory()->create();

    $keptMember = OrganizationTestSupport::member($held, $teacher, ['role' => OrganizationRole::Admin->value]);
    app(SeatService::class)->activate($keptMember);

    $leftMember = OrganizationTestSupport::member($left, $teacher, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($teacher)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->post('/uz/organizations/leave', ['member' => $leftMember->getKey()])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(OrganizationRole::normalize($leftMember->refresh()->role))->toBe(OrganizationRole::Teacher)
        ->and(OrganizationRole::normalize($keptMember->refresh()->role))->toBe(OrganizationRole::Admin)
        ->and($keptMember->seat_status)->toBe(SeatStatus::Active)
        ->and((int) $keptMember->held_seat_user_id)->toBe((int) $teacher->getKey())
        ->and($keptMember->seat_released_at)->toBeNull()
        ->and($keptMember->seat_released_reason)->toBeNull();
});

// The posted id is scoped by `user_id`, so naming somebody else's membership resolves to
// nothing rather than to the caller's own row.
it('refuses a leave naming a membership another account holds', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $mine = OrganizationTestSupport::member($organization);
    $theirs = OrganizationTestSupport::member($organization);
    app(SeatService::class)->activate($mine);
    app(SeatService::class)->activate($theirs);

    $this->actingAs($mine->user)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->post('/uz/organizations/leave', ['member' => $theirs->getKey()])
        ->assertNotFound();

    expect($theirs->refresh()->seat_status)->toBe(SeatStatus::Active)
        ->and($theirs->seat_released_at)->toBeNull()
        ->and($mine->refresh()->seat_status)->toBe(SeatStatus::Active)
        ->and($mine->seat_released_at)->toBeNull();
});

// A form rendered before the field existed posts no `member`, and the single membership
// it was rendered for must still be the one released.
it('releases the only membership when the posted form names none', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $member = OrganizationTestSupport::member($organization);
    app(SeatService::class)->activate($member);

    $this->actingAs($member->user)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->post('/uz/organizations/leave')
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Removed)
        ->and($member->seat_released_reason)->toBe(OrganizationMember::RELEASE_MEMBER_LEFT)
        ->and($member->held_seat_user_id)->toBeNull();
});
