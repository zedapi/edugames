<?php

use App\Enums\OrganizationInvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Filament\Widgets\Organizations\OrganizationMetricsWidget;
use App\Models\Notification;
use App\Models\OrganizationAuditLog;
use App\Models\OrganizationInvite;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Organizations\OrganizationAbuseService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationMetricsService;
use App\Services\Organizations\OrganizationNotificationService;
use App\Services\Organizations\OrganizationService;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

function organizationApiHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/dashboard/organization/members',
    ];
}

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    Queue::fake();
    NotificationFacade::fake();
});

it('issues invites over the JSON API and refuses to overfill the licence', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 2);

    $this->actingAs($owner)
        ->withHeaders(organizationApiHeaders())
        ->postJson("/api/v1/organizations/{$organization->uuid}/invites", [
            'emails' => ['first@example.test', 'second@example.test'],
        ])
        ->assertCreated()
        ->assertJsonPath('code', 'invites_issued')
        ->assertJsonCount(2, 'data.invites');

    $this->actingAs($owner)
        ->withHeaders(organizationApiHeaders())
        ->postJson("/api/v1/organizations/{$organization->uuid}/invites", [
            'emails' => ['a@example.test', 'b@example.test', 'c@example.test'],
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'no_free_seat');
});

it('refuses an admin-role invite from anyone but the owner', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 5);

    $admin = User::factory()->create();
    OrganizationTestSupport::member($organization, $admin, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($admin)
        ->withHeaders(organizationApiHeaders())
        ->postJson("/api/v1/organizations/{$organization->uuid}/invites", [
            'emails' => ['teacher@example.test'],
            'role' => OrganizationRole::Admin->value,
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'owner_only_admin_role');
});

it('revokes an invite only within its own organization', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 3);

    $other = OrganizationTestSupport::organization();
    $foreignInvite = OrganizationInvite::query()->create([
        'organization_id' => $other->getKey(),
        'email' => 'outsider@example.test',
        'token_hash' => hash('sha256', Str::random(48)),
        'role' => OrganizationRole::Teacher->value,
        'status' => OrganizationInvite::STATUS_PENDING,
        'invited_by_user_id' => $other->owner_user_id,
        'expires_at' => now()->addDays(14),
    ]);

    $this->actingAs($owner)
        ->withHeaders(organizationApiHeaders())
        ->postJson("/api/v1/organizations/{$organization->uuid}/invites", ['emails' => ['mine@example.test']])
        ->assertCreated();

    $own = OrganizationInvite::query()->where('organization_id', $organization->getKey())->firstOrFail();

    $this->actingAs($owner)
        ->withHeaders(organizationApiHeaders())
        ->deleteJson("/api/v1/organizations/{$organization->uuid}/invites/{$foreignInvite->getKey()}")
        ->assertNotFound();

    $this->actingAs($owner)
        ->withHeaders(organizationApiHeaders())
        ->deleteJson("/api/v1/organizations/{$organization->uuid}/invites/{$own->getKey()}")
        ->assertOk();

    expect($own->refresh()->status)->toBe(OrganizationInvite::STATUS_REVOKED)
        ->and($foreignInvite->refresh()->status)->toBe(OrganizationInvite::STATUS_PENDING);
});

it('suspends a seat over the JSON API and rejects suspending an unheld seat', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 3);

    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);
    app(SeatService::class)->activate($member);

    $this->actingAs($owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->withHeaders(organizationApiHeaders())
        ->patchJson("/api/v1/organizations/{$organization->uuid}/members/{$member->getKey()}", [
            'seat_action' => 'suspend',
        ])
        ->assertOk()
        ->assertJsonPath('data.seat_status', SeatStatus::Suspended->value);

    $released = OrganizationTestSupport::member($organization);

    $this->actingAs($owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->withHeaders(organizationApiHeaders())
        ->patchJson("/api/v1/organizations/{$organization->uuid}/members/{$released->getKey()}", [
            'seat_action' => 'suspend',
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'seat_not_held');
});

/**
 * An ownership transfer leaves the previous owner `admin` with no seat. A management role
 * outlives its seat and `manage` still answers yes for them, so refusing on the seat alone
 * left the console with no way to take the role back.
 */
it('removes the seatless admin an ownership transfer left behind', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 3);

    $successor = User::factory()->create();
    $organization->forceFill(['owner_user_id' => $successor->getKey()])->save();
    app(OrganizationService::class)->syncOwnerMembership($organization, (int) $owner->getKey());

    $previous = OrganizationMember::query()
        ->where('organization_id', $organization->getKey())
        ->where('user_id', $owner->getKey())
        ->firstOrFail();

    expect($previous->role)->toBe(OrganizationRole::Admin)
        ->and($previous->consumesSeat())->toBeFalse();

    $this->actingAs($successor)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->withHeaders(organizationApiHeaders())
        ->deleteJson("/api/v1/organizations/{$organization->uuid}/members/{$previous->getKey()}")
        ->assertOk()
        ->assertJsonPath('code', 'seat_released');

    expect($previous->fresh()->role)->toBe(OrganizationRole::Teacher);
});

it('refuses a member update aimed at another organization', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 3);

    $other = OrganizationTestSupport::organization();
    $foreign = OrganizationTestSupport::member($other);

    $this->actingAs($owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->withHeaders(organizationApiHeaders())
        ->patchJson("/api/v1/organizations/{$organization->uuid}/members/{$foreign->getKey()}", [
            'role' => OrganizationRole::Admin->value,
        ])
        ->assertNotFound();

    expect(OrganizationMember::query()->whereKey($foreign->getKey())->value('role'))
        ->toBe(OrganizationRole::Teacher);
});

it('exports the usage table as UTF-8 CSV for managers only', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 3);

    $teacher = User::factory()->create(['name' => 'Ozoda Karimova']);
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $teacher));

    $response = $this->actingAs($owner)->get('/uz/dashboard/organization/usage/export');
    $response->assertOk();
    $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $csv = $response->streamedContent();

    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->and($csv)->toContain('Ozoda Karimova');

    $this->actingAs($teacher)
        ->get('/uz/dashboard/organization/usage/export')
        ->assertForbidden();
});

it('warns the managers once when seat reassignments pass the multiplier', function (): void {
    config()->set('organizations.seat_reassign_multiplier', 1);

    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 1);
    $seats = app(SeatService::class);

    foreach (range(1, 2) as $round) {
        $member = OrganizationTestSupport::member($organization);
        $seats->activate($member);
        $seats->release($member, OrganizationMember::RELEASE_ADMIN_REMOVED);
    }

    $usage = app(OrganizationAbuseService::class)->reassignmentUsage($licence->refresh());

    expect($usage['limit'])->toBe(1)
        ->and($usage['used'])->toBe(2)
        ->and($usage['exceeded'])->toBeTrue();

    expect(OrganizationAuditLog::query()
        ->where('organization_id', $organization->getKey())
        ->where('action', OrganizationAbuseService::REASSIGN_WARNING_ACTION)
        ->count())->toBe(1);
});

it('never blocks an activation because of the reassignment limit', function (): void {
    config()->set('organizations.seat_reassign_multiplier', 1);

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 1);
    $seats = app(SeatService::class);

    foreach (range(1, 3) as $round) {
        $member = OrganizationTestSupport::member($organization);
        $seats->activate($member);

        expect($member->refresh()->seat_status)->toBe(SeatStatus::Active);

        $seats->release($member, OrganizationMember::RELEASE_ADMIN_REMOVED);
    }
});

it('reports a shared account once per month and blocks nothing', function (): void {
    config()->set('organizations.shared_account_device_threshold', 2);

    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 3);

    $teacher = User::factory()->create(['name' => 'Shared Teacher']);
    $member = OrganizationTestSupport::member($organization, $teacher);
    app(SeatService::class)->activate($member);

    foreach (range(1, 3) as $index) {
        DB::table('user_known_devices')->insert([
            'user_id' => $teacher->getKey(),
            'fingerprint' => 'fp-'.$index,
            'recognition_hash' => hash('sha256', 'rec-'.$index),
            'device_name' => 'Device '.$index,
            'user_agent_hash' => hash('sha256', 'ua-'.$index),
            'first_seen_at' => now()->subDays(5),
            'last_seen_at' => now(),
        ]);
    }

    $abuse = app(OrganizationAbuseService::class);

    expect($abuse->reportSharedAccounts($organization))->toBe(1)
        ->and($abuse->reportSharedAccounts($organization))->toBe(0)
        ->and($member->refresh()->seat_status)->toBe(SeatStatus::Active);
});

it('computes the product metrics from real seat, invite and invoice state', function (): void {
    $owner = User::factory()->create(['last_login_at' => now()->subDay()]);
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 4, [
        'current_period_ends_at' => now()->addDays(10),
    ]);

    $teacher = User::factory()->create(['last_login_at' => now()->subDays(3)]);
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $teacher));

    $dormant = User::factory()->create(['last_login_at' => now()->subDays(90)]);
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $dormant));

    $stale = OrganizationInvite::query()->create([
        'organization_id' => $organization->getKey(),
        'email' => 'stale@example.test',
        'token_hash' => hash('sha256', Str::random(48)),
        'role' => OrganizationRole::Teacher->value,
        'status' => OrganizationInvite::STATUS_PENDING,
        'invited_by_user_id' => $owner->getKey(),
        'expires_at' => now()->addDay(),
    ]);

    $stale->forceFill(['created_at' => now()->subDays(40)])->save();

    OrganizationInvoice::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => 'EG-2026-000001',
        'organization_id' => $organization->getKey(),
        'organization_subscription_id' => $licence->getKey(),
        'status' => OrganizationInvoiceStatus::Paid->value,
        'kind' => OrganizationInvoice::KIND_NEW,
        'seats' => 4,
        'unit_price_minor' => 19_900_000,
        'subtotal_minor' => 71_071_429,
        'vat_rate_bp' => 1200,
        'vat_minor' => 8_528_571,
        'total_minor' => 79_600_000,
        'currency' => 'UZS',
        'issued_at' => now()->subDays(9),
        'due_at' => now()->subDays(1),
        'paid_at' => now()->subDays(3),
    ]);

    $metrics = app(OrganizationMetricsService::class);
    $platform = $metrics->platform();

    expect($platform['seats_paid'])->toBe(4)
        ->and($platform['seats_used'])->toBe(2)
        ->and($platform['seat_activation_rate'])->toBe(0.5)
        ->and($platform['invites_pending_stale'])->toBe(1)
        ->and($platform['licences_expiring_soon'])->toBe(1)
        ->and($platform['invoice_dso_days'])->toBe(6.0);

    $perOrganization = $metrics->forOrganization($organization->refresh());

    expect($perOrganization['teacher_mau'])->toBe(1)
        ->and($perOrganization['invoices_outstanding'])->toBe(0);
});

it('claims one licence reminder per school even when two expire on the same day', function (): void {
    $first = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($first, 2, ['current_period_ends_at' => now()->addDays(7)]);

    $second = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($second, 2, ['current_period_ends_at' => now()->addDays(7)]);

    config()->set('organizations.licence_reminder_days', [7]);

    $this->artisan('organizations:maintain')->assertSuccessful();

    expect(DB::table('subscription_reminder_sends')->whereNull('subscription_id')->count())->toBe(2);

    $this->artisan('organizations:maintain')->assertSuccessful();

    expect(DB::table('subscription_reminder_sends')->whereNull('subscription_id')->count())->toBe(2);
});

it('renders the admin metrics widget from live licence state', function (): void {
    app(RolesAndPermissionsSeeder::class)->run();

    $staff = User::factory()->create();
    $staff->assignRole('superadmin');

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 4);
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));

    $this->actingAs($staff, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(OrganizationMetricsWidget::class)
        ->assertOk()
        ->assertSee('25%')
        ->assertSee(__('organization.admin.metrics.seat_activation'));
});

it('reports an overdue invoice to the managers once and never changes its status', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 3);

    $invoice = OrganizationInvoice::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => 'EG-2026-000009',
        'organization_id' => $organization->getKey(),
        'organization_subscription_id' => $licence->getKey(),
        'status' => OrganizationInvoiceStatus::Issued->value,
        'kind' => OrganizationInvoice::KIND_NEW,
        'seats' => 3,
        'unit_price_minor' => 19_900_000,
        'subtotal_minor' => 53_303_571,
        'vat_rate_bp' => 1200,
        'vat_minor' => 6_396_429,
        'total_minor' => 59_700_000,
        'currency' => 'UZS',
        'issued_at' => now()->subDays(20),
        'due_at' => now()->subDays(10),
    ]);

    $invoices = app(OrganizationInvoiceService::class);

    expect($invoices->markOverdueForReview())->toBe(1)
        ->and($invoices->markOverdueForReview())->toBe(1);

    expect(OrganizationAuditLog::query()
        ->where('organization_id', $organization->getKey())
        ->where('action', OrganizationInvoiceService::OVERDUE_ACTION)
        ->count())->toBe(1);

    expect(Notification::query()->where('message_key', 'organization.notifications.invoice_overdue')->count())->toBe(1);

    expect($invoice->refresh()->status)->toBe(OrganizationInvoiceStatus::Issued);
});

it('names the manager audience from owner and admin roles only', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 5);

    $admin = User::factory()->create();
    OrganizationTestSupport::member($organization, $admin, ['role' => OrganizationRole::Admin->value]);

    $teacher = User::factory()->create();
    OrganizationTestSupport::member($organization, $teacher);

    $managers = app(OrganizationNotificationService::class)->managers($organization)->pluck('id')->all();

    expect($managers)->toContain($owner->getKey())
        ->toContain($admin->getKey())
        ->not->toContain($teacher->getKey());
});

// A role change is fresher intent than any invite that predates it: demoting a
// member back to teacher must revoke their pending admin invite, or accepting
// the stale invite would silently re-promote them.
it('revokes a pending admin invite when the member is demoted to teacher', function (): void {
    Queue::fake();

    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 5);

    $teacher = User::factory()->create(['email' => 'stale-admin@example.test']);
    $member = OrganizationTestSupport::member($organization, $teacher, [
        'role' => OrganizationRole::Admin->value,
    ]);

    $invite = app(\App\Services\Organizations\InviteService::class)->issue(
        $organization,
        ['stale-admin@example.test'],
        OrganizationRole::Admin,
        $owner,
    )[0]['invite'];

    $this->actingAs($owner)
        ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->withHeaders(organizationApiHeaders())
        ->patchJson("/api/v1/organizations/{$organization->uuid}/members/{$member->getKey()}", [
            'role' => OrganizationRole::Teacher->value,
        ])
        ->assertOk()
        ->assertJsonPath('data.role', OrganizationRole::Teacher->value);

    expect($invite->refresh()->status)->toBe(OrganizationInvite::STATUS_REVOKED);
});

// The third demote writer: removing an admin (or an admin leaving) revokes the
// management role in the seat lifecycle, so it must sweep pending admin invites
// exactly as the explicit role-change writers do.
it('revokes a pending admin invite when an admin is removed through the seat lifecycle', function (): void {
    Queue::fake();

    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 5);

    $admin = User::factory()->create(['email' => 'lifecycle-admin@example.test']);
    $member = OrganizationTestSupport::member($organization, $admin, [
        'role' => OrganizationRole::Admin->value,
    ]);
    app(SeatService::class)->activate($member);

    $invite = app(\App\Services\Organizations\InviteService::class)->issue(
        $organization,
        ['lifecycle-admin@example.test'],
        OrganizationRole::Admin,
        $owner,
    )[0]['invite'];

    app(SeatService::class)->release($member->fresh(), OrganizationMember::RELEASE_ADMIN_REMOVED);

    expect(OrganizationRole::normalize($member->fresh()->role))->toBe(OrganizationRole::Teacher)
        ->and($invite->refresh()->status)->toBe(OrganizationInvite::STATUS_REVOKED);
});

/**
 * CR-01's in-lock refusal keeps the API envelope its precheck uses: 409 `licence_inactive`.
 */
it('answers a licence that lapsed inside the admission lock with the licence error envelope', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 2);

    $this->mock(\App\Services\Organizations\InviteService::class)
        ->shouldReceive('issueWithinSeats')
        ->once()
        ->andThrow(\App\Exceptions\Organizations\SeatConflictException::of(\App\Exceptions\Organizations\SeatConflictException::LICENCE_INACTIVE));

    $this->actingAs($owner)
        ->withHeaders(organizationApiHeaders())
        ->postJson("/api/v1/organizations/{$organization->uuid}/invites", ['emails' => ['late@example.test']])
        ->assertStatus(409)
        ->assertJsonPath('code', 'licence_inactive');
});
