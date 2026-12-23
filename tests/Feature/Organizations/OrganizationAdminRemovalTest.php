<?php

use App\Enums\OrganizationRole;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    $this->seed(PlansSeeder::class);
    config(['organizations.enabled' => true]);
});

it('lets only the owner remove an admin', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization);
    $admin = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);
    $second = OrganizationTestSupport::member($organization, null, ['role' => OrganizationRole::Admin->value]);
    $teacher = OrganizationTestSupport::member($organization);

    $gate = fn (User $actor) => Gate::forUser($actor);

    expect($gate($admin->user)->allows('delete', $second))->toBeFalse()
        ->and($gate($admin->user)->allows('delete', $teacher))->toBeTrue()
        ->and($gate($admin->user)->allows('delete', $admin))->toBeTrue()
        ->and($gate($owner)->allows('delete', $second))->toBeTrue();

    $this->actingAs($admin->user)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->delete('/uz/dashboard/organization/members/'.$second->getKey())
        ->assertForbidden();

    expect($second->fresh()->role)->toBe(OrganizationRole::Admin);

    $this->actingAs($admin->user)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->deleteJson('/api/v1/organizations/'.$organization->uuid.'/members/'.$second->getKey(), [], trustedBrowserApiHeaders())
        ->assertForbidden();

    expect($second->fresh()->role)->toBe(OrganizationRole::Admin);

    $this->actingAs($owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->delete('/uz/dashboard/organization/members/'.$second->getKey())
        ->assertRedirect();

    expect($second->fresh()->role)->toBe(OrganizationRole::Teacher);
});

it('revokes pending admin invites when ownership moves and keeps teacher invites', function (): void {
    $owner = User::factory()->create();
    $successor = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $invites = app(InviteService::class);
    $admin = $invites->issue($organization, ['admin@example.test'], OrganizationRole::Admin, $owner)[0]['invite'];
    $teacher = $invites->issue($organization, ['teacher@example.test'], OrganizationRole::Teacher, $owner)[0]['invite'];

    $organization->forceFill(['owner_user_id' => $successor->getKey()])->save();
    app(OrganizationService::class)->syncOwnerMembership($organization, (int) $owner->getKey());

    expect($admin->fresh()->status)->toBe(OrganizationInvite::STATUS_REVOKED)
        ->and($teacher->fresh()->status)->toBe(OrganizationInvite::STATUS_PENDING);
});
