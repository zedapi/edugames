<?php

use App\Enums\OrganizationRole;
use App\Models\OrganizationInvite;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
});

// 11. Policy — a non-member and a teacher-role member are both refused.
it('forbids member management to a non-member and to a teacher-role member', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);
    app(SeatService::class)->activate($member);

    $outsider = User::factory()->create();

    $this->actingAs($teacher)
        ->get('/uz/dashboard/organization/members')
        ->assertForbidden();

    $this->actingAs($outsider)
        ->get('/uz/dashboard/organization/members')
        ->assertNotFound();

    $this->actingAs($teacher)
        ->getJson('/api/v1/organizations/'.$organization->uuid.'/members')
        ->assertForbidden();
});

it('lets an organization admin manage members', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/members')
        ->assertOk();
});

// 12. Invite tokens: expired, revoked and reused all fail without leaking anything.
it('refuses an expired, revoked, reused or unknown invite token with a plain 404', function (): void {
    Queue::fake();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);
    $admin = $organization->owner;

    $invites = app(InviteService::class)->issue(
        $organization,
        ['teacher@example.test'],
        OrganizationRole::Teacher,
        $admin,
    );

    $token = $invites[0]['token'];
    $invite = $invites[0]['invite'];

    expect(OrganizationInvite::query()->where('token_hash', $token)->exists())->toBeFalse()
        ->and($invite->token_hash)->toBe(hash('sha256', $token));

    // Redemption is bound to the invited address, so the actor here is that teacher.
    $teacher = User::factory()->create(['email' => 'teacher@example.test']);

    $this->actingAs($teacher)
        ->get('/uz/organizations/join/'.str_repeat('a', 48))
        ->assertNotFound();

    $invite->forceFill(['expires_at' => now()->subDay()])->save();
    $this->actingAs($teacher)->get('/uz/organizations/join/'.$token)->assertNotFound();

    $invite->forceFill(['expires_at' => now()->addDay(), 'status' => OrganizationInvite::STATUS_REVOKED])->save();
    $this->actingAs($teacher)->get('/uz/organizations/join/'.$token)->assertNotFound();

    $invite->forceFill(['status' => OrganizationInvite::STATUS_PENDING])->save();

    // The link only renders the confirmation page; redeeming is a CSRF-protected POST,
    // so following the link can never join the visitor on its own.
    $this->actingAs($teacher)->get('/uz/organizations/join/'.$token)->assertOk();

    expect($invite->refresh()->status)->toBe(OrganizationInvite::STATUS_PENDING)
        ->and(OrganizationMember::query()->where('user_id', $teacher->getKey())->exists())->toBeFalse();

    $this->actingAs($teacher)->post('/uz/organizations/join/'.$token)->assertRedirect();

    expect(OrganizationMember::query()->where('user_id', $teacher->getKey())->first()?->hasLiveSeat())->toBeTrue();

    // Reuse of a consumed token is refused exactly like an unknown one.
    $other = User::factory()->create();
    $this->actingAs($other)->get('/uz/organizations/join/'.$token)->assertNotFound();
    $this->actingAs($other)->post('/uz/organizations/join/'.$token)->assertNotFound();
});

it('keeps an open invitation out of search', function (): void {
    config()->set('edugames.seo.index', true);
    Queue::fake();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $invites = app(InviteService::class)->issue(
        $organization,
        ['teacher@example.test'],
        OrganizationRole::Teacher,
        $organization->owner,
    );

    $this->actingAs(User::factory()->create(['email' => 'teacher@example.test']))
        ->get('/uz/organizations/join/'.$invites[0]['token'])
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee('<meta name="robots" content="noindex, nofollow, noarchive">', false);
});

/**
 * The address is the identity check the token cannot make, and the column is nullable.
 * An absent address is addressed to nobody rather than to everyone: reading it as a match
 * handed a paid seat to whoever the forwarded link reached.
 */
it('refuses an invite whose address is absent', function (): void {
    Queue::fake();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $issued = app(InviteService::class)->issue(
        $organization,
        ['teacher@example.test'],
        OrganizationRole::Teacher,
        $organization->owner,
    );

    $token = $issued[0]['token'];
    $invite = $issued[0]['invite'];
    $invite->forceFill(['email' => null])->save();

    $stranger = User::factory()->create();

    $this->actingAs($stranger)->post('/uz/organizations/join/'.$token)->assertForbidden();

    expect(OrganizationMember::query()->where('user_id', $stranger->getKey())->exists())->toBeFalse()
        ->and($invite->fresh()->status)->toBe(OrganizationInvite::STATUS_PENDING);
});

it('refuses to issue more invites than the licence has free seats', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', [
            'emails' => ['a@example.test', 'b@example.test', 'c@example.test', 'd@example.test'],
        ])
        ->assertSessionHasErrors('emails');

    expect(OrganizationInvite::query()->count())->toBe(0);
});

it('reports the number of invitations that were really sent', function (): void {
    Queue::fake();
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', ['emails' => ['a@example.test', 'A@example.test', 'b@example.test']])
        ->assertSessionHas('status', '2 ta taklif yuborildi.')
        ->assertSessionHasNoErrors();

    expect(OrganizationInvite::query()->count())->toBe(2);
});

it('says so when an address in the batch could not be used', function (): void {
    Queue::fake();
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', ['emails' => ['a@example.test', 'ўқитувчи@example.test']])
        ->assertSessionHas('status', '1 ta taklif yuborildi.')
        ->assertSessionHasErrors(['emails' => __('auth.validation.email_format', [], 'uz')]);

    expect(OrganizationInvite::query()->pluck('email')->all())->toBe(['a@example.test']);
});

it('reports no success when no address in the batch could be used', function (): void {
    Queue::fake();
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', ['emails' => ['ўқитувчи@example.test']])
        ->assertSessionMissing('status')
        ->assertSessionHasErrors(['emails' => __('auth.validation.email_format', [], 'uz')]);

    expect(OrganizationInvite::query()->count())->toBe(0);
});

// The join code is a shared secret and must never reach the log or the response.
it('rejects an unknown join code without revealing anything about it', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/organizations/join', ['join_code' => 'ZZZZZZZZ'])
        ->assertSessionHasErrors('join_code');

    expect(OrganizationMember::query()->where('user_id', $user->getKey())->count())->toBe(0);
});

it('hides every organization entry point while the feature flag is off', function (): void {
    config()->set('organizations.enabled', false);

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $this->actingAs($organization->owner)->get('/uz/dashboard/organization')->assertNotFound();
    $this->actingAs($organization->owner)->get('/uz/checkout/team')->assertNotFound();
    $this->get('/uz/organizations/enquiry')->assertNotFound();
    $this->getJson('/api/v1/pricing/team/quote?seats=5')->assertNotFound();
});

// Regression: an admin-role invite is the owner's gated instruction. When the
// invitee already belongs as a teacher, accepting must apply the promotion
// rather than silently keeping the lower role; it must never demote.
it('applies an outranking invited role on accept for an existing member and never demotes', function (): void {
    Queue::fake();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);
    $owner = $organization->owner;

    $teacher = User::factory()->create(['email' => 'promote-me@example.test']);
    $member = OrganizationTestSupport::member($organization, $teacher, [
        'role' => OrganizationRole::Teacher->value,
    ]);

    $invites = app(InviteService::class)->issue(
        $organization,
        ['promote-me@example.test'],
        OrganizationRole::Admin,
        $owner,
    );

    app(InviteService::class)->accept($invites[0]['invite'], $teacher);

    expect(OrganizationRole::normalize($member->refresh()->role))->toBe(OrganizationRole::Admin);

    $downgrade = app(InviteService::class)->issue(
        $organization,
        ['promote-me@example.test'],
        OrganizationRole::Teacher,
        $owner,
    );

    app(InviteService::class)->accept($downgrade[0]['invite'], $teacher);

    expect(OrganizationRole::normalize($member->refresh()->role))->toBe(OrganizationRole::Admin);
});

it('audits the invite-driven promotion with the invite id and both roles', function (): void {
    Queue::fake();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);
    $owner = $organization->owner;

    $teacher = User::factory()->create(['email' => 'audit-promote@example.test']);
    OrganizationTestSupport::member($organization, $teacher, [
        'role' => OrganizationRole::Teacher->value,
    ]);

    $invite = app(InviteService::class)->issue(
        $organization,
        ['audit-promote@example.test'],
        OrganizationRole::Admin,
        $owner,
    )[0]['invite'];

    app(InviteService::class)->accept($invite, $teacher);

    $audit = \App\Models\OrganizationAuditLog::query()
        ->where('organization_id', $organization->getKey())
        ->where('action', 'member.role_promoted')
        ->latest('id')
        ->firstOrFail();

    expect((int) data_get($audit->context, 'invite_id'))->toBe($invite->getKey())
        ->and((string) data_get($audit->context, 'from'))->toBe(OrganizationRole::Teacher->value)
        ->and((string) data_get($audit->context, 'to'))->toBe(OrganizationRole::Admin->value);
});

/**
 * ARCH-07 (`reports/full-audit/2026-09-28-audit.md`): a revoke that read the invite before it was
 * accepted may not write `revoked` over `accepted` — the membership and seat it granted stand, and
 * the ledger has to say so. The stale model stands in for the concurrent request.
 */
it('leaves an accepted invite accepted when a revoke read it while it was still pending', function (): void {
    Queue::fake();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $issued = app(InviteService::class)->issue(
        $organization,
        ['teacher@example.test'],
        OrganizationRole::Teacher,
        $organization->owner,
    );

    $stale = OrganizationInvite::query()->findOrFail($issued[0]['invite']->getKey());
    expect($stale->status)->toBe(OrganizationInvite::STATUS_PENDING);

    $teacher = User::factory()->create(['email' => 'teacher@example.test']);
    app(InviteService::class)->accept($issued[0]['invite'], $teacher);

    $result = app(InviteService::class)->revoke($stale, $organization->owner);

    expect($result->status)->toBe(OrganizationInvite::STATUS_ACCEPTED)
        ->and($stale->fresh()->status)->toBe(OrganizationInvite::STATUS_ACCEPTED)
        ->and(OrganizationMember::query()->where('user_id', $teacher->getKey())->exists())->toBeTrue();
});

/**
 * ARCH-06: the capacity check travels with the batch into the service, so no caller can issue a
 * batch the check never saw. SQLite cannot schedule two transactions against each other, so the
 * organization-row lock itself is unproven here and stays on the MySQL checklist (retro-11).
 */
it('issues a batch only when it fits the free seats, at the service boundary', function (): void {
    Queue::fake();

    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 2);
    $invites = app(InviteService::class);

    $first = $invites->issueWithinSeats($organization, $licence, ['a@example.test'], OrganizationRole::Teacher, $organization->owner);
    $refused = $invites->issueWithinSeats($organization, $licence, ['b@example.test', 'c@example.test'], OrganizationRole::Teacher, $organization->owner);
    $second = $invites->issueWithinSeats($organization, $licence, ['b@example.test'], OrganizationRole::Teacher, $organization->owner);

    expect($first)->toHaveCount(1)
        ->and($refused)->toBeNull()
        ->and($second)->toHaveCount(1)
        ->and(OrganizationInvite::query()->where('status', OrganizationInvite::STATUS_PENDING)->pluck('email')->sort()->values()->all())
        ->toBe(['a@example.test', 'b@example.test']);
});

/**
 * CR-01 (`reports/full-audit/2026-09-28-code-review.md`): the controllers check the licence
 * before the batch is admitted, so a licence that lapses in between reaches the service as the
 * stale model. The service re-reads it under its lock and admits nothing on a lapsed licence.
 */
it('admits no batch on a licence that lapsed after the caller read it', function (): void {
    Queue::fake();

    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);

    expect($licence->isUsable())->toBeTrue();

    \App\Models\OrganizationSubscription::query()
        ->whereKey($licence->getKey())
        ->update(['current_period_ends_at' => now()->subMinute()]);

    expect(fn () => app(InviteService::class)->issueWithinSeats(
        $organization,
        $licence,
        ['late@example.test'],
        OrganizationRole::Teacher,
        $organization->owner,
    ))->toThrow(\App\Exceptions\Organizations\SeatConflictException::class);

    expect(OrganizationInvite::query()->where('email', 'late@example.test')->exists())->toBeFalse();
});

it('admits no batch against a licence of another organization', function (): void {
    Queue::fake();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $foreign = OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 3);

    expect(fn () => app(InviteService::class)->issueWithinSeats(
        $organization,
        $foreign,
        ['foreign@example.test'],
        OrganizationRole::Teacher,
        $organization->owner,
    ))->toThrow(\App\Exceptions\Organizations\SeatConflictException::class);

    expect(OrganizationInvite::query()->where('email', 'foreign@example.test')->exists())->toBeFalse();
});

/**
 * CR-01's in-lock refusal reaches the web form as the same `emails` error its precheck gives,
 * not as the exception's own `seats` rendering.
 */
it('answers a licence that lapsed inside the admission lock with the licence error on the form', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $this->mock(InviteService::class)
        ->shouldReceive('issueWithinSeats')
        ->once()
        ->andThrow(\App\Exceptions\Organizations\SeatConflictException::of(\App\Exceptions\Organizations\SeatConflictException::LICENCE_INACTIVE));

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', ['emails' => ['late@example.test']])
        ->assertSessionHasErrors(['emails' => __('organization.errors.licence_inactive')]);
});

/**
 * DB-04 rewrote the same-address revoke to write by primary key; re-inviting an address still
 * leaves exactly one live invite for it, and an address already redeemed is not reopened.
 */
it('revokes the outstanding invite of a re-invited address and nothing else', function (): void {
    Queue::fake();

    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 5);
    $invites = app(InviteService::class);

    $first = $invites->issueWithinSeats($organization, $licence, ['again@example.test', 'other@example.test'], OrganizationRole::Teacher, $organization->owner);
    $second = $invites->issueWithinSeats($organization, $licence, ['again@example.test'], OrganizationRole::Teacher, $organization->owner);

    expect($first[0]['invite']->fresh()->status)->toBe(OrganizationInvite::STATUS_REVOKED)
        ->and($first[1]['invite']->fresh()->status)->toBe(OrganizationInvite::STATUS_PENDING)
        ->and($second[0]['invite']->fresh()->status)->toBe(OrganizationInvite::STATUS_PENDING)
        ->and(OrganizationInvite::query()->where('email', 'again@example.test')->where('status', OrganizationInvite::STATUS_PENDING)->count())->toBe(1);
});
