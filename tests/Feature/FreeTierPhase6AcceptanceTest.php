<?php

/**
 * Free-tier phase 6 (`tasks.md` / open-work-closure Wave 1) — acceptance map.
 * Deeper surface coverage also lives in SubscriptionQueueTest,
 * ProviderEndedGrantResumeTest, FreeGameSetRowRemovedFreezeTest,
 * GameSetFreezeTest and OrganizationSeatLifecycleTest; each case below is the
 * Phase 6 boundary named in the closure plan, mutation-sensitive on its own.
 */

use App\Enums\SubscriptionStatus;
use App\Models\ContentSet;
use App\Models\OrganizationMember;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('plans.game_set_enforced', true);
});

function phase6ContentSet(User $owner, string $title, int $daysOld, string $visibility = 'private'): ContentSet
{
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $set->forceFill(['created_at' => now()->subDays($daysOld)])->save();

    return $set->fresh();
}

it('phase 6: after a paid period lapses, ensure() resumes the stood-down lifetime free grant', function (): void {
    $user = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($user);
    expect($free)->not->toBeNull();

    $paidPlan = Plan::query()->where('code', 'plus')->firstOrFail();
    $periodEnd = now()->addDays(7);

    $paid = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $paidPlan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => $periodEnd,
        'starts_at' => now()->subMonth(),
        'ends_at' => $periodEnd,
        'auto_renew' => false,
    ]);

    app(FreeSubscriptionService::class)->standDownGrant($user->fresh());

    expect($free->fresh()->cancellation_reason)->toBe(FreeSubscriptionService::PURCHASE_PAUSED_REASON)
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($paid->getKey());

    $paid->forceFill([
        'status' => SubscriptionStatus::Expired->value,
        'current_period_ends_at' => now()->subSecond(),
        'ends_at' => now()->subSecond(),
    ])->save();

    $user->unsetRelation('activeSubscription');
    $resumed = app(FreeSubscriptionService::class)->ensure($user->fresh());

    expect($resumed?->getKey())->toBe($free->getKey())
        ->and($resumed->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($resumed->plan?->code)->toBe(FreeSubscriptionService::PLAN_CODE)
        ->and($resumed->cancellation_reason)->toBeNull()
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($free->getKey());
});

it('phase 6: free over-allowance freezes edit while a paid plan keeps every set editable', function (): void {
    $freeOwner = User::factory()->create();
    $newest = phase6ContentSet($freeOwner, 'Free newest', 0);
    $oldest = phase6ContentSet($freeOwner, 'Free oldest', 30);

    $this->actingAs($freeOwner)->get('/uz/games/'.$newest->uuid.'/edit')->assertOk();
    $this->actingAs($freeOwner)->get('/uz/games/'.$oldest->uuid.'/edit')->assertForbidden();

    $paidOwner = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $limit = (int) PlanFeature::query()
        ->where('plan_id', $plus->getKey())
        ->where('feature_key', GameSetQuota::FEATURE)
        ->value('limit_value');

    Subscription::query()->create([
        'user_id' => $paidOwner->getKey(),
        'plan_id' => $plus->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->addDays(20),
        'current_period_starts_at' => now()->subDays(10),
        'current_period_ends_at' => now()->addDays(20),
    ]);

    $paidOldest = phase6ContentSet($paidOwner, 'Paid oldest', 400);
    foreach (range(1, max(1, $limit)) as $index) {
        phase6ContentSet($paidOwner, 'Paid set '.$index, $limit - $index);
    }

    $this->actingAs($paidOwner)->get('/uz/games/'.$paidOldest->uuid.'/edit')->assertOk();
});

it('phase 6: a frozen set stays playable and publicly listed while edit stays refused', function (): void {
    $owner = User::factory()->create();
    $newest = phase6ContentSet($owner, 'Phase6 newest', 0);
    $frozen = phase6ContentSet($owner, 'Phase6 frozen public', 30, 'public');

    $this->actingAs($owner)->get('/uz/games/'.$newest->uuid.'/edit')->assertOk();
    $this->actingAs($owner)->get('/uz/games/'.$frozen->uuid.'/edit')->assertForbidden();

    $this->actingAs($owner)->get('/uz/games/'.$frozen->uuid)->assertOk()->assertSee('Phase6 frozen public');

    $hub = $this->actingAs($owner)->get('/uz/games/tug-of-war')->assertOk()->getContent();
    $publicPanel = Str::before(Str::after($hub, 'id="hub-panel-public"'), 'id="hub-panel-me"');

    expect($publicPanel)->toContain('Phase6 frozen public');
});

it('phase 6: releasing an organization seat restores the same personal free grant', function (): void {
    $teacher = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($teacher);
    $freeId = $free->getKey();
    $freeEndsAt = $free->current_period_ends_at?->toIso8601String();

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);

    expect($free->fresh()->cancellation_reason)->toBe(SeatService::PERSONAL_PAUSED_REASON);

    app(SeatService::class)->release($member->refresh(), OrganizationMember::RELEASE_ADMIN_REMOVED);

    $teacher->unsetRelation('activeSubscription');
    $restored = $teacher->fresh()->activeSubscription;

    expect($restored?->getKey())->toBe($freeId)
        ->and($restored->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($restored->cancellation_reason)->toBeNull()
        ->and($restored->current_period_ends_at?->toIso8601String())->toBe($freeEndsAt)
        ->and($restored->plan?->code)->toBe(FreeSubscriptionService::PLAN_CODE);
});
