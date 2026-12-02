<?php

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Organizations\OrganizationTestSupport;

/**
 * The console routes live under the `{locale}` prefix, which binds the locale as the
 * first positional controller argument. A model parameter declared before it receives
 * the locale string instead of the model, so every one of these routes is driven
 * through its real localized URL.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    Queue::fake();
});

function seatedOrganization(): array
{
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 5);

    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);
    app(SeatService::class)->activate($member);

    return [$owner, $organization, $member->refresh()];
}

it('suspends a seat through the localized members route', function (): void {
    [$owner, , $member] = seatedOrganization();

    $this->actingAs($owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->patch("/uz/dashboard/organization/members/{$member->getKey()}", ['seat_action' => 'suspend'])
        ->assertRedirect();

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Suspended);
});

it('releases a seat through the localized members route', function (): void {
    [$owner, $organization, $member] = seatedOrganization();

    $this->actingAs($owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->delete("/uz/dashboard/organization/members/{$member->getKey()}")
        ->assertRedirect();

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Removed)
        ->and((int) $organization->currentLicence()->seats_used)->toBe(0);
});

it('approves a join request through the localized decide route and seats the teacher', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 5);

    $teacher = User::factory()->create();
    OrganizationTestSupport::member($organization, $teacher, ['joined_via' => 'join_code']);

    $joinRequest = OrganizationJoinRequest::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $teacher->getKey(),
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);

    $this->actingAs($owner)
        ->post("/uz/dashboard/organization/join-requests/{$joinRequest->getKey()}/decide", ['decision' => 'approve'])
        ->assertRedirect();

    expect($joinRequest->refresh()->status)->toBe(OrganizationJoinRequest::STATUS_APPROVED);

    $seat = OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('user_id', $teacher->getKey())
        ->firstOrFail();

    expect($seat->seat_status)->toBe(SeatStatus::Active)
        ->and($seat->subscription_id)->not->toBeNull();
});

it('rejects a join request through the localized decide route without taking a seat', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 5);

    $teacher = User::factory()->create();
    OrganizationTestSupport::member($organization, $teacher, ['joined_via' => 'join_code']);

    $joinRequest = OrganizationJoinRequest::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $teacher->getKey(),
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);

    $this->actingAs($owner)
        ->post("/uz/dashboard/organization/join-requests/{$joinRequest->getKey()}/decide", ['decision' => 'reject'])
        ->assertRedirect();

    expect($joinRequest->refresh()->status)->toBe(OrganizationJoinRequest::STATUS_REJECTED)
        ->and((int) $licence->refresh()->seats_used)->toBe(0);
});

it('refuses a decision on a join request that belongs to another organization', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 5);

    $other = OrganizationTestSupport::organization();
    $outsider = User::factory()->create();
    OrganizationTestSupport::member($other, $outsider);

    $foreign = OrganizationJoinRequest::query()->create([
        'organization_id' => $other->getKey(),
        'user_id' => $outsider->getKey(),
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);

    $this->actingAs($owner)
        ->post("/uz/dashboard/organization/join-requests/{$foreign->getKey()}/decide", ['decision' => 'approve'])
        ->assertNotFound();

    expect($foreign->refresh()->status)->toBe(OrganizationJoinRequest::STATUS_PENDING);
});

it('changes a member role through the localized members route', function (): void {
    [$owner, , $member] = seatedOrganization();

    $this->actingAs($owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->patch("/uz/dashboard/organization/members/{$member->getKey()}", ['role' => OrganizationRole::Admin->value])
        ->assertRedirect();

    expect($member->refresh()->role)->toBe(OrganizationRole::Admin);
});
