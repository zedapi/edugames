<?php

use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Billing\PremiumOfferCheckoutContext;
use App\Services\Billing\PremiumOfferService;
use App\Services\Games\GameSetQuota;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('plans.game_set_enforced', true);
    $this->seed(PlansSeeder::class);

    Plan::query()->where('code', 'vip')->update(['price_minor' => 19_900_000]);

    $this->plan = Plan::query()->where('code', 'vip')->firstOrFail();
    $this->campaign = PremiumOfferCampaign::query()->create([
        'key' => 'limit-surface',
        'plan_id' => $this->plan->getKey(),
        'is_active' => true,
        'rollout_percentage' => 100,
        'rollout_salt' => 'limit-surface-salt',
        'granted_cap' => 1000,
        'offer_lifetime_hours' => 72,
        'stage_gap_days' => 7,
        'cooldown_days' => 30,
        'min_charge_minor' => 1_000_000,
    ]);

    $this->recorded = [];
    $recorded = &$this->recorded;
    $this->partialMock(DailyAnalyticsService::class, function ($mock) use (&$recorded): void {
        $mock->shouldReceive('recordUserEvent')->andReturnUsing(
            function (string $event, $user = null, ?string $context = null) use (&$recorded): void {
                $recorded[] = [$event, $user?->getKey(), $context];
            },
        );
    });
});

/**
 * A free-plan buyer who has used their one scoped set on this surface, which is the refusal the
 * production campaign's 481 buyers met: `free_scoped_used` on every one of them.
 */
function limitBuyer(): User
{
    $user = User::factory()->create(['last_login_at' => now()]);

    DB::table('daily_user_activity_stats')->insert([
        'stat_date' => now()->subDays(2)->toDateString(),
        'actor_key' => 'u:'.$user->getKey(),
        'user_id' => $user->getKey(),
        'event_key' => DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
        'context_key' => '',
        'total_count' => 3,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // The quota lives in `feature_usages`, not in the set rows, so the slot is spent the way the
    // builder's own tests spend it rather than by inserting a set.
    $quota = app(GameSetQuota::class);
    $quota->enforced($user);
    $quota->snapshot($user, 'tug_of_war');

    FeatureUsage::query()
        ->where('user_id', $user->getKey())
        ->where('feature_key', GameSetQuota::FEATURE)
        ->where('scope', $quota->scoped($user) ? 'tug_of_war' : '')
        ->latest('id')
        ->firstOrFail()
        ->forceFill(['used_count' => 50])
        ->save();

    $user->unsetRelation('activeSubscription');

    return $user;
}

it('carries the offer on the creation limit screen', function (): void {
    $buyer = limitBuyer();

    $response = $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war');

    $response->assertOk();
    $response->assertSee('data-creation-limit="free_scoped_used"', false);
    $response->assertSee('data-creation-limit-offer="30"', false);

    $offer = PremiumOffer::query()->where('user_id', $buyer->getKey())->firstOrFail();
    expect($offer->status)->toBe(PremiumOffer::STATUS_SHOWN);

    $events = array_column($this->recorded, 0);
    expect($events)->toContain('offer_surface_creation_limit');
    expect($events)->toContain('offer_shown');
    expect($events)->not->toContain('offer_surface_overlay');
});

it('posts the offer from the limit screen and binds it to the session', function (): void {
    $buyer = limitBuyer();

    $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war')->assertOk();
    $offer = PremiumOffer::query()->where('user_id', $buyer->getKey())->firstOrFail();

    $response = $this->actingAs($buyer)->post('/uz/checkout/select', [
        'plan_code' => 'vip',
        'offer' => $offer->public_id,
    ]);

    $response->assertRedirect();
    expect(session(PremiumOfferCheckoutContext::SESSION_KEY))->toBe($offer->getKey());
    expect($offer->fresh()->status)->toBe(PremiumOffer::STATUS_CLICKED);
});

it('keeps the limit screen up when the programme fails', function (): void {
    $buyer = limitBuyer();

    $this->mock(PremiumOfferService::class, function ($mock): void {
        $mock->shouldReceive('offerFor')->andThrow(new RuntimeException('offer exploded'));
    });

    $response = $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war');

    $response->assertOk();
    $response->assertSee('data-creation-limit="free_scoped_used"', false);
    $response->assertDontSee('data-creation-limit-offer', false);
});

it('renders no offer for a buyer the campaign does not admit', function (): void {
    $this->campaign->forceFill(['rollout_percentage' => 0])->save();

    $buyer = limitBuyer();

    $response = $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war');

    $response->assertOk();
    $response->assertSee('data-creation-limit="free_scoped_used"', false);
    $response->assertDontSee('data-creation-limit-offer', false);
});

it('leaves the inline alert variant without a priced call to action', function (): void {
    $buyer = limitBuyer();

    $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war')->assertOk();
    $offer = PremiumOffer::query()->where('user_id', $buyer->getKey())->firstOrFail();

    $rendered = view('pages.games.partials.creation-limit-panel', [
        'variant' => 'alert',
        'creationLimit' => [
            'reason' => 'free_scoped_used',
            'title' => 'Limit',
            'message' => 'Limit reached',
            'renewal' => null,
            'actions' => [],
            'freeGames' => [],
        ],
        'gameMeta' => ['label' => 'Tug of war', 'image' => '', 'hub_url' => '/'],
        'premiumOffer' => $offer,
        'premiumAmounts' => ['before_minor' => 19_900_000, 'after_minor' => 13_930_000, 'discount_minor' => 5_970_000, 'per_month_minor' => 1_200_000, 'currency' => 'UZS'],
    ])->render();

    expect($rendered)->not->toContain('data-creation-limit-offer');
    expect($rendered)->toContain('data-creation-limit-variant="alert"');
});

it('states one price while the offer is on the screen', function (): void {
    $buyer = limitBuyer();

    $response = $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war');

    $response->assertOk();
    $response->assertSee('data-creation-limit-offer="30"', false);
    // The label is escaped in the markup, so the action anchors are counted instead.
    expect(substr_count((string) $response->getContent(), 'data-creation-limit-action'))->toBe(0);
});

it('keeps the plans action when no offer renders', function (): void {
    $this->campaign->forceFill(['rollout_percentage' => 0])->save();

    $buyer = limitBuyer();

    $response = $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war');

    $response->assertOk();
    $response->assertDontSee('data-creation-limit-offer', false);
    expect(substr_count((string) $response->getContent(), 'data-creation-limit-action'))->toBe(1);
    $response->assertSee(e((string) __('games.creation_gate.actions.see_plans', [], 'uz')), false);
});

it('withholds the treatment arm from a holder who no longer qualifies', function (): void {
    $buyer = limitBuyer();

    // The holder must already exist before the day's first render, or the daily claim key alone
    // would explain a missing arm row and the case would pass without the gate.
    DB::table('premium_offers')->insert([
        'public_id' => bin2hex(random_bytes(12)),
        'user_id' => $buyer->getKey(),
        'campaign_id' => $this->campaign->getKey(),
        'plan_id' => $this->plan->getKey(),
        'stage' => 1,
        'attempt' => 1,
        'discount_bps' => 3000,
        'status' => PremiumOffer::STATUS_GRANTED,
        'granted_at' => now()->subHour(),
        'expires_at' => now()->addDay(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('payment_intents')->insert([
        'user_id' => $buyer->getKey(),
        'plan_id' => $this->plan->getKey(),
        'public_id' => bin2hex(random_bytes(12)),
        'amount_minor' => 19_900_000,
        'currency' => 'UZS',
        'status' => 'pending',
        'expires_at' => now()->addHour(),
        'provider_id' => DB::table('payment_providers')->value('id'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war')->assertOk();

    expect(array_column($this->recorded, 0))->not->toContain('offer_arm_treatment');
});

it('records the treatment arm for a holder who still qualifies', function (): void {
    $buyer = limitBuyer();

    DB::table('premium_offers')->insert([
        'public_id' => bin2hex(random_bytes(12)),
        'user_id' => $buyer->getKey(),
        'campaign_id' => $this->campaign->getKey(),
        'plan_id' => $this->plan->getKey(),
        'stage' => 1,
        'attempt' => 1,
        'discount_bps' => 3000,
        'status' => PremiumOffer::STATUS_GRANTED,
        'granted_at' => now()->subHour(),
        'expires_at' => now()->addDay(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war')->assertOk();

    expect(array_column($this->recorded, 0))->toContain('offer_arm_treatment');
});

it('counts no surface while an administrator is impersonating the holder', function (): void {
    $buyer = limitBuyer();
    $admin = User::factory()->create();

    // The offer is granted by the buyer's own first render, because a hand-inserted row has no
    // minted code and would not be rendered at all, which would pass this case vacuously.
    $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war')
        ->assertSee('data-creation-limit-offer="30"', false);

    $this->recorded = [];

    $response = $this->withSession([AdminImpersonationService::SESSION_IMPERSONATOR_ID => $admin->getKey()])
        ->actingAs($buyer)
        ->get('/uz/games/create?game=tug-of-war');

    $response->assertOk();
    $response->assertSee('data-creation-limit-offer="30"', false);
    expect(array_column($this->recorded, 0))->not->toContain('offer_surface_creation_limit');
});

it('bounds the refusal screen renders across both creation entry points', function (): void {
    $buyer = limitBuyer();

    for ($i = 0; $i < 30; $i++) {
        $allowed = $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war');
        $allowed->assertOk();
    }

    $allowed->assertSee('data-creation-limit="free_scoped_used"', false);

    $this->actingAs($buyer)->get('/uz/games/online-quiz/create')->assertStatus(429);
    $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war')->assertStatus(429);
});

it('names the plan and the stage body beside the price on the limit screen', function (): void {
    $buyer = limitBuyer();

    $response = $this->actingAs($buyer)->get('/uz/games/create?game=tug-of-war');

    $response->assertOk();
    $response->assertSee('data-creation-limit-offer="30"', false);
    $response->assertSee(trans('premium_offer.plan_line', [], 'uz'));
    $response->assertSee(trans('premium_offer.stages.30.body', [], 'uz'));
});
