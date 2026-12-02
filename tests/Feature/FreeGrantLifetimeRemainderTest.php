<?php

use App\Enums\SubscriptionStatus;
use App\Models\FeatureUsage;
use App\Models\OrganizationMember;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\RefundRules;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Services\Materials\MaterialUsageService;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders(['paynet']);
});

/**
 * The grant is aged before anything is spent on it, so a resume that re-anchored the
 * row would show up in the anchor *and* in every bucket keyed on it. A fixture built
 * seconds before the assertion reproduces the same strings either way (retro-12).
 */
function agedFreeGrant(User $user): Subscription
{
    app(FreeSubscriptionService::class)->ensure($user);

    $grant = Subscription::query()
        ->where('user_id', $user->getKey())
        ->where('source', FreeSubscriptionService::SOURCE)
        ->sole();

    $anchorAt = now()->subMonths(2);

    $grant->forceFill([
        'starts_at' => $anchorAt,
        'current_period_starts_at' => $anchorAt,
    ])->save();

    $user->unsetRelation('activeSubscription');

    return $grant->refresh();
}

/**
 * Two of the three free crosswords (a `period = subscription` bucket keyed on
 * `current_period_starts_at`) and the one free tug-of-war set (the only limit-bearing
 * `lifetime` bucket in the matrix). Both must read as spent on the far side of every
 * transition below.
 */
function spendPartOfTheGrant(User $user): void
{
    app(MaterialUsageService::class)->consume($user, 'crossword');
    $user->unsetRelation('activeSubscription');
    app(MaterialUsageService::class)->consume($user, 'crossword');
    $user->unsetRelation('activeSubscription');
    app(GameSetQuota::class)->consume($user, GameContentService::GAME_TUG_OF_WAR);
    $user->unsetRelation('activeSubscription');
}

function fullyDiscountedPromo(string $code = 'FULLOFF'): PromoCode
{
    $promo = PromoCode::query()->where('code', $code)->first();

    if ($promo instanceof PromoCode) {
        return $promo;
    }

    $promo = PromoCode::query()->create([
        'code' => $code,
        'type' => 'percent',
        'value_minor' => 10000,
        'currency' => 'UZS',
        'max_uses' => 20,
        'per_user_limit' => 5,
        'is_active' => true,
    ]);

    $promo->plans()->attach(Plan::query()->where('code', 'premium')->firstOrFail());

    return $promo;
}

/** A real paid activation through the checkout, with no provider secrets. */
function buyPremiumWithFullDiscount(User $user): void
{
    fullyDiscountedPromo();

    test()->actingAs($user)
        ->post('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'paynet',
            'promo_code' => 'FULLOFF',
        ])
        ->assertRedirect('/uz/payments');

    $user->unsetRelation('activeSubscription');
}

/**
 * The enumerated ways an account leaves its free grant and comes back to it. A fix to
 * one branch of an enumerated seam closes only with a case iterating the enumeration
 * (retro-13), so every path lives here and every path takes the same assertions.
 */
function applyGrantTransition(string $transition, User $user): void
{
    match ($transition) {
        'lapse' => elapseTheAccessGrantingPeriod($user),
        'buy_then_lapse' => (function (User $user): void {
            buyPremiumWithFullDiscount($user);
            elapseTheAccessGrantingPeriod($user);
        })($user),
        'refund_then_buy_then_lapse' => (function (User $user): void {
            buyPremiumWithFullDiscount($user);

            $paid = $user->fresh()->activeSubscription()->first();
            RefundRules::returnSubscriptionToFree($paid, RefundRules::freePlan(), 'refund');
            $user->unsetRelation('activeSubscription');

            buyPremiumWithFullDiscount($user);
            elapseTheAccessGrantingPeriod($user);
        })($user),
        'seat_release' => (function (User $user): void {
            $organization = OrganizationTestSupport::organization();
            OrganizationTestSupport::licence($organization, 3);
            $member = OrganizationTestSupport::member($organization, $user);

            app(SeatService::class)->activate($member);
            app(SeatService::class)->release($member->refresh(), OrganizationMember::RELEASE_ADMIN_REMOVED);

            $user->unsetRelation('activeSubscription');
        })($user),
    };
}

/** Run whatever currently grants access out of its window. */
function elapseTheAccessGrantingPeriod(User $user): void
{
    $active = $user->fresh()?->activeSubscription()->first();

    $active?->forceFill([
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
    ])->save();

    $user->unsetRelation('activeSubscription');
}

/**
 * O-77, SEC-01 and CR-01. The free tier is granted once in an account's life, and an
 * account that comes back to it gets the **remainder** of that one allowance, never a
 * fresh one. Four different transitions end on the same state, so they are iterated in
 * one case rather than proved on the single path a brief named (retro-13): the grant's
 * own window lapsing, a paid period lapsing, a refunded purchase followed by a second
 * one, and an organization seat being released.
 *
 * Each row fails on `used` if the grant is re-granted, if the paid activation deletes
 * the buckets it does not own, or if the materials anchor moves.
 */
it('returns the account to the unused remainder of its one free grant', function (string $transition): void {
    $user = User::factory()->create();
    $grant = agedFreeGrant($user);
    $anchor = $grant->current_period_starts_at?->toIso8601String();

    spendPartOfTheGrant($user);

    applyGrantTransition($transition, $user);

    $user = $user->fresh();
    app(FreeSubscriptionService::class)->ensure($user);
    $user->unsetRelation('activeSubscription');

    $crossword = app(MaterialUsageService::class)->snapshot($user, 'crossword');
    $user->unsetRelation('activeSubscription');
    $spentSurface = app(GameSetQuota::class)->snapshot($user, GameContentService::GAME_TUG_OF_WAR);
    $user->unsetRelation('activeSubscription');
    $untouchedSurface = app(GameSetQuota::class)->snapshot($user, GameContentService::GAME_BARABAN);

    $resumed = $grant->refresh();

    expect($user->fresh()->activeSubscription()->with('plan')->first()?->plan?->code)->toBe('free')
        // One grant row, for the life of the account.
        ->and(Subscription::query()
            ->where('user_id', $user->getKey())
            ->whereNull('organization_subscription_id')
            ->where('source', FreeSubscriptionService::SOURCE)
            ->count())->toBe(1)
        ->and($resumed->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($resumed->cancellation_reason)->toBeNull()
        // The anchor the four `period = subscription` material buckets are keyed on.
        ->and($resumed->current_period_starts_at?->toIso8601String())->toBe($anchor)
        ->and($resumed->starts_at?->toIso8601String())->toBe($anchor)
        ->and($crossword['limit'])->toBe(3)
        ->and($crossword['used'])->toBe(2)
        ->and($crossword['remaining'])->toBe(1)
        // The lifetime bucket: spent on the surface it was spent on, and nowhere else.
        ->and($spentSurface['used'])->toBe(1)
        ->and($spentSurface['remaining'])->toBe(0)
        ->and($untouchedSurface['used'])->toBe(0)
        ->and($untouchedSurface['remaining'])->toBe(1);
})->with([
    'the grant window lapses' => ['lapse'],
    'a paid period is bought and lapses' => ['buy_then_lapse'],
    'a purchase is refunded, a second one is made and lapses' => ['refund_then_buy_then_lapse'],
    'an organization seat is taken and released' => ['seat_release'],
]);

/**
 * The resolver half of phase 2 on its own, with no checkout in the picture: the grant is
 * stood aside, a paid row runs beside it, the activation sweep deletes the buckets that
 * belong to the row it activated, and the account still comes back to its remainder.
 */
it('keeps the remainder when a paid row runs beside the stood-down grant', function (): void {
    $user = User::factory()->create();
    $grant = agedFreeGrant($user);
    $anchor = $grant->current_period_starts_at?->toIso8601String();

    spendPartOfTheGrant($user);

    app(FreeSubscriptionService::class)->standDownGrant($user);

    $paid = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now(),
        'ends_at' => now()->addMonths(3),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonths(3),
    ]);

    // What the paid activation does to the row it activated.
    FeatureUsage::query()->where('subscription_id', $paid->getKey())->delete();

    $user->unsetRelation('activeSubscription');
    elapseTheAccessGrantingPeriod($user);

    $user = $user->fresh();
    app(FreeSubscriptionService::class)->ensure($user);
    $user->unsetRelation('activeSubscription');

    $crossword = app(MaterialUsageService::class)->snapshot($user, 'crossword');
    $user->unsetRelation('activeSubscription');
    $spentSurface = app(GameSetQuota::class)->snapshot($user, GameContentService::GAME_TUG_OF_WAR);

    expect($grant->refresh()->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($grant->current_period_starts_at?->toIso8601String())->toBe($anchor)
        ->and($crossword['used'])->toBe(2)
        ->and($crossword['remaining'])->toBe(1)
        ->and($spentSurface['used'])->toBe(1)
        ->and($spentSurface['remaining'])->toBe(0);
});

/**
 * A stand-down is not a consumption: it writes the status and nothing else, because the
 * plan, both anchors and `starts_at` are what every bucket is keyed on.
 */
it('moves nothing but the status when the grant is stood down for a purchase', function (): void {
    $user = User::factory()->create();
    $grant = agedFreeGrant($user);

    $pinned = fn (Subscription $row): array => [
        'plan_id' => (int) $row->plan_id,
        'starts_at' => $row->starts_at?->format('Y-m-d H:i:s'),
        'current_period_starts_at' => $row->current_period_starts_at?->format('Y-m-d H:i:s'),
        'current_period_ends_at' => $row->current_period_ends_at?->format('Y-m-d H:i:s'),
        'ends_at' => $row->ends_at?->format('Y-m-d H:i:s'),
    ];

    $before = $pinned($grant);

    app(FreeSubscriptionService::class)->standDownGrant($user);

    $stoodDown = $grant->refresh();

    expect($stoodDown->statusValue())->toBe(SubscriptionStatus::Cancelled->value)
        ->and($stoodDown->cancellation_reason)->toBe(FreeSubscriptionService::PURCHASE_PAUSED_REASON)
        ->and($pinned($stoodDown))->toBe($before)
        ->and($user->fresh()->activeSubscription()->exists())->toBeFalse();
});

/**
 * SEC-01's exploit path, reproduced on the state an activation written before this
 * change leaves behind: the grant row re-planned in place, its buckets swept. The row is
 * found again by `subscriptions.source`, which no activation rewrites, and resumed on
 * the free plan — not left on the plan the account stopped paying for, and not joined by
 * a second lifetime grant on a fresh anchor.
 */
it('resumes a grant an older activation re-planned instead of minting a second one', function (): void {
    $user = User::factory()->create();
    $grant = agedFreeGrant($user);
    $anchor = $grant->current_period_starts_at?->toIso8601String();

    spendPartOfTheGrant($user);

    $grant->forceFill([
        'plan_id' => Plan::query()->where('code', 'premium')->firstOrFail()->getKey(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonths(3),
        'ends_at' => now()->addMonths(3),
    ])->save();
    FeatureUsage::query()->where('subscription_id', $grant->getKey())->delete();

    $user->unsetRelation('activeSubscription');
    elapseTheAccessGrantingPeriod($user);

    $user = $user->fresh();
    $resumed = app(FreeSubscriptionService::class)->ensure($user);

    expect($resumed?->getKey())->toBe($grant->getKey())
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and($resumed->source)->toBe(FreeSubscriptionService::SOURCE)
        ->and((int) $resumed->plan_id)->toBe((int) Plan::query()->where('code', 'free')->value('id'))
        // The anchor is pulled back onto the grant date the older activation moved it off.
        ->and($resumed->current_period_starts_at?->toIso8601String())->toBe($anchor)
        ->and($resumed->starts_at?->toIso8601String())->toBe($anchor);
});

/**
 * The other half of SEC-01: a purchase must not reopen an account a refund closed. The
 * refunded grant row is refused by both paths — it is not resumable, and its presence is
 * what makes a second grant ineligible.
 */
it('never reopens a grant a refund ended, however many purchases follow', function (): void {
    $user = User::factory()->create();
    $grant = agedFreeGrant($user);

    $grant->forceFill([
        'plan_id' => Plan::query()->where('code', 'premium')->firstOrFail()->getKey(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonths(3),
        'ends_at' => now()->addMonths(3),
    ])->save();

    RefundRules::returnSubscriptionToFree($grant->refresh(), RefundRules::freePlan(), 'refund');
    $user->unsetRelation('activeSubscription');

    $user = $user->fresh();
    app(FreeSubscriptionService::class)->ensure($user);
    app(FreeSubscriptionService::class)->ensure($user->fresh());

    expect(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and($grant->refresh()->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and($user->fresh()->activeSubscription()->exists())->toBeFalse();
});
