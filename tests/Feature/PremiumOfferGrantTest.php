<?php

use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\PremiumOfferSuppression;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\PremiumOfferService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    Plan::query()->where('code', 'vip')->update(['price_minor' => 19_900_000]);

    $this->plan = Plan::query()->where('code', 'vip')->firstOrFail();
    $this->campaign = PremiumOfferCampaign::query()->create([
        'key' => 'ladder-2026-12',
        'plan_id' => $this->plan->getKey(),
        'is_active' => true,
        'rollout_percentage' => 100,
        'granted_cap' => 1000,
        'offer_lifetime_hours' => 72,
        'stage_gap_days' => 7,
        'cooldown_days' => 30,
        'min_charge_minor' => 1_000_000,
    ]);
});

function offers(): PremiumOfferService
{
    return app(PremiumOfferService::class);
}

/**
 * An eligible buyer under the owner's 2026-12-04 rule: someone who used the product and came
 * back inside the window, never an account that just registered.
 */
function offerBuyer(array $overrides = []): User
{
    $user = User::factory()->create(array_merge(['last_login_at' => now()], $overrides));

    Illuminate\Support\Facades\DB::table('daily_user_activity_stats')->insert([
        'stat_date' => now()->subDays(2)->toDateString(),
        'actor_key' => 'u:'.$user->getKey(),
        'user_id' => $user->getKey(),
        'event_key' => App\Services\Analytics\DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
        'context_key' => '',
        'total_count' => 3,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user;
}

it('grants the first stage to an eligible buyer', function (): void {
    $offer = offers()->offerFor(offerBuyer());

    expect($offer)->toBeInstanceOf(PremiumOffer::class)
        ->and($offer->stage)->toBe(1)
        ->and($offer->attempt)->toBe(1)
        ->and($offer->discount_bps)->toBe(3000)
        ->and($offer->status)->toBe(PremiumOffer::STATUS_GRANTED);
});

it('never puts the generated code on the offer row itself', function (): void {
    $offer = offers()->offerFor(offerBuyer());

    expect($offer->promo_code_id)->toBeGreaterThan(0)
        ->and($offer->getAttributes())->not->toHaveKey('code')
        ->and($offer->promoCode->code)->toHaveLength(24)
        ->and($offer->promoCode->code)->toBe(strtoupper($offer->promoCode->code))
        ->and($offer->promoCode->max_uses)->toBeNull()
        ->and($offer->promoCode->per_user_limit)->toBe(1)
        ->and($offer->promoCode->plans->pluck('code')->all())->toBe(['vip']);
});

it('refuses a buyer holding a paid subscription', function (): void {
    $user = offerBuyer();
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $this->plan->getKey(),
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonths(6),
    ]);

    expect(offers()->offerFor($user))->toBeNull();
});

it('refuses a buyer holding a gift subscription, which is also priced at zero', function (): void {
    $user = offerBuyer();
    $gift = Plan::query()->where('code', 'gift')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $gift->getKey(),
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonths(6),
    ]);

    expect(offers()->offerFor($user))->toBeNull();
});

it('refuses a buyer who has already paid once', function (): void {
    $user = offerBuyer();
    DB::table('payment_intents')->insert([
        'public_id' => 'intent-paid-1',
        'user_id' => $user->getKey(),
        'plan_id' => $this->plan->getKey(),
        'status' => 'paid',
        'amount_minor' => 19_900_000,
        'currency' => 'UZS',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(offers()->offerFor($user))->toBeNull();
});

it('refuses a buyer with a live pending intent', function (): void {
    $user = offerBuyer();
    DB::table('payment_intents')->insert([
        'public_id' => 'intent-pending-1',
        'user_id' => $user->getKey(),
        'plan_id' => $this->plan->getKey(),
        'status' => 'pending',
        'amount_minor' => 19_900_000,
        'currency' => 'UZS',
        'expires_at' => now()->addHour(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(offers()->offerFor($user))->toBeNull();
});

it('refuses a silenced buyer until the cooldown ends', function (): void {
    $user = offerBuyer();
    PremiumOfferSuppression::query()->create([
        'user_id' => $user->getKey(),
        'reason' => PremiumOfferSuppression::REASON_LADDER_REFUSED,
        'silenced_until' => now()->addDays(30),
    ]);

    expect(offers()->offerFor($user))->toBeNull();

    $this->travel(31)->days();
    // The buyer came back; without that they are outside the activity window by the time the
    // cooldown ends, and this case would pass for the wrong reason.
    $user->forceFill(['last_login_at' => now()])->save();

    expect(app(PremiumOfferService::class)->offerFor($user->fresh()))->toBeInstanceOf(PremiumOffer::class);
});

it('refuses everyone while the kill switch is off', function (): void {
    $this->campaign->forceFill(['is_active' => false])->save();

    expect(offers()->offerFor(offerBuyer()))->toBeNull();
});

it('refuses everyone while the rollout is zero', function (): void {
    $this->campaign->forceFill(['rollout_percentage' => 0])->save();

    expect(offers()->offerFor(offerBuyer()))->toBeNull();
});

it('refuses to grant while a plan price campaign is live on the same plan', function (): void {
    PlanPriceCampaign::query()->create([
        'plan_id' => $this->plan->getKey(),
        'name' => 'launch',
        'amount_minor' => 6_000_000,
        'is_active' => true,
        'hold_minutes' => 10,
    ]);

    expect(offers()->offerFor(offerBuyer()))->toBeNull();
});

it('refuses a stage that would price the order under the floor', function (): void {
    $this->campaign->forceFill(['min_charge_minor' => 19_000_000])->save();

    expect(offers()->offerFor(offerBuyer()))->toBeNull();
});

it('never grants past the cap', function (): void {
    $this->campaign->forceFill(['granted_cap' => 2])->save();

    $granted = collect(range(1, 4))
        ->map(fn (): ?PremiumOffer => app(PremiumOfferService::class)->offerFor(offerBuyer()))
        ->filter()
        ->count();

    expect($granted)->toBe(2)
        ->and($this->campaign->fresh()->granted_count)->toBe(2);
});

it('re-grants the same stage as a new attempt when an offer expires unseen', function (): void {
    $user = offerBuyer();
    $first = offers()->offerFor($user);

    $this->travel(73)->hours();

    $second = app(PremiumOfferService::class)->offerFor($user);

    expect($first->fresh()->status)->toBe(PremiumOffer::STATUS_EXPIRED)
        ->and($second->stage)->toBe(1)
        ->and($second->attempt)->toBe(2)
        ->and($second->getKey())->not->toBe($first->getKey());
});

it('holds the next stage back until the gap has elapsed', function (): void {
    $user = offerBuyer();
    $service = offers();
    $service->dismiss($service->offerFor($user));

    expect(app(PremiumOfferService::class)->offerFor($user))->toBeNull();

    $this->travel(7)->days();

    $second = app(PremiumOfferService::class)->offerFor($user);

    expect($second->stage)->toBe(2)->and($second->discount_bps)->toBe(5000);
});

it('silences the buyer for the cooldown once the final stage is refused', function (): void {
    $user = offerBuyer();

    foreach ([1, 2, 3] as $stage) {
        $service = app(PremiumOfferService::class);
        $offer = $service->offerFor($user);

        expect($offer->stage)->toBe($stage);

        $service->dismiss($offer);

        // Only between stages: travelling past the final refusal would move the clock the
        // cooldown is measured against and the assertion below would pass for the wrong reason.
        if ($stage < 3) {
            $this->travel(7)->days();
        }
    }

    expect(app(PremiumOfferService::class)->offerFor($user))->toBeNull();

    $suppression = PremiumOfferSuppression::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($suppression->reason)->toBe(PremiumOfferSuppression::REASON_LADDER_REFUSED)
        ->and($suppression->silenced_until->greaterThan(now()->addDays(29)))->toBeTrue();
});

it('counts one impression per offer however often it is shown', function (): void {
    $user = offerBuyer();
    $service = offers();
    $offer = $service->offerFor($user);

    $service->markShown($offer);
    $service->markShown($offer->fresh());
    $service->markShown($offer->fresh());

    expect($offer->fresh()->events()->where('event', 'shown')->count())->toBe(1)
        ->and($offer->fresh()->status)->toBe(PremiumOffer::STATUS_SHOWN);
});

it('revokes a live offer when a plan price campaign appears after the grant', function (): void {
    $user = offerBuyer();
    $offer = offers()->offerFor($user);

    PlanPriceCampaign::query()->create([
        'plan_id' => $this->plan->getKey(),
        'name' => 'launch',
        'amount_minor' => 6_000_000,
        'is_active' => true,
        'hold_minutes' => 10,
    ]);

    expect(app(PremiumOfferService::class)->click($offer))->toBeFalse()
        ->and($offer->fresh()->status)->toBe(PremiumOffer::STATUS_REVOKED);
});

it('refuses an account that has not used the product, and one that has not come back', function (): void {
    $fresh = User::factory()->create(['last_login_at' => now()]);

    expect(offers()->offerFor($fresh))->toBeNull();

    $lapsed = offerBuyer(['last_login_at' => now()->subDays(45)]);

    expect(offers()->offerFor($lapsed))->toBeNull();

    $active = offerBuyer();

    expect(offers()->offerFor($active))->not->toBeNull();
});

it('keeps an outcome another request has settled since the offer was read', function (string $action, string $settled, int $stage): void {
    $user = offerBuyer();
    $offer = offers()->offerFor($user);
    $offer->forceFill(['stage' => $stage])->save();
    $read = $offer->fresh();

    PremiumOffer::query()->whereKey($offer->getKey())->update(['status' => $settled]);

    $answer = offers()->{$action}($read);

    expect($offer->fresh()->status)->toBe($settled)
        ->and($offer->fresh()->dismissed_at)->toBeNull()
        ->and($offer->fresh()->clicked_at)->toBeNull()
        ->and($offer->fresh()->first_shown_at)->toBeNull()
        ->and($offer->events()->whereIn('event', ['dismissed', 'clicked'])->count())->toBe(0)
        ->and(PremiumOfferSuppression::query()->where('user_id', $user->getKey())->exists())->toBeFalse();

    if ($action === 'click') {
        expect($answer)->toBeFalse();
    }
})->with([
    'a dismissal after a purchase' => ['dismiss', 'purchased', 1],
    'a final dismissal after a purchase' => ['dismiss', 'purchased', 3],
    'a dismissal after a revoke' => ['dismiss', 'revoked', 1],
    'an impression after a purchase' => ['markShown', 'purchased', 1],
    'an impression after a dismissal' => ['markShown', 'dismissed', 1],
    'a click after a purchase' => ['click', 'purchased', 1],
    'a click after a dismissal' => ['click', 'dismissed', 1],
]);

it('still answers a buyer whose other tab has only moved the offer between open states', function (): void {
    $user = offerBuyer();
    $offer = offers()->offerFor($user);
    $read = $offer->fresh();
    $second = $offer->fresh();

    offers()->markShown($offer);

    expect(offers()->click($read))->toBeTrue()
        ->and($offer->fresh()->status)->toBe('clicked')
        ->and($read->isDirty())->toBeFalse();

    offers()->dismiss($second);

    expect($offer->fresh()->status)->toBe('dismissed')
        ->and($offer->events()->where('event', 'dismissed')->count())->toBe(1);
});
