<?php

use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Models\FeatureUsage;
use App\Models\OrganizationInvite;
use App\Models\OrganizationMember;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Materials\MaterialUsageService;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
});

// 8. Concurrency: the last free seat is handed out exactly once.
it('activates exactly one of two teachers competing for the last free seat', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 1);

    $first = OrganizationTestSupport::member($organization);
    $second = OrganizationTestSupport::member($organization);

    $seats = app(SeatService::class);
    $seats->activate($first);

    expect(fn () => $seats->activate($second))
        ->toThrow(SeatConflictException::class);

    expect($licence->refresh()->seats_used)->toBe(1)
        ->and(OrganizationMember::query()->whereIn('seat_status', SeatStatus::seatConsumingValues())->count())->toBe(1);
});

// 9. Release ends the team entitlement and frees the seat.
it('expires the mirror and drops the teacher off team limits on release', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);
    $mirrorId = (int) $member->refresh()->subscription_id;

    $seatedSnapshot = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    app(SeatService::class)->release($member, OrganizationMember::RELEASE_ADMIN_REMOVED);

    $mirror = Subscription::query()->findOrFail($mirrorId);
    $releasedSnapshot = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    expect($seatedSnapshot['limit'])->toBe(40)
        ->and($mirror->status)->toBe(SubscriptionStatus::Cancelled)
        ->and($mirror->exists)->toBeTrue()
        ->and($member->refresh()->held_seat_user_id)->toBeNull()
        ->and($licence->refresh()->seats_used)->toBe(0)
        // This teacher never received a free period before taking the seat, so the
        // release hands them the grant the seat had postponed rather than nothing.
        ->and($releasedSnapshot['allowed'])->toBeTrue()
        ->and($releasedSnapshot['limit'])->toBe(3);
});

// The seat interrupts the one-time free grant; it must not consume it.
it('hands the unused remainder of the free plan back when the seat ends', function (): void {
    $teacher = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($teacher);

    $free = Subscription::query()->where('user_id', $teacher->getKey())->firstOrFail();
    $freeEndsAt = $free->current_period_ends_at?->toIso8601String();
    $freeStartsAt = $free->current_period_starts_at?->toIso8601String();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);

    $free->refresh();
    $seatedSnapshot = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    expect($free->status)->toBe(SubscriptionStatus::Cancelled)
        ->and($free->cancellation_reason)->toBe(SeatService::PERSONAL_PAUSED_REASON)
        // The period is never shortened, so the remainder survives the seat.
        ->and($free->current_period_ends_at?->toIso8601String())->toBe($freeEndsAt)
        ->and($seatedSnapshot['limit'])->toBe(40);

    app(SeatService::class)->release($member->refresh(), OrganizationMember::RELEASE_ADMIN_REMOVED);

    $free->refresh();
    $teacher->refresh()->unsetRelation('activeSubscription');
    $restoredSnapshot = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    expect($free->status)->toBe(SubscriptionStatus::Active)
        ->and($free->cancellation_reason)->toBeNull()
        ->and($free->current_period_starts_at?->toIso8601String())->toBe($freeStartsAt)
        ->and($free->current_period_ends_at?->toIso8601String())->toBe($freeEndsAt)
        ->and($restoredSnapshot['allowed'])->toBeTrue()
        ->and($restoredSnapshot['limit'])->toBe(3)
        ->and(Subscription::query()->where('user_id', $teacher->getKey())->count())->toBe(2);
});

it('hands the free grant back on its original anchor when the window elapsed during the seat', function (): void {
    $teacher = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($teacher);

    // The grant is two months old, so a resume that re-anchored it would be visible
    // in both the anchor and the bucket the two materials below are counted in.
    $free = Subscription::query()->where('user_id', $teacher->getKey())->firstOrFail();
    $free->forceFill([
        'current_period_starts_at' => now()->subMonths(2),
        'starts_at' => now()->subMonths(2),
    ])->save();
    $teacher->unsetRelation('activeSubscription');

    $usage = app(MaterialUsageService::class);
    $usage->consume($teacher, 'crossword');
    $usage->consume($teacher, 'crossword');

    $anchor = $free->refresh()->current_period_starts_at?->toIso8601String();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);

    // The grant's window ran out while the school was paying for the seat.
    $free->forceFill([
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
    ])->save();

    app(SeatService::class)->release($member->refresh(), OrganizationMember::RELEASE_ADMIN_REMOVED);

    $free->refresh();
    $snapshot = $usage->snapshot($teacher->fresh(), 'crossword');

    // The grant does not expire, so the teacher comes back to it — on the anchor it
    // already had, with the two materials they had already spent still spent.
    expect($free->status)->toBe(SubscriptionStatus::Active)
        ->and($free->cancellation_reason)->toBeNull()
        ->and($free->current_period_starts_at?->toIso8601String())->toBe($anchor)
        ->and($free->current_period_ends_at?->greaterThan(now()))->toBeTrue()
        ->and($snapshot['allowed'])->toBeTrue()
        ->and($snapshot['limit'])->toBe(3)
        ->and($snapshot['used'])->toBe(2)
        ->and($snapshot['remaining'])->toBe(1)
        ->and(Subscription::query()->where('user_id', $teacher->getKey())->count())->toBe(2);
});

it('keeps the free remainder available while a seat is suspended', function (): void {
    $teacher = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($teacher);

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $member = OrganizationTestSupport::member($organization, $teacher);

    $seats = app(SeatService::class);
    $seats->activate($member);
    $seats->suspend($member->refresh());

    $suspended = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    $seats->resume($member->refresh());

    $resumed = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    expect($suspended['limit'])->toBe(3)
        ->and($resumed['limit'])->toBe(40);
});

it('grants the one-time free plan on release to a teacher who never held a subscription', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    // Reserving does not create a mirror, so this teacher reaches release with no
    // subscription history at all and the single free grant still applies.
    $member->forceFill([
        'seat_status' => SeatStatus::PendingPersonalExpiry->value,
        'held_seat_user_id' => $teacher->getKey(),
    ])->save();

    app(SeatService::class)->release($member, OrganizationMember::RELEASE_MEMBER_LEFT);

    $teacher->refresh()->unsetRelation('activeSubscription');

    expect($teacher->activeSubscription()->with('plan')->first()?->plan?->code)->toBe('free');
});

// 10. Per-seat limits, not a pool.
it('counts each teacher usage against their own seat without touching another teacher', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);

    $first = User::factory()->create();
    $second = User::factory()->create();

    app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $first));
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $second));

    $usage = app(MaterialUsageService::class);
    $usage->consume($first, 'crossword');
    $usage->consume($first, 'crossword');

    $firstSnapshot = $usage->snapshot($first->fresh(), 'crossword');
    $secondSnapshot = $usage->snapshot($second->fresh(), 'crossword');

    expect($firstSnapshot['used'])->toBe(2)
        ->and($secondSnapshot['used'])->toBe(0)
        ->and($firstSnapshot['limit'])->toBe(40)
        ->and($secondSnapshot['limit'])->toBe(40);
});

// 19. Held-seat uniqueness across organizations.
it('refuses a seat in a second organization while a reservation is held in the first', function (): void {
    $teacher = User::factory()->create();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $teacher->getKey(),
        'plan_id' => $vip->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonths(6),
        'starts_at' => now(),
        'ends_at' => now()->addMonths(6),
    ]);

    $organizationA = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organizationA, 3);
    $memberA = OrganizationTestSupport::member($organizationA, $teacher);
    app(SeatService::class)->activate($memberA);

    expect($memberA->refresh()->seat_status)->toBe(SeatStatus::PendingPersonalExpiry)
        ->and($memberA->held_seat_user_id)->toBe((int) $teacher->getKey());

    $organizationB = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organizationB, 3);
    $memberB = OrganizationTestSupport::member($organizationB, $teacher);

    expect(fn () => app(SeatService::class)->activate($memberB))
        ->toThrow(SeatConflictException::class);
});

// A paid personal plan is never cut short: the seat waits for it and the scheduler
// promotes the reservation the moment the paid period ends.
it('reserves the seat behind a paid plan and promotes it automatically when that plan ends', function (): void {
    $teacher = User::factory()->create();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();

    $personal = Subscription::query()->create([
        'user_id' => $teacher->getKey(),
        'plan_id' => $vip->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonths(11),
        'current_period_ends_at' => now()->addDays(20),
        'starts_at' => now()->subMonths(11),
        'ends_at' => now()->addDays(20),
    ]);

    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);

    // Reserved, not active: the paid plan keeps running and the seat is already
    // counted so the admin's seat total stays truthful.
    expect($member->refresh()->seat_status)->toBe(SeatStatus::PendingPersonalExpiry)
        ->and($member->subscription_id)->toBeNull()
        ->and($licence->refresh()->seats_used)->toBe(1)
        ->and($personal->refresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($personal->current_period_ends_at?->isFuture())->toBeTrue();

    expect(app(SeatService::class)->promoteExpiredReservations())->toBe(0)
        ->and($member->refresh()->seat_status)->toBe(SeatStatus::PendingPersonalExpiry);

    // The paid period runs out; the next maintenance pass switches the teacher over.
    $personal->forceFill([
        'current_period_ends_at' => now()->subMinute(),
        'ends_at' => now()->subMinute(),
    ])->save();

    expect(app(SeatService::class)->promoteExpiredReservations())->toBe(1);

    $member->refresh();
    $teacher->refresh()->unsetRelation('activeSubscription');

    expect($member->seat_status)->toBe(SeatStatus::Active)
        ->and($member->subscription_id)->not->toBeNull()
        ->and($licence->refresh()->seats_used)->toBe(1)
        ->and(app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword')['limit'])->toBe(40);
});

// 20. Suspend then resume must not reset the quota.
it('keeps the same remaining quota across a suspend and resume cycle', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    $seats = app(SeatService::class);
    $seats->activate($member);

    $usage = app(MaterialUsageService::class);
    $usage->consume($teacher, 'crossword');
    $usage->consume($teacher, 'crossword');

    $mirrorId = (int) $member->refresh()->subscription_id;
    $anchor = Subscription::query()->findOrFail($mirrorId)->current_period_starts_at?->toIso8601String();

    $seats->suspend($member);

    $teacher->refresh()->unsetRelation('activeSubscription');
    $suspendedSnapshot = $usage->snapshot($teacher->fresh(), 'crossword');

    $seats->resume($member->refresh());

    $teacher->refresh()->unsetRelation('activeSubscription');
    $resumedSnapshot = $usage->snapshot($teacher->fresh(), 'crossword');
    $mirror = Subscription::query()->findOrFail($mirrorId);

    // Suspension ends the team entitlement without spending the free grant this
    // teacher never used, so they wait read-only; the mirror and its bucket are untouched.
    expect($suspendedSnapshot['allowed'])->toBeFalse()
        ->and(Subscription::query()->where('user_id', $teacher->getKey())->count())->toBe(1)
        ->and((int) $member->refresh()->subscription_id)->toBe($mirrorId)
        ->and($mirror->current_period_starts_at?->toIso8601String())->toBe($anchor)
        ->and($resumedSnapshot['used'])->toBe(2)
        ->and($resumedSnapshot['limit'])->toBe(40);
});

// 16. An early renewal extends the live period; it never opens a new one, so the
// school cannot farm a fresh allowance by renewing ahead of time (CR-05).
it('extends the live period on an early renewal without resetting a single quota bucket', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);
    app(MaterialUsageService::class)->consume($teacher, 'crossword');

    $usageRowIdsBefore = FeatureUsage::query()->orderBy('id')->pluck('id')->all();
    $originalEnd = $licence->refresh()->current_period_ends_at;
    $mirrorAnchorBefore = Subscription::query()
        ->findOrFail($member->refresh()->subscription_id)
        ->current_period_starts_at?->toIso8601String();

    app(OrganizationLicenceService::class)->renew($licence, [
        'seats' => 5,
        'unit_price_minor' => 19_900_000,
        'total_gross_minor' => 99_500_000,
    ]);

    $licence->refresh();
    $mirror = Subscription::query()->findOrFail($member->refresh()->subscription_id);
    $teacher->refresh()->unsetRelation('activeSubscription');
    $snapshot = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    expect(App\Models\OrganizationSubscription::query()->where('organization_id', $organization->getKey())->count())->toBe(1)
        ->and($licence->seats_paid)->toBe(5)
        // The paid-for days are added on top of the old end date, never restarted.
        ->and($licence->current_period_ends_at?->greaterThan($originalEnd))->toBeTrue()
        // The licence anchor never lands in the future: it feeds the add-seats proration.
        ->and($licence->current_period_starts_at?->isFuture())->toBeFalse()
        // feature_usages is keyed on the MIRROR anchor, so an early renewal leaves it
        // untouched and the spent allowance survives.
        ->and($mirror->current_period_starts_at?->toIso8601String())->toBe($mirrorAnchorBefore)
        ->and(FeatureUsage::query()->whereIn('id', $usageRowIdsBefore)->count())->toBe(count($usageRowIdsBefore))
        ->and($snapshot['used'])->toBe(1)
        ->and($snapshot['limit'])->toBe(40);
});

// 16b. A renewal after the licence lapsed is a genuine new period, so the bucket does
// roll over there.
it('opens a fresh quota bucket when the renewal follows a lapsed licence', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);
    app(MaterialUsageService::class)->consume($teacher, 'crossword');

    // The licence has to be genuinely stale, not stale-in-the-same-second, or the
    // anchor lands on the value it already held and nothing rolls over.
    $this->travelTo(now()->addYear());

    app(OrganizationLicenceService::class)->renew($licence->refresh(), [
        'seats' => 3,
        'unit_price_minor' => 19_900_000,
        'total_gross_minor' => 59_700_000,
    ]);

    $mirror = Subscription::query()->findOrFail($member->refresh()->subscription_id);
    $teacher->refresh()->unsetRelation('activeSubscription');
    $snapshot = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    expect($mirror->current_period_starts_at?->isFuture())->toBeFalse()
        ->and($snapshot['used'])->toBe(0);

    $this->travelBack();
});

// 16c. The early renewal clamps the licence anchor to now() because it prices the
// add-seats proration. A seat released and re-activated after that must not read the
// clamped anchor as a new period, or one rotation through the console buys the school
// a fresh allowance the renewal never paid for.
it('keeps the spent quota when a seat is re-activated after an early renewal', function (): void {
    $this->travelTo(now()->startOfMinute());
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    $seats = app(SeatService::class);
    $seats->activate($member);

    $usage = app(MaterialUsageService::class);
    $usage->consume($teacher, 'crossword');
    $usage->consume($teacher, 'crossword');

    $mirrorId = (int) $member->refresh()->subscription_id;
    $anchorBefore = Subscription::query()->findOrFail($mirrorId)->current_period_starts_at?->toIso8601String();

    $this->travelTo(now()->addMonths(3));

    app(OrganizationLicenceService::class)->renew($licence->refresh(), [
        'seats' => 3,
        'unit_price_minor' => 19_900_000,
        'total_gross_minor' => 59_700_000,
    ]);

    $seats->release($member->refresh(), OrganizationMember::RELEASE_ADMIN_REMOVED);

    $this->travelTo(now()->addDays(31));

    $seats->activate($member->refresh());

    $licence->refresh();
    $mirror = Subscription::query()->findOrFail($mirrorId);
    $teacher->refresh()->unsetRelation('activeSubscription');
    $snapshot = $usage->snapshot($teacher->fresh(), 'crossword');

    expect((int) $member->refresh()->subscription_id)->toBe($mirrorId)
        // The two anchors have split: the clamped one prices proration, the usage one
        // still points at the period the teacher has been spending all along.
        ->and($licence->current_period_starts_at?->toIso8601String())->not->toBe($anchorBefore)
        ->and($licence->usage_period_starts_at?->toIso8601String())->toBe($anchorBefore)
        ->and($mirror->current_period_starts_at?->toIso8601String())->toBe($anchorBefore)
        ->and($snapshot['used'])->toBe(2)
        ->and($snapshot['limit'])->toBe(40);

    $this->travelBack();
});

// 16d. The other half of 16c: a seat restored after the licence genuinely lapsed and
// was renewed must land on the new period's bucket, not keep spending last year's.
it('restores a seat onto the new bucket when the licence genuinely rolled over', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);
    app(MaterialUsageService::class)->consume($teacher, 'crossword');
    app(MaterialUsageService::class)->consume($teacher, 'crossword');

    $mirrorId = (int) $member->refresh()->subscription_id;
    $anchorBefore = Subscription::query()->findOrFail($mirrorId)->current_period_starts_at?->toIso8601String();

    $this->travelTo(now()->addYear()->addDay());

    $licences = app(OrganizationLicenceService::class);
    $licences->expire($licence->refresh());
    $licences->renew($licence->refresh(), [
        'seats' => 3,
        'unit_price_minor' => 19_900_000,
        'total_gross_minor' => 59_700_000,
    ]);

    $mirror = Subscription::query()->findOrFail($mirrorId);
    $teacher->refresh()->unsetRelation('activeSubscription');
    $snapshot = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Active)
        ->and((int) $member->subscription_id)->toBe($mirrorId)
        ->and($mirror->current_period_starts_at?->toIso8601String())->not->toBe($anchorBefore)
        ->and($snapshot['used'])->toBe(0)
        ->and($snapshot['limit'])->toBe(40);

    $this->travelBack();
});

// 17a. A renewal bought while the licence is still live can only grow the paid
// capacity: a smaller seat count is clamped, never applied, so a re-purchase cannot
// destroy seats the school already paid for.
it('clamps a renewal below the paid seats while the licence is still live', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);

    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));

    expect($licence->refresh()->seats_used)->toBe(2);

    app(OrganizationLicenceService::class)->renew($licence, ['seats' => 1]);

    // Without the clamp the renewal would have written seats_paid = 1 and destroyed
    // two paid seats mid-period; the owner seat the renewal activates fills the third.
    expect($licence->refresh()->seats_paid)->toBe(3)
        ->and($licence->seats_used)->toBe(3);
});

// 17b. Once the licence no longer grants access the clamp lifts, and a renewal below
// the seats still held is refused rather than silently truncated.
it('refuses a renewal whose seat count is below the seats in use', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);

    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));

    expect($licence->refresh()->seats_used)->toBe(2);

    // Status alone lapses here: `expire()` would release the seats first and the
    // guard would have nothing left to catch.
    $licence->forceFill(['status' => OrganizationSubscriptionStatus::Expired->value])->save();

    app(OrganizationLicenceService::class)->renew($licence->refresh(), ['seats' => 1]);
})->throws(SeatConflictException::class);

// 18. Grace restore after a lapsed licence, with the cooldown still binding elsewhere.
it('restores licence-expiry releases on renewal while an admin removal stays blocked', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);

    $restored = User::factory()->create();
    $removed = User::factory()->create();

    $seats = app(SeatService::class);
    $restoredMember = OrganizationTestSupport::member($organization, $restored);
    $removedMember = OrganizationTestSupport::member($organization, $removed);

    $seats->activate($restoredMember);
    $seats->activate($removedMember);

    $seats->release($removedMember, OrganizationMember::RELEASE_ADMIN_REMOVED);

    // The licence lapsed a week ago and the school is renewing late.
    $licence->forceFill([
        'current_period_ends_at' => now()->subDays(7),
        'ends_at' => now()->subDays(7),
    ])->save();

    app(OrganizationLicenceService::class)->expire($licence->refresh());

    expect($restoredMember->refresh()->seat_released_reason)->toBe(OrganizationMember::RELEASE_LICENCE_EXPIRED);

    app(OrganizationLicenceService::class)->renew($licence->refresh(), [
        'seats' => 3,
        'unit_price_minor' => 19_900_000,
        'total_gross_minor' => 59_700_000,
    ]);

    expect($restoredMember->refresh()->seat_status)->toBe(SeatStatus::Active)
        ->and($removedMember->refresh()->seat_status)->toBe(SeatStatus::Removed);

    expect(fn () => $seats->activate($removedMember->refresh()))
        ->toThrow(SeatConflictException::class);

});

it('releases every seat and clears the counter when the licence expires', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);
    app(OrganizationLicenceService::class)->expire($licence);

    $teacher->refresh()->unsetRelation('activeSubscription');
    $snapshot = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    expect($licence->refresh()->status->value)->toBe('expired')
        ->and($licence->active_organization_id)->toBeNull()
        ->and($licence->seats_used)->toBe(0)
        ->and($member->refresh()->seat_released_reason)->toBe(OrganizationMember::RELEASE_LICENCE_EXPIRED)
        // Losing the seat to an expired licence returns the teacher to the free
        // grant they had not spent, not to a locked-out account.
        ->and($snapshot['limit'])->toBe(3);
});

// Regression: a paid plan bought between the sweep's unlocked pre-check and the
// locked activation must be reserved behind, never forfeited — the forfeit path
// is only for the teacher's own explicit action.
it('reserves instead of forfeiting a paid plan bought while the promote sweep runs', function (): void {
    $teacher = User::factory()->create();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $teacher->getKey(),
        'plan_id' => $vip->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addDays(5),
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addDays(5),
    ]);

    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);

    expect($member->refresh()->seat_status)->toBe(SeatStatus::PendingPersonalExpiry);

    Subscription::query()->where('user_id', $teacher->getKey())->update([
        'status' => SubscriptionStatus::Expired->value,
        'current_period_ends_at' => now()->subMinute(),
        'ends_at' => now()->subMinute(),
    ]);

    // The sweep's pre-check sees no paid plan; the purchase lands only once the
    // locked activation re-reads the user — the exact production interleave.
    $armed = true;
    $racePurchase = null;
    User::retrieved(function (User $model) use ($teacher, $premium, &$armed, &$racePurchase): void {
        if (! $armed
            || (int) $model->getKey() !== (int) $teacher->getKey()
            || \Illuminate\Support\Facades\DB::transactionLevel() < 2) {
            return;
        }

        $armed = false;
        $racePurchase = Subscription::query()->create([
            'user_id' => $teacher->getKey(),
            'plan_id' => $premium->getKey(),
            'status' => SubscriptionStatus::Active->value,
            'source' => 'payment',
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addDays(30),
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
        ]);
    });

    app(SeatService::class)->promoteExpiredReservations();

    expect($member->refresh()->seat_status)->toBe(SeatStatus::PendingPersonalExpiry)
        ->and($member->subscription_id)->toBeNull()
        ->and($racePurchase?->refresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($racePurchase?->current_period_ends_at?->isFuture())->toBeTrue()
        ->and($licence->refresh()->seats_used)->toBe(1);
});

/**
 * SEC-05: an admin removal and an invite redemption touch the same invite and member rows.
 * The observable half of the fix is that the removal still revokes the pending admin invite
 * that would otherwise re-promote the member on accept.
 */
it('revokes the pending admin invite of the member whose seat it releases', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 3);

    $manager = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $manager);
    app(SeatService::class)->activate($member);
    $member->forceFill(['role' => OrganizationRole::Admin->value])->save();

    app(InviteService::class)->issue($organization, [$manager->email], OrganizationRole::Admin, $owner);

    $invite = OrganizationInvite::query()
        ->where('organization_id', $organization->getKey())
        ->where('email', strtolower($manager->email))
        ->firstOrFail();

    expect($invite->status)->toBe(OrganizationInvite::STATUS_PENDING);

    app(SeatService::class)->release($member->refresh(), OrganizationMember::RELEASE_ADMIN_REMOVED);

    expect($member->refresh()->role)->toBe(OrganizationRole::Teacher)
        ->and($member->refresh()->seat_status)->toBe(SeatStatus::Removed)
        ->and($invite->refresh()->status)->toBe(OrganizationInvite::STATUS_REVOKED);
});

/**
 * SEC-05's ordering half. `InviteService::accept()` locks the invite before the member row,
 * so `release()` must acquire them in the same order or the two paths deadlock. The
 * deadlock itself cannot be reproduced on SQLite, so the assertion is the acquisition
 * order: the invite lock is taken before the member row is read.
 */
it('takes the pending-invite lock before it locks the member row it releases', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 3);

    $manager = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $manager);
    app(SeatService::class)->activate($member);
    $member->forceFill(['role' => OrganizationRole::Admin->value])->save();

    app(InviteService::class)->issue($organization, [$manager->email], OrganizationRole::Admin, $owner);

    $member = $member->refresh();
    $order = [];
    $invites = app(InviteService::class);

    $recorder = Mockery::mock(InviteService::class);
    $recorder->shouldReceive('lockPendingManagementInvites')
        ->andReturnUsing(function (OrganizationMember $locked) use ($invites, &$order): void {
            $order[] = 'invite_lock';
            $invites->lockPendingManagementInvites($locked);
        });
    $recorder->shouldReceive('revokeOutrankedBy')
        ->andReturnUsing(function (OrganizationMember $demoted, ?User $actor) use ($invites): void {
            $invites->revokeOutrankedBy($demoted, $actor);
        });

    app()->instance(InviteService::class, $recorder);

    DB::listen(function ($query) use (&$order): void {
        if (str_contains($query->sql, 'from "organization_members" where "organization_members"."id" = ?')) {
            $order[] = 'member_lock';
        }
    });

    app(SeatService::class)->release($member, OrganizationMember::RELEASE_ADMIN_REMOVED);

    expect($order)->toContain('invite_lock')
        ->and($order)->toContain('member_lock')
        ->and(array_search('invite_lock', $order, true))
        ->toBeLessThan(array_search('member_lock', $order, true));
});

/**
 * Records every statement the connection compiles while a lock-ordering case runs.
 * SQLite compiles a row lock to the empty string, so each select is recompiled with the
 * MySQL grammar and matched against both clauses `lockForUpdate()` and `sharedLock()`
 * emit; either one is an InnoDB row lock and either one recreates the SEC-05 cycle. A
 * write statement takes the same exclusive lock without a select, so it is recorded too.
 */
final class SeatLockStatementRecorder extends SQLiteGrammar
{
    public const LOCK_PATTERN = '/\b(?:for update|lock in share mode)\b/i';

    /** @var array<int, array{type: string, table: string, sqlite: string, mysql: string, bindings: array<int, mixed>, locking: bool}> */
    public array $statements = [];

    public function compileSelect(QueryBuilder $query): string
    {
        $sqlite = parent::compileSelect($query);
        $mysql = (new MySqlGrammar($this->connection))->compileSelect($query);

        $this->record('select', $query, $sqlite, $mysql, preg_match(self::LOCK_PATTERN, $mysql) === 1);

        return $sqlite;
    }

    public function compileUpdate(QueryBuilder $query, array $values): string
    {
        $sql = parent::compileUpdate($query, $values);

        $this->record('update', $query, $sql, $sql, true);

        return $sql;
    }

    public function compileDelete(QueryBuilder $query): string
    {
        $sql = parent::compileDelete($query);

        $this->record('delete', $query, $sql, $sql, true);

        return $sql;
    }

    public function compileInsert(QueryBuilder $query, array $values): string
    {
        $sql = parent::compileInsert($query, $values);

        $this->record('insert', $query, $sql, $sql, true);

        return $sql;
    }

    private function record(string $type, QueryBuilder $query, string $sqlite, string $mysql, bool $locking): void
    {
        $this->statements[] = [
            'type' => $type,
            'table' => is_string($query->from) ? $query->from : '',
            'sqlite' => $sqlite,
            'mysql' => $mysql,
            'bindings' => $query->getBindings(),
            'locking' => $locking,
        ];
    }
}

/**
 * QA-01: the order case above stays green when `lockForUpdate()` is stripped, because
 * SQLite compiles a row lock to the empty string. The lock survives on the builder the
 * service really issued, so every builder is recompiled with the MySQL grammar and the
 * emitted clause is asserted on all three. The three rows the redemption path takes in
 * the order invite -> licence -> member are asserted in that same order here, so moving
 * the invite lock back behind the licence read fails rather than deadlocks in InnoDB.
 * QA-02 of qa-06: relative order alone left a lock taken on an unrelated row ahead of
 * the invite invisible, so this side now asserts the accept side's property as well —
 * no locking statement of any kind precedes the invite lock. QA-03: the invite lock's
 * bindings are asserted, because a predicate narrowed to match no row compiles to the
 * same text.
 */
it('compiles all three reads it takes as for-update row locks in invite, licence, member order', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($organization, 3);

    $manager = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $manager);
    app(SeatService::class)->activate($member);
    $member->forceFill(['role' => OrganizationRole::Admin->value])->save();

    app(InviteService::class)->issue($organization, [$manager->email], OrganizationRole::Admin, $owner);

    $member = $member->refresh();
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();

    $recorder = new SeatLockStatementRecorder($connection);

    $connection->setQueryGrammar($recorder);

    try {
        app(SeatService::class)->release($member, OrganizationMember::RELEASE_ADMIN_REMOVED);
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    $inviteRead = null;
    $licenceRead = null;
    $memberLock = null;
    $locksBeforeInvite = [];

    foreach ($recorder->statements as $index => $statement) {
        if ($statement['type'] === 'select' && $statement['table'] === 'organization_invites') {
            $inviteRead ??= $index;
        }

        if ($inviteRead === null && $statement['locking']) {
            $locksBeforeInvite[] = $statement['table'];
        }

        if ($licenceRead === null && $statement['type'] === 'select' && $statement['table'] === 'organization_subscriptions') {
            $licenceRead = $index;
        }

        if ($memberLock === null && $statement['type'] === 'select' && str_contains($statement['sqlite'], 'from "organization_members" where "organization_members"."id" = ?')) {
            $memberLock = $index;
        }
    }

    expect($inviteRead)->not->toBeNull()
        ->and($licenceRead)->not->toBeNull()
        ->and($memberLock)->not->toBeNull()
        ->and($inviteRead)->toBeLessThan($licenceRead)
        ->and($licenceRead)->toBeLessThan($memberLock)
        ->and($recorder->statements[$inviteRead]['mysql'])->toMatch(SeatLockStatementRecorder::LOCK_PATTERN)
        ->and($recorder->statements[$licenceRead]['mysql'])->toMatch(SeatLockStatementRecorder::LOCK_PATTERN)
        ->and($recorder->statements[$memberLock]['mysql'])->toMatch(SeatLockStatementRecorder::LOCK_PATTERN)
        ->and($locksBeforeInvite)->toBe([])
        ->and($recorder->statements[$inviteRead]['bindings'])->toContain(strtolower($manager->email))
        ->and($recorder->statements[$inviteRead]['bindings'])->toContain(OrganizationInvite::STATUS_PENDING);
});

/**
 * QA-01 of qa-05: SEC-05 is a two-sided ordering contract and the case above pins only
 * `release()`. The opposing path is `InviteService::accept()`, whose invite-first order
 * `release()` was rewritten to match; a locking read of the member row taken ahead of the
 * invite lock restores the exact cycle. Same recorder, because SQLite compiles a row lock
 * to the empty string and the SQL text is the only observable evidence here. QA-01 of
 * qa-06: a shared lock and a bare `update()` take the same InnoDB lock on that row, so
 * both count as a lock taken before the invite.
 */
it('takes the invite lock first and holds no other row lock before it when an invite is accepted', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $owner = $organization->owner;

    $teacher = User::factory()->create();
    OrganizationTestSupport::member($organization, $teacher);

    $invite = app(InviteService::class)
        ->issue($organization, [$teacher->email], OrganizationRole::Admin, $owner)[0]['invite'];

    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();

    $recorder = new SeatLockStatementRecorder($connection);

    $connection->setQueryGrammar($recorder);

    try {
        app(InviteService::class)->accept($invite, $teacher);
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    $inviteLock = null;
    $locksBeforeInvite = [];

    foreach ($recorder->statements as $index => $statement) {
        if ($statement['type'] === 'select' && $statement['table'] === 'organization_invites') {
            $inviteLock ??= $index;
        }

        if ($inviteLock === null && $statement['locking']) {
            $locksBeforeInvite[] = $statement['table'];
        }
    }

    expect($inviteLock)->not->toBeNull()
        ->and($recorder->statements[$inviteLock]['mysql'])->toMatch(SeatLockStatementRecorder::LOCK_PATTERN)
        ->and($locksBeforeInvite)->toBe([]);
});

/**
 * ARCH-11 (`2026-09-25-qa.md` QA-04): forfeiting a plan the provider still renews ended it only
 * here while the provider kept charging. The forfeit is refused with its own reason until the
 * teacher cancels at the provider; the plan and the reservation stay exactly as they were.
 */
it('refuses to forfeit a personal plan the provider still renews', function (): void {
    $teacher = User::factory()->create();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();

    $personal = Subscription::query()->create([
        'user_id' => $teacher->getKey(),
        'plan_id' => $vip->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'current_period_starts_at' => now()->subDays(10),
        'current_period_ends_at' => now()->addDays(20),
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->addDays(20),
    ]);
    $personal->forceFill(['provider_subscription_id' => 'ls-sub-seat-1', 'auto_renew' => true])->save();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);
    expect($member->refresh()->seat_status)->toBe(SeatStatus::PendingPersonalExpiry);

    expect(fn () => app(SeatService::class)->activate($member->refresh(), forfeitPersonal: true, ignoreCooldown: true))
        ->toThrow(SeatConflictException::class);

    expect($personal->refresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($personal->provider_subscription_id)->toBe('ls-sub-seat-1')
        ->and($member->refresh()->seat_status)->toBe(SeatStatus::PendingPersonalExpiry);

    try {
        app(SeatService::class)->activate($member->refresh(), forfeitPersonal: true, ignoreCooldown: true);
    } catch (SeatConflictException $exception) {
        expect($exception->reason)->toBe(SeatConflictException::PROVIDER_RENEWING);
    }

    // Cancelled at the provider (`cancel_at_period_end`), the same forfeit goes through.
    $personal->forceFill(['cancel_at_period_end' => true, 'auto_renew' => false])->save();
    app(SeatService::class)->activate($member->refresh(), forfeitPersonal: true, ignoreCooldown: true);

    expect($member->refresh()->seat_status)->toBe(SeatStatus::Active);
});
